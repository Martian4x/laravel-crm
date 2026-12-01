{{--
    Phase 9.6.1 — Tanzanian phone format, in the browser.

    Krayin's own `phone` rule accepts /^\+?\d+$/, i.e. any run of digits.
    "1" passes. Its docblock invites an override, which is what this is.

    WHY A GLOBAL OVERRIDE rather than a new rule wired into each field:
    both phone components (the inline quick-edit and the attribute form)
    already ask for `phone: true`, as will any field added later. Redefining
    `phone` reaches every one of them, now and in future, without editing a
    single upstream Vue component. vee-validate's defineRule replaces a rule
    by name, and window.defineRule is exposed by Krayin's own plugin.

    WHY IT IS RENDERED HERE, at admin.layout.vue-app-mount.before: that hook
    fires after @stack('scripts') — so after every component's own inline
    script — but before app.mount(). Anything defined here therefore wins,
    and does so before the first field can be validated.

    The figures below are NOT a second opinion about what a Tanzanian number
    is: they come from PhoneNormalizer and config, which is what the server
    and the SMS sender use. The code is a copy because it has to run in a
    browser; the numbers are not.
--}}
@php
    $phoneRule = [
        'countryCode' => ltrim((string) config('messaging.phone.default_prefix', '+255'), '+'),
        'nationalLen' => (int) config('messaging.phone.national_number_len', 9),
        'firstDigits' => \Azimio\Messaging\Support\PhoneNormalizer::TZ_CONTACT_FIRST_DIGITS,
        'minDigits'   => 8,
        'maxDigits'   => 15,
    ];
@endphp

<script>
    (function () {
        if (typeof window.defineRule !== 'function') {
            return;
        }

        var CONFIG = @json($phoneRule);
        var MESSAGE = @json(trans('messaging::app.phone.invalid'));

        /**
         * Mirrors PhoneNormalizer::toDigits(). "00" is the ITU long form
         * of "+", so it is treated as one.
         */
        function toDigits(original, digits) {
            if (original.charAt(0) === '+') {
                return digits;
            }

            if (digits.indexOf('00') === 0) {
                return digits.slice(2);
            }

            return digits;
        }

        /**
         * Mirrors PhoneNormalizer::applyCountryCode(). Order matters: a
         * leading 0 is the national trunk prefix, and stripping it also
         * covers the odd "0255..." spelling.
         */
        function applyCountryCode(digits, original) {
            if (original.charAt(0) === '+') {
                return digits;
            }

            if (digits.charAt(0) === '0') {
                digits = digits.replace(/^0+/, '');

                return digits.indexOf(CONFIG.countryCode) === 0
                    ? digits
                    : CONFIG.countryCode + digits;
            }

            if (digits.indexOf(CONFIG.countryCode) === 0) {
                return digits;
            }

            if (digits.length === CONFIG.nationalLen) {
                return CONFIG.countryCode + digits;
            }

            return digits;
        }

        window.defineRule('phone', function (value) {
            // Emptiness is `required`'s business. A field that is both
            // optional and format-checked has to let blank through.
            if (value === null || value === undefined || ! String(value).length) {
                return true;
            }

            var original = String(value).trim();

            if (! original.length) {
                return true;
            }

            // Letters and stray symbols are the commonest paste accident,
            // and the most useful thing to catch early.
            if (/[^\d\s()+\-.]/.test(original)) {
                return MESSAGE;
            }

            var digits = toDigits(original, original.replace(/\D+/g, ''));

            if (! digits.length) {
                return MESSAGE;
            }

            digits = applyCountryCode(digits, original);

            if (digits.length < CONFIG.minDigits || digits.length > CONFIG.maxDigits) {
                return MESSAGE;
            }

            // Local-market validation only. A foreign number that is
            // already plausible E.164 is taken at face value — a CRM
            // holding Kenyan or Ugandan contacts must not have them
            // rejected, and we have no dial plan for every country.
            if (digits.indexOf(CONFIG.countryCode) === 0) {
                var national = digits.slice(CONFIG.countryCode.length);

                if (national.length !== CONFIG.nationalLen) {
                    return MESSAGE;
                }

                if (CONFIG.firstDigits.indexOf(national.charAt(0)) === -1) {
                    return MESSAGE;
                }
            }

            return true;
        });
    })();
</script>
