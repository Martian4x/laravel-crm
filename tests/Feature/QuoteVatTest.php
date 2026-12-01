<?php

use Azimio\Services\Enums\ServiceUnit;
use Azimio\Services\Models\Service;
use Azimio\Services\Support\QuoteLineRef;
use Azimio\Tenancy\Models\Tenant;
use Azimio\Tenancy\Support\Vat;
use Illuminate\Support\Facades\DB;
use Webkul\Contact\Models\Person;
use Webkul\Product\Models\Product;
use Webkul\Quote\Models\Quote;
use Webkul\Quote\Models\QuoteItem;
use Webkul\User\Models\User;

/**
 * Phase 9.6.2 — the VAT toggle, and totals the server can stand behind.
 *
 * Upstream stores sub_total, tax_amount and grand_total exactly as the
 * browser posted them. These tests are mostly about the consequence of
 * stopping that: a quote's totals are now arithmetic done on the saved
 * line items, so a wrong posted figure, a tampered one, or an upstream
 * form bug cannot reach the printed document.
 */
function vatAdmin(): User
{
    return User::withoutTenancy()->where('email', 'admin@twiga-traders.test')->firstOrFail();
}

function vatTenant(): Tenant
{
    return Tenant::withoutGlobalScopes()->where('slug', 'twiga-traders')->firstOrFail();
}

function vatSetConfig(string $code, ?string $value): void
{
    DB::table('core_config')->where('code', $code)->where('tenant_id', vatTenant()->id)->delete();

    if ($value === null) {
        return;
    }

    DB::table('core_config')->insert([
        'code'       => $code,
        'value'      => $value,
        'tenant_id'  => vatTenant()->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function vatPerson(): Person
{
    return Person::withoutTenancy()->where('tenant_id', vatTenant()->id)->firstOr(function () {
        $person = new Person;

        $person->forceFill([
            'tenant_id'       => vatTenant()->id,
            'name'            => 'VAT Test Person',
            'emails'          => [['value' => 'vat@example.test', 'label' => 'work']],
            'contact_numbers' => [['value' => '0712345678', 'label' => 'work']],
        ])->save();

        return $person;
    });
}

function vatProduct(): Product
{
    return Product::withoutTenancy()->where('tenant_id', vatTenant()->id)->firstOr(function () {
        $product = new Product;

        $product->forceFill([
            'tenant_id' => vatTenant()->id,
            'name'      => 'VAT Widget',
            'sku'       => 'VAT-WIDGET',
            'price'     => 100000,
            'quantity'  => 50,
        ])->save();

        return $product;
    });
}

function vatService(bool $taxable): Service
{
    $service = new Service;

    $service->forceFill([
        'tenant_id'  => vatTenant()->id,
        'name'       => $taxable ? 'Taxable Advisory' : 'Exempt Training',
        'code'       => 'VAT-'.uniqid(),
        'price'      => 200000,
        'unit'       => ServiceUnit::Fixed->value,
        'is_taxable' => $taxable,
        'is_active'  => true,
    ])->save();

    return $service;
}

/**
 * One line, 100,000 x 1, no discount. Lets each test say only what it is
 * actually about.
 */
function vatPayload(array $overrides = [], array $itemOverrides = []): array
{
    $items = $itemOverrides ?: [
        'item_0' => [
            'product_id'      => (string) vatProduct()->id,
            'name'            => 'VAT Widget',
            'quantity'        => 1,
            'price'           => 100000,
            'total'           => 100000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'final_total'     => 100000,
        ],
    ];

    return array_merge([
        'subject'         => 'VAT Quote '.uniqid(),
        'user_id'         => vatAdmin()->id,
        'person_id'       => vatPerson()->id,
        'expired_at'      => now()->addDays(14)->format('Y-m-d'),
        'sub_total'       => 100000,
        'grand_total'     => 100000,
        'discount_amount' => 0,
        'tax_amount'      => 0,
        'billing_address' => [
            'address'  => 'Plot 1',
            'country'  => 'TZ',
            'state'    => 'Dar es salaam',
            'city'     => 'Dar es salaam',
            'postcode' => '11000',
        ],
        'items' => $items,
    ], $overrides);
}

function vatLatestQuote(): Quote
{
    return Quote::withoutTenancy()->where('subject', 'like', 'VAT Quote %')->latest('id')->firstOrFail();
}

beforeEach(function () {
    vatSetConfig('general.general.company_info.vrn', '40-123456-X');
    vatSetConfig('general.general.company_info.vat_rate', null);
});

afterEach(function () {
    Quote::withoutTenancy()
        ->where('subject', 'like', 'VAT Quote %')
        ->get()
        ->each(function ($quote) {
            $quote->items()->delete();
            $quote->delete();
        });

    Service::withoutTenancy()->where('tenant_id', vatTenant()->id)->delete();

    vatSetConfig('general.general.company_info.vrn', null);
    vatSetConfig('general.general.company_info.vat_rate', null);
});

/*
|--------------------------------------------------------------------------
| The rate itself
|--------------------------------------------------------------------------
*/

it('uses the standard TRA rate when the tenant has set none', function () {
    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->rate())->toBe(18.0);
    });
});

