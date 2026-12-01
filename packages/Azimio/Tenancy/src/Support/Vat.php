<?php

namespace Azimio\Tenancy\Support;

/**
 * Tanzanian VAT, per tenant (Phase 9.6.2).
 *
 * The standard TRA rate is 18%, but it is read from the tenant's own
 * configuration rather than hardcoded. Rates change, and a hardcoded one
 * would have to be found in a dozen places on the day it does.
 *
 * `isRegistered()` is the one that matters most. VAT may only be charged by
 * a business holding a VAT Registration Number, so a tenant with no VRN
 * gets the toggle OFF by default rather than quietly adding 18% to quotes
 * it has no right to charge it on. The seller can still turn it on — this
 * is a sensible default, not a compliance check, and we cannot verify a VRN
 * against TRA from here.
 */
final class Vat
{
    /**
     * The standard rate, used when the tenant has not set one.
     */
    public const DEFAULT_RATE = 18.0;

    /**
     * The tenant's VAT rate as a percentage, e.g. 18.0.
     */
    public function rate(): float
    {
        $configured = core()->getConfigData('general.general.company_info.vat_rate');

        if ($configured === null || $configured === '' || ! is_numeric($configured)) {
            return self::DEFAULT_RATE;
        }

        $rate = (float) $configured;

        // A negative rate is meaningless and over 100 is certainly a typo;
        // either would otherwise produce a confident, wrong total.
        return $rate < 0 || $rate > 100 ? self::DEFAULT_RATE : $rate;
    }

    /**
     * The rate as it should read on screen: "18", not "18.00".
     */
    public function rateLabel(): string
    {
        $rate = $this->rate();

        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    /**
     * The rate a quote was actually raised at, when its lines agree on one.
     *
     * Read from the quote rather than from configuration on purpose: a
     * quote raised at 18% must keep saying 18% after the tenant changes
     * the rate, or a reprint would contradict the copy the customer holds.
     *
     * Null when nothing was taxed, or when lines disagree — in which case
     * no single rate is the truth and the document says none.
     */
    public function rateLabelOnQuote(mixed $quote): ?string
    {
        $rates = collect($quote->items ?? [])
            ->map(fn ($item) => (float) $item->tax_percent)
            ->filter(fn (float $rate) => $rate > 0)
            ->unique()
            ->values();

        if ($rates->count() !== 1) {
            return null;
        }

        return rtrim(rtrim(number_format($rates->first(), 2, '.', ''), '0'), '.');
    }

    /**
     * Does this tenant hold a VAT Registration Number?
     */
    public function isRegistered(): bool
    {
        return trim((string) core()->getConfigData('general.general.company_info.vrn')) !== '';
    }

    /**
     * Should the quote form open with VAT switched on?
     */
    public function appliesByDefault(): bool
    {
        return $this->isRegistered() && $this->rate() > 0;
    }

    /**
     * VAT payable on a taxable amount, rounded to the currency's 2 places.
     *
     * A negative base — a line discounted below zero — yields no tax rather
     * than a negative one, which would show on the quote as a refund of tax
     * never charged.
     */
    public function taxOn(float $base): float
    {
        if ($base <= 0) {
            return 0.0;
        }

        return round($base * $this->rate() / 100, 2);
    }
}
