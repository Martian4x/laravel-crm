<?php

use Azimio\Messaging\Enums\PhoneRejection;
use Azimio\Messaging\Rules\PlausiblePhone;
use Azimio\Messaging\Support\PhoneNormalizer;
use Azimio\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Validator;
use Webkul\Contact\Models\Person;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;

/**
 * Phase 9.6.1 — Tanzanian phone format.
 *
 * Krayin's own rule accepted /^\+?\d+$/, so "1" was a valid phone number,
 * and only in the browser: nothing checked the format on the way into the
 * database at all.
 *
 * The thing most worth protecting here is the ASYMMETRY. A contact field
 * must accept a Tanzanian landline, because a firm's office number is a
 * legitimate thing for a CRM to hold. The SMS sender must keep refusing
 * one, because the message is billed and then vanishes. Both behaviours now
 * come out of the same class, so a future edit cannot quietly align them.
 */
function pfNormalizer(): PhoneNormalizer
{
    return new PhoneNormalizer;
}

function pfTenant(): Tenant
{
    return Tenant::withoutGlobalScopes()->where('slug', 'twiga-traders')->firstOrFail();
}

function pfPlatformRoleId(): int
{
    return Role::withoutTenancy()->where('tenant_id', pfTenant()->id)->value('id')
        ?? Role::withoutTenancy()->value('id');
}

function pfTenantAdmin(): User
{
    return User::withoutTenancy()->where('email', 'admin@twiga-traders.test')->firstOrFail();
}

/**
 * Run just the rule, with no HTTP round trip.
 */
function pfValidates(mixed $value): bool
{
    return Validator::make(
        ['phone' => $value],
        ['phone' => [new PlausiblePhone]]
    )->passes();
}

afterEach(function () {
    User::withoutTenancy()->where('email', 'like', '%@phone-format-test.local')->forceDelete();

    Person::withoutTenancy()
        ->whereIn('name', ['Malformed Contact', 'Texty Contact', 'Landline Contact', 'Mobile Contact'])
        ->get()
        ->each->delete();
});

/*
|--------------------------------------------------------------------------
| The asymmetry
|--------------------------------------------------------------------------
*/

it('accepts a Tanzanian landline in a contact field', function () {
    // 022 is Dar es Salaam. Refusing to let a CRM store a customer's
    // office number would be absurd.
    expect(pfNormalizer()->normalizeContact('0222110000')->e164)->toBe('+255222110000');
});

it('still refuses to send an SMS to that same landline', function () {
    // The regression that matters: if these two ever agree, either users
    // cannot store office numbers or tenants are billed for messages that
    // cannot arrive.
    expect(pfNormalizer()->normalize('0222110000')->rejection)->toBe(PhoneRejection::NotMobile);
});

/*
|--------------------------------------------------------------------------
| What a contact field accepts
|--------------------------------------------------------------------------
*/

it('accepts every local spelling of a mobile number', function (string $input) {
    expect(pfNormalizer()->normalizeContact($input)->e164)->toBe('+255712345678');
})->with([
    '0712345678',
    '+255712345678',
    '255712345678',
    '712345678',
    '255 712 345 678',
    '+255 712-345-678',
    '(0712) 345 678',
    '00255712345678',
]);

it('accepts an 06 number as well as an 07 one', function () {
    // Both are live Tanzanian mobile prefixes; the TODO named both.
    expect(pfNormalizer()->normalizeContact('0652345678')->e164)->toBe('+255652345678')
        ->and(pfNormalizer()->normalizeContact('0712345678')->e164)->toBe('+255712345678');
});

it('accepts an unambiguous foreign number', function () {
    expect(pfNormalizer()->normalizeContact('+254712345678')->e164)->toBe('+254712345678')
        ->and(pfNormalizer()->normalizeContact('+256772123456')->e164)->toBe('+256772123456');
});

it('rejects what the old rule waved through', function (string $input) {
    expect(pfNormalizer()->normalizeContact($input)->isValid())->toBeFalse();
})->with([
    '1',                       // passed /^\+?\d+$/
    '0712',                    // too short
    '07123456789012345678',    // too long
    '0812345678',              // 08 is not a Tanzanian prefix
    '0912345678',              // nor 09
    '0112345678',              // nor 01
]);

