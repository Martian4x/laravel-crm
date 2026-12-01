<?php

namespace Azimio\Tenancy\Support;

/**
 * How a date is written for a person to read (Phase 9.6.3).
 *
 * The rule this class exists to enforce:
 *
 *   ISO (Y-m-d) is for MACHINES — form values, validation rules, query
 *   strings, filenames, API payloads. It sorts, it parses, nobody argues
 *   about it.
 *
 *   dd/mm/yyyy is for PEOPLE — anything rendered on a screen or printed on
 *   a document. It is what Tanzania writes.
 *
 * Before this there were four display formats in use at once: "24 Nov 2026
 * 03:20PM" in the data grids, "24 Nov 2026" on the quote grid's expiry
 * column, "24-11-2026" on the quote PDF, and a bare "2026-11-24" on every
 * date attribute — that last one being an ISO string shown to a user, the
 * exact confusion this fixes.
 *
 * Numeric by design. "24 Nov 2026" needs an English month name, which then
 * has to be translated or it leaks English onto a Swahili screen; 24/11/2026
 * reads the same in both languages and needs no translation at all.
 *
 * Time is 24-hour. "03:20PM" is an English convention, and a Swahili screen
 * showing "PM" is the same leak in miniature.
 */
final class DateFormat
{
    /**
     * A date a person reads: 24/11/2026.
     */
    public const DATE = 'd/m/Y';

    /**
     * A date and time a person reads: 24/11/2026 15:20.
     */
    public const DATE_TIME = 'd/m/Y H:i';

    /**
     * A date a machine reads. Never shown to a user.
     */
    public const ISO = 'Y-m-d';

    /**
     * The same as DATE, in the token language flatpickr and the admin JS
     * helper use. Kept beside its PHP twin so the two cannot drift.
     */
    public const PICKER = 'd/m/Y';

    public const JS_DATE = 'DD/MM/yyyy';

    public const JS_DATE_TIME = 'DD/MM/yyyy HH:mm';

    /**
     * Format a value for display, tolerating null and unparseable input
     * rather than throwing inside a view.
     */
    public static function date(mixed $value): string
    {
        return self::render($value, self::DATE);
    }

    public static function dateTime(mixed $value): string
    {
        return self::render($value, self::DATE_TIME);
    }

    private static function render(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return \Carbon\Carbon::parse($value)->format($format);
        } catch (\Throwable) {
            // A view is the wrong place to raise over a bad date.
            return '';
        }
    }
}