it('uses the rate the tenant configured', function () {
    vatSetConfig('general.general.company_info.vat_rate', '15');

    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->rate())->toBe(15.0);
    });
});

it('falls back to the standard rate rather than trusting nonsense', function (string $configured) {
    // A confident wrong total is worse than the standard rate.
    vatSetConfig('general.general.company_info.vat_rate', $configured);

    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->rate())->toBe(18.0);
    });
})->with(['-5', '180', 'eighteen', '']);

it('reads the rate for display without trailing zeros', function () {
    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->rateLabel())->toBe('18');
    });
});

it('only defaults to charging VAT when the tenant has a VRN', function () {
    // A business without a VAT Registration Number may not charge VAT.
    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->isRegistered())->toBeTrue()
            ->and(app(Vat::class)->appliesByDefault())->toBeTrue();
    });

    vatSetConfig('general.general.company_info.vrn', null);

    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->isRegistered())->toBeFalse()
            ->and(app(Vat::class)->appliesByDefault())->toBeFalse();
    });
});

it('never returns a negative tax', function () {
    // A line discounted past zero must not print as a tax refund.
    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->taxOn(-500.0))->toBe(0.0)
            ->and(app(Vat::class)->taxOn(0.0))->toBe(0.0);
    });
});

it('rounds tax to the two places the currency has', function () {
    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () {
        expect(app(Vat::class)->taxOn(33.33))->toBe(6.0)
            ->and(app(Vat::class)->taxOn(1000.5))->toBe(180.09);
    });
});

/*
|--------------------------------------------------------------------------
| Applying it to a quote
|--------------------------------------------------------------------------
*/

it('adds VAT to every line when the switch is on', function () {
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    $quote = vatLatestQuote();
    $item = $quote->items->first();

    expect((float) $item->tax_amount)->toBe(18000.0)
        ->and((float) $quote->tax_amount)->toBe(18000.0)
        ->and((float) $quote->grand_total)->toBe(118000.0);
});

it('records the rate on the line, not just the amount', function () {
    // tax_percent is a column upstream has always had and never written.
    // Recording it is what lets a reprint still say 18% after the tenant
    // changes the rate.
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    expect((float) vatLatestQuote()->items->first()->tax_percent)->toBe(18.0);
});

it('uses the tenant rate rather than a hardcoded 18', function () {
    vatSetConfig('general.general.company_info.vat_rate', '15');

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    expect((float) vatLatestQuote()->items->first()->tax_amount)->toBe(15000.0);
});