it('rejects a mobile number with a digit dropped', function () {
    // This is the real shape of the one bad number the cPanel migration
    // carried over: nine digits written, eight once the trunk 0 is gone.
    expect(pfNormalizer()->normalizeContact('061234567')->isValid())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| The rule object
|--------------------------------------------------------------------------
*/

it('treats blank as a question for required, not for the format rule', function () {
    // A field that is both optional and format-checked has to let blank
    // through, or an optional phone becomes mandatory.
    expect(pfValidates(null))->toBeTrue()
        ->and(pfValidates(''))->toBeTrue()
        ->and(pfValidates('   '))->toBeTrue();
});

it('rejects text in a phone field', function () {
    expect(pfValidates('asdf'))->toBeFalse()
        ->and(pfValidates('call me'))->toBeFalse()
        ->and(pfValidates('0712 CALL ME'))->toBeFalse();
});

it('explains the expected format when it rejects', function () {
    $validator = Validator::make(['phone' => 'asdf'], ['phone' => [new PlausiblePhone]]);

    expect($validator->passes())->toBeFalse()
        ->and($validator->errors()->first('phone'))->toContain('0712');
});

it('does not fall over on a non-string value', function () {
    expect(pfValidates(['an', 'array']))->toBeFalse()
        ->and(pfValidates(255712345678))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Wired into the forms
|--------------------------------------------------------------------------
*/

it('refuses to save a staff member with a malformed phone', function () {
    test()->actingAs(getDefaultAdmin())
        ->post(route('super.users.store'), [
            'name'      => 'Bad Phone',
            'email'     => 'bad@phone-format-test.local',
            'password'  => 'secret123',
            'tenant_id' => pfTenant()->id,
            'role_id'   => pfPlatformRoleId(),
            'phone'     => '0812345678',
        ])
        ->assertSessionHasErrors('phone');

    expect(User::withoutTenancy()->where('email', 'bad@phone-format-test.local')->exists())->toBeFalse();
});

it('saves a staff member whose phone is a valid local number', function () {
    test()->actingAs(getDefaultAdmin())
        ->post(route('super.users.store'), [
            'name'      => 'Good Phone',
            'email'     => 'good@phone-format-test.local',
            'password'  => 'secret123',
            'tenant_id' => pfTenant()->id,
            'role_id'   => pfPlatformRoleId(),
            'phone'     => '0712345678',
            'phone2'    => '0222110000',
        ])
        ->assertSessionHasNoErrors();

    expect(User::withoutTenancy()->where('email', 'good@phone-format-test.local')->exists())->toBeTrue();
});

it('leaves an optional staff phone alone when it is blank', function () {
    // 9.3 made these nullable. The format rule must not have quietly made
    // them required.
    test()->actingAs(getDefaultAdmin())
        ->post(route('super.users.store'), [
            'name'      => 'No Phone',
            'email'     => 'none@phone-format-test.local',
            'password'  => 'secret123',
            'tenant_id' => pfTenant()->id,
            'role_id'   => pfPlatformRoleId(),
            'phone'     => '',
        ])
        ->assertSessionHasNoErrors();

    expect(User::withoutTenancy()->where('email', 'none@phone-format-test.local')->exists())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Contact attributes — the path that had no server-side check at all
|--------------------------------------------------------------------------
|
| One rule in AttributeForm's `phone` branch covers every phone attribute:
| persons, organizations, leads and warehouses. These tests go through the
| person form because that is the one with real data behind it.
*/

it('refuses to store a malformed contact number', function () {
    test()->actingAs(pfTenantAdmin())
        ->post(route('admin.contacts.persons.store'), [
            'entity_type'     => 'persons',
            'name'            => 'Malformed Contact',
            'emails'          => [['value' => 'malformed@phone-format-test.local', 'label' => 'work']],
            'contact_numbers' => [['value' => '0812345678', 'label' => 'work']],
        ])
        ->assertSessionHasErrors('contact_numbers.0.value');
});

it('refuses to store text as a contact number', function () {
    // Before 9.6.1 this saved. The browser rule was the only check, so
    // anything that was not the form got straight through.
    test()->actingAs(pfTenantAdmin())
        ->post(route('admin.contacts.persons.store'), [
            'entity_type'     => 'persons',
            'name'            => 'Texty Contact',
            'emails'          => [['value' => 'texty@phone-format-test.local', 'label' => 'work']],
            'contact_numbers' => [['value' => 'ring the office', 'label' => 'work']],
        ])
        ->assertSessionHasErrors('contact_numbers.0.value');

    expect(Person::withoutTenancy()->where('name', 'Texty Contact')->exists())->toBeFalse();
});

it('stores a landline contact number', function () {
    // The asymmetry, end to end: the form accepts the office number that
    // the SMS sender will still refuse to text.
    test()->actingAs(pfTenantAdmin())
        ->post(route('admin.contacts.persons.store'), [
            'entity_type'     => 'persons',
            'name'            => 'Landline Contact',
            'emails'          => [['value' => 'landline@phone-format-test.local', 'label' => 'work']],
            'contact_numbers' => [['value' => '0222110000', 'label' => 'work']],
        ])
        ->assertSessionHasNoErrors();

    expect(Person::withoutTenancy()->where('name', 'Landline Contact')->exists())->toBeTrue();
});

it('stores a mobile contact number exactly as the user typed it', function () {
    // 9.6.1 validates the format; it deliberately does NOT rewrite stored
    // numbers. Both sides of an opt-out comparison already go through
    // PhoneNormalizer, so canonicalising on save would buy no correctness
    // and would silently edit customer data.
    test()->actingAs(pfTenantAdmin())
        ->post(route('admin.contacts.persons.store'), [
            'entity_type'     => 'persons',
            'name'            => 'Mobile Contact',
            'emails'          => [['value' => 'mobile@phone-format-test.local', 'label' => 'work']],
            'contact_numbers' => [['value' => '0712 345 678', 'label' => 'work']],
        ])
        ->assertSessionHasNoErrors();

    $person = Person::withoutTenancy()->where('name', 'Mobile Contact')->first();

    expect($person)->not->toBeNull()
        ->and($person->contact_numbers[0]['value'])->toBe('0712 345 678');
});

/*
|--------------------------------------------------------------------------
| The browser-side mirror
|--------------------------------------------------------------------------
*/

it('ships the browser rule with its figures taken from PHP', function () {
    // The JS cannot call PhoneNormalizer, so the one thing worth asserting
    // is that it is not carrying its own hardcoded idea of the country
    // code or the national length.
    $html = view('messaging::admin.phone-validation')->render();

    expect($html)->toContain("defineRule('phone'")
        ->and($html)->toContain('"countryCode":"255"')
        ->and($html)->toContain('"nationalLen":9')
        ->and($html)->toContain('"firstDigits":["6","7","2"]');
});

it('registers the browser rule on every admin page', function () {
    // Rendered at admin.layout.vue-app-mount.before, which fires after
    // every component's own inline script but before app.mount() — so the
    // override wins.
    $rendered = view_render_event('admin.layout.vue-app-mount.before');

    expect($rendered)->toContain("defineRule('phone'");
});
