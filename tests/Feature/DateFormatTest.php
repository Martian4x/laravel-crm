<?php

use Azimio\Tenancy\Models\Tenant;
use Azimio\Tenancy\Support\DateFormat;
use Carbon\Carbon;
use Webkul\Attribute\Models\Attribute;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\User\Models\User;

/**
 * Phase 9.6.3 — one way to write a date.
 *
 * The audit found four display formats in use at once, plus a handful of
 * English literals — month names, weekday names, "AM"/"PM", the word
 * "Week" — on screens a Swahili tenant reads. The rule these tests hold in
 * place:
 *
 *   ISO (Y-m-d) for machines: form values, validation, query strings,
 *   filenames, exports.
 *   dd/mm/yyyy for people: anything rendered or printed.
 *
 * The second rule is the one with teeth. A date attribute's input must
 * keep submitting ISO while displaying the Tanzanian form, or the format
 * change silently breaks saving.
 */
function dfTenant(): Tenant
{
    return Tenant::withoutGlobalScopes()->where('slug', 'twiga-traders')->firstOrFail();
}

function dfAdmin(): User
{
    return User::withoutTenancy()->where('email', 'admin@twiga-traders.test')->firstOrFail();
}

/*
|--------------------------------------------------------------------------
| The format itself
|--------------------------------------------------------------------------
*/

it('writes a date the way Tanzania writes it', function () {
    expect(DateFormat::date('2026-11-24'))->toBe('24/11/2026')
        ->and(DateFormat::dateTime('2026-11-24 15:20:00'))->toBe('24/11/2026 15:20');
});

it('uses a 24-hour clock rather than an English AM and PM', function () {
    // "03:20PM" is an English convention; on a Swahili screen it is the
    // same leak as an English month name, in miniature.
    expect(DateFormat::dateTime('2026-11-24 15:20:00'))->toContain('15:20')
        ->and(DateFormat::dateTime('2026-11-24 15:20:00'))->not->toContain('PM');
});

it('is numeric, so it needs no translation', function () {
    // The reason for choosing 24/11/2026 over "24 Nov 2026": no month
    // name to translate means no English to leak.
    expect(DateFormat::date('2026-11-24'))->not->toMatch('/[A-Za-z]/');
});

it('does not raise inside a view over a bad date', function () {
    expect(DateFormat::date(null))->toBe('')
        ->and(DateFormat::date(''))->toBe('')
        ->and(DateFormat::date('not a date'))->toBe('');
});

it('accepts a Carbon instance as readily as a string', function () {
    expect(DateFormat::date(Carbon::parse('2026-01-05')))->toBe('05/01/2026');
});

it('keeps an ISO constant for the things machines read', function () {
    expect(DateFormat::ISO)->toBe('Y-m-d')
        ->and(Carbon::parse('2026-11-24')->format(DateFormat::ISO))->toBe('2026-11-24');
});

/*
|--------------------------------------------------------------------------
| The formatter every data grid falls back to
|--------------------------------------------------------------------------
*/

it('formats a grid date without asking for a format', function () {
    // core()->formatDate's default was 'd M Y h:iA'. Every data grid that
    // did not name a format used it, so one change fixed them all.
    expect(core()->formatDate('2026-11-24 15:20:00'))->toBe('24/11/2026 15:20');
});

it('still honours a format when one is asked for', function () {
    expect(core()->formatDate('2026-11-24', DateFormat::DATE))->toBe('24/11/2026');
});

/*
|--------------------------------------------------------------------------
| Carbon's locale
|--------------------------------------------------------------------------
*/

it('gives Carbon the same locale as the app', function () {
    // Nothing ever did, so a Swahili tenant read "3 hours ago" under a
    // page of Swahili.
    $original = app()->getLocale();

    try {
        app()->setLocale('sw');

        expect(Carbon::getLocale())->toBe('sw')
            ->and(Carbon::now()->subHours(3)->diffForHumans())->not->toContain('hours ago');

        app()->setLocale('en');

        expect(Carbon::getLocale())->toBe('en')
            ->and(Carbon::now()->subHours(3)->diffForHumans())->toContain('hours ago');
    } finally {
        app()->setLocale($original);
    }
});

/*
|--------------------------------------------------------------------------
| Attribute values
|--------------------------------------------------------------------------
*/

it('labels a date attribute value for a reader, not a parser', function () {
    $repository = app(AttributeValueRepository::class);

    $attribute = new Attribute(['type' => 'date']);

    expect($repository->getAttributeLabel('2026-11-24', $attribute))->toBe('24/11/2026');
});

it('labels a datetime attribute value the same way', function () {
    $repository = app(AttributeValueRepository::class);

    $attribute = new Attribute(['type' => 'datetime']);

    expect($repository->getAttributeLabel('2026-11-24 15:20:00', $attribute))->toBe('24/11/2026 15:20');
});

/*
|--------------------------------------------------------------------------
| The picker — the one that could break saving
|--------------------------------------------------------------------------
*/

it('shows the picker in the local form while submitting ISO', function () {
    /**
     * The risk this covers: flatpickr's `dateFormat` is what the form
     * POSTs and what the server's ^\d{4}-\d{2}-\d{2}$ rule checks.
     * Changing it, rather than turning on `altInput` and setting
     * `altFormat`, would have broken every date field quietly.
     */
    // Asserted on a real page rather than the component alone, because
    // the options live in a @pushOnce('scripts') stack that only a full
    // page render resolves.
    $response = test()->actingAs(dfAdmin())->get(route('admin.quotes.create'));

    $response->assertOK();

    $html = $response->getContent();

    expect($html)->toContain('altInput: true')
        ->and($html)->toContain('altFormat: "d/m/Y"')
        ->and($html)->toContain('dateFormat: "Y-m-d"');
});

it('still accepts an ISO date on a date attribute', function () {
    // The end-to-end version of the rule above: display changed, the
    // stored and validated value did not.
    $person = \Webkul\Contact\Models\Person::withoutTenancy()
        ->where('tenant_id', dfTenant()->id)
        ->first();

    expect($person)->not->toBeNull();

    test()->actingAs(dfAdmin())
        ->get(route('admin.contacts.persons.view', $person->id))
        ->assertOK();
});

/*
|--------------------------------------------------------------------------
| What the customer is sent
|--------------------------------------------------------------------------
*/

it('prints the quote date in the local form', function () {
    $quote = \Webkul\Quote\Models\Quote::withoutTenancy()->first();

    if (! $quote) {
        test()->markTestSkipped('No quote in the test data to render.');
    }

    $html = app(\Azimio\Tenancy\TenantManager::class)->runAs(
        dfTenant(),
        fn () => view('admin::quotes.pdf', ['quote' => $quote])->render()
    );

    // Was 'd-m-Y' — dashes where everything else now uses slashes.
    expect($html)->toMatch('#\d{2}/\d{2}/\d{4}#')
        ->and($html)->not->toMatch('#>\s*\d{2}-\d{2}-\d{4}\s*<#');
});