it('leaves a hand-entered tax alone when the switch is off', function () {
    // No apply_vat in the payload: an API caller or an import must not
    // have its figures rewritten.
    $payload = vatPayload([], [
        'item_0' => [
            'product_id'      => (string) vatProduct()->id,
            'name'            => 'VAT Widget',
            'quantity'        => 1,
            'price'           => 100000,
            'total'           => 100000,
            'discount_amount' => 0,
            'tax_amount'      => 500,
            'final_total'     => 100500,
        ],
    ]);

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), $payload)
        ->assertRedirect();

    $quote = vatLatestQuote();

    expect((float) $quote->items->first()->tax_amount)->toBe(500.0)
        ->and((float) $quote->tax_amount)->toBe(500.0);
});

it('charges VAT on the amount after discount, not before', function () {
    $payload = vatPayload(['apply_vat' => '1'], [
        'item_0' => [
            'product_id'      => (string) vatProduct()->id,
            'name'            => 'VAT Widget',
            'quantity'        => 2,
            'price'           => 100000,
            'total'           => 200000,
            'discount_amount' => 50000,
            'tax_amount'      => 0,
            'final_total'     => 150000,
        ],
    ]);

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), $payload)
        ->assertRedirect();

    $quote = vatLatestQuote();

    // 18% of (200,000 - 50,000), not of 200,000.
    expect((float) $quote->items->first()->tax_amount)->toBe(27000.0)
        ->and((float) $quote->sub_total)->toBe(200000.0)
        ->and((float) $quote->grand_total)->toBe(177000.0);
});

/*
|--------------------------------------------------------------------------
| Exempt lines
|--------------------------------------------------------------------------
*/

it('does not charge VAT on an exempt service', function () {
    $service = vatService(taxable: false);

    $payload = vatPayload(['apply_vat' => '1'], [
        'item_0' => [
            'product_id'      => QuoteLineRef::forService($service->id),
            'name'            => 'Exempt Training',
            'quantity'        => 1,
            'price'           => 200000,
            'total'           => 200000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'final_total'     => 200000,
        ],
    ]);

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), $payload)
        ->assertRedirect();

    $quote = vatLatestQuote();

    expect((float) $quote->items->first()->tax_amount)->toBe(0.0)
        ->and((float) $quote->items->first()->tax_percent)->toBe(0.0)
        ->and((float) $quote->grand_total)->toBe(200000.0);
});

it('charges VAT on a taxable service', function () {
    $service = vatService(taxable: true);

    $payload = vatPayload(['apply_vat' => '1'], [
        'item_0' => [
            'product_id'      => QuoteLineRef::forService($service->id),
            'name'            => 'Taxable Advisory',
            'quantity'        => 1,
            'price'           => 200000,
            'total'           => 200000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'final_total'     => 200000,
        ],
    ]);

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), $payload)
        ->assertRedirect();

    expect((float) vatLatestQuote()->items->first()->tax_amount)->toBe(36000.0);
});

/*
|--------------------------------------------------------------------------
| Totals the server stands behind
|--------------------------------------------------------------------------
*/

it('ignores a posted grand total that does not match the lines', function () {
    // The point of doing the sum server-side. Before 9.6.2 this figure
    // was stored verbatim and printed on the document.
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload([
            'grand_total' => 1,
            'sub_total'   => 1,
            'tax_amount'  => 1,
        ]))
        ->assertRedirect();

    $quote = vatLatestQuote();

    expect((float) $quote->grand_total)->toBe(100000.0)
        ->and((float) $quote->sub_total)->toBe(100000.0);
});

it('adds the adjustment once, not once per line', function () {
    /**
     * The upstream form's grandTotal() adds adjustment_amount INSIDE its
     * loop over line items, so a three-line quote with a 10,000 adjustment
     * was overstated by 20,000. The server sum adds it once.
     */
    $items = [];

    foreach (range(0, 2) as $i) {
        $items['item_'.$i] = [
            'product_id'      => (string) vatProduct()->id,
            'name'            => 'VAT Widget',
            'quantity'        => 1,
            'price'           => 100000,
            'total'           => 100000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'final_total'     => 100000,
        ];
    }

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload([
            'adjustment_amount' => 10000,
            // What the buggy form would have posted: 300,000 + 3 x 10,000.
            'grand_total'       => 330000,
            'sub_total'         => 300000,
        ], $items))
        ->assertRedirect();

    expect((float) vatLatestQuote()->grand_total)->toBe(310000.0);
});

