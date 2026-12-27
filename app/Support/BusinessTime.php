<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Business-calendar clock for GIPS.
 *
 * The application clock and `config/app.php` timezone stay UTC: stored
 * timestamps, audit logs and every existing datetime value keep their meaning.
 * Date-only business decisions ("today" on the dashboard, the calendar's
 * highlighted day, contract-expiry day counts and the intern work calendar)
 * are made in the Philippine business timezone (Asia/Manila, UTC+8) so that
 * between 00:00 and 08:00 Manila time the app already treats it as the new
 * day instead of keeping yesterday's UTC date.
 *
 * The timezone is defined once in `config/gips.php` (`business_timezone`).
 */
final class BusinessTime
{
    /** IANA timezone used for date-only business logic. */
    public static function timezone(): string
    {
        return (string) config('gips.business_timezone', 'Asia/Manila');
    }

    /** The current instant, represented in the business timezone. */
    public static function now(): Carbon
    {
        return now(self::timezone());
    }

    /** Start of the current business day (00:00 in the business timezone). */
    public static function today(): Carbon
    {
        return self::now()->startOfDay();
    }

    /** Today's business date as a plain Y-m-d calendar date. */
    public static function todayString(): string
    {
        return self::today()->toDateString();
    }
}
