<?php

namespace Azimio\Tenancy\Listeners;

use Azimio\Services\Models\Service;
use Azimio\Tenancy\Support\Vat;
use Webkul\Quote\Models\Quote;
use Webkul\Quote\Models\QuoteItem;

/**
 * Make a quote's totals arithmetic the server did (Phase 9.6.2).
 *
 * Upstream stores `sub_total`, `tax_amount` and `grand_total` exactly as
 * the browser posted them — QuoteRepository::create() passes the request
 * array to the model untouched. For an ordinary CRM that is merely
 * sloppy. For a document carrying a TRA VAT line it is not good enough:
 * the figure a customer is asked to pay should not be something the
 * browser asserted.
 *
 * So the totals are recomputed here from the saved line items, on
 * `quote.create.after` and `quote.update.after` — by which point the items
 * exist. Hooking those events rather than editing QuoteRepository keeps
 * this out of upstream code entirely.
 *
 * Two things fall out of doing the sum here:
 *
 *  - The VAT toggle works. When `apply_vat` is posted, each taxable line's
 *    tax is set to the tenant's rate and the rate itself is recorded in
 *    `tax_percent`, a column upstream has always had and never used. The
 *    quote therefore remembers what rate it was raised at, which matters
 *    when the rate later changes.
 *
 *  - An upstream arithmetic bug stops reaching the database. The form's
 *    grandTotal() adds `adjustment_amount` INSIDE its loop over line
 *    items, so a quote with three lines and a 10,000 adjustment was
 *    overstated by 20,000. The adjustment is added once here.
 *
 * When `apply_vat` is absent — an API caller, an import — the posted line
 * tax amounts are kept as they are. Only the sums are corrected.
 */
class RecalculateQuoteTotals
{
    public function __construct(
        private readonly Vat $vat,
    ) {}

    public function handle(mixed $quote): void
    {
        if (! $quote instanceof Quote) {
            return;
        }

        $quote->loadMissing('items');

        $applyVat = request()->boolean('apply_vat');
        $rate = $this->vat->rate();

        $subTotal = 0.0;
        $discount = 0.0;
        $tax = 0.0;

        foreach ($quote->items as $item) {
            $lineAmount = (float) $item->price * (int) $item->quantity;
            $lineDiscount = (float) $item->discount_amount;
            $taxableAmount = $lineAmount - $lineDiscount;

            if ($applyVat) {
                $taxable = $this->isTaxable($item);

                $lineTax = $taxable ? $this->vat->taxOn($taxableAmount) : 0.0;

                $item->tax_amount = $lineTax;
                $item->tax_percent = $taxable ? $rate : 0;
            } else {
                $lineTax = (float) $item->tax_amount;
            }

            /**
             * `total` is the line AMOUNT — price x quantity, before tax
             * and discount — despite the name. The form posts it that way
             * and the PDF adds tax and subtracts discount on top of it, so
             * writing a tax-inclusive figure here would overstate every
             * printed line. The tax-inclusive figure is `final_total` on
             * the form, which is displayed and never stored.
             */
            $item->total = $lineAmount;
            $item->save();

            $subTotal += $lineAmount;
            $discount += $lineDiscount;
            $tax += $lineTax;
        }

        $adjustment = (float) $quote->adjustment_amount;

        $quote->forceFill([
            'sub_total'       => round($subTotal, 4),
            'discount_amount' => round($discount, 4),
            'tax_amount'      => round($tax, 4),
            'grand_total'     => round($subTotal - $discount + $tax + $adjustment, 4),
        ])->save();
    }

    /**
     * Products carry no taxable flag and are assumed taxable. A service
     * does carry one (9.4), and an exempt service must not pick up VAT
     * just because the toggle is on.
     */
    private function isTaxable(QuoteItem $item): bool
    {
        if (! $item->service_id) {
            return true;
        }

        return (bool) Service::query()
            ->whereKey($item->service_id)
            ->value('is_taxable');
    }
}