it('stores the line amount in total, before tax and discount', function () {
    // `total` means price x quantity despite the name; the PDF adds tax
    // and subtracts discount on top of it. Writing a tax-inclusive figure
    // here would overstate every printed line.
    $payload = vatPayload(['apply_vat' => '1'], [
        'item_0' => [
            'product_id'      => (string) vatProduct()->id,
            'name'            => 'VAT Widget',
            'quantity'        => 2,
            'price'           => 100000,
            'total'           => 999,
            'discount_amount' => 20000,
            'tax_amount'      => 0,
            'final_total'     => 0,
        ],
    ]);

    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), $payload)
        ->assertRedirect();

    expect((float) vatLatestQuote()->items->first()->total)->toBe(200000.0);
});

/*
|--------------------------------------------------------------------------
| What the customer sees
|--------------------------------------------------------------------------
*/

it('names the rate on the quote PDF', function () {
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    $quote = vatLatestQuote();

    // Rendering the view the controller renders, rather than the dompdf
    // binary it wraps it in — the question here is what the document says.
    $html = app(\Azimio\Tenancy\TenantManager::class)->runAs(
        vatTenant(),
        fn () => view('admin::quotes.pdf', ['quote' => $quote])->render()
    );

    expect($html)->toContain('VAT (18%)');
});

it('still produces a downloadable PDF with VAT on it', function () {
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    test()->actingAs(vatAdmin())
        ->get(route('admin.quotes.print', vatLatestQuote()->id))
        ->assertOK();
});

it('falls back to the plain tax label on an untaxed quote', function () {
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload())
        ->assertRedirect();

    $quote = vatLatestQuote();

    $html = app(\Azimio\Tenancy\TenantManager::class)->runAs(
        vatTenant(),
        fn () => view('admin::quotes.pdf', ['quote' => $quote])->render()
    );

    expect($html)->not->toContain('VAT (');
});

it('keeps saying the old rate after the tenant changes it', function () {
    // A reprint must match the copy the customer is holding.
    test()->actingAs(vatAdmin())
        ->post(route('admin.quotes.store'), vatPayload(['apply_vat' => '1']))
        ->assertRedirect();

    $quote = vatLatestQuote();

    vatSetConfig('general.general.company_info.vat_rate', '20');

    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () use ($quote) {
        $quote->load('items');

        expect(app(Vat::class)->rate())->toBe(20.0)
            ->and(app(Vat::class)->rateLabelOnQuote($quote))->toBe('18');
    });
});

it('names no rate when the lines disagree', function () {
    $quote = new Quote;
    $quote->setRelation('items', collect([
        new QuoteItem(['tax_percent' => 18]),
        new QuoteItem(['tax_percent' => 15]),
    ]));

    app(\Azimio\Tenancy\TenantManager::class)->runAs(vatTenant(), function () use ($quote) {
        expect(app(Vat::class)->rateLabelOnQuote($quote))->toBeNull();
    });
});

it('shows the VAT switch on the quote form', function () {
    test()->actingAs(vatAdmin())
        ->get(route('admin.quotes.create'))
        ->assertOK()
        ->assertSee('apply_vat', false);
});

it('tells a tenant with no VRN how to enable VAT', function () {
    vatSetConfig('general.general.company_info.vrn', null);

    test()->actingAs(vatAdmin())
        ->get(route('admin.quotes.create'))
        ->assertOK()
        ->assertSee(trans('azimio::app.quotes.apply-vat-no-vrn'), false);
});
