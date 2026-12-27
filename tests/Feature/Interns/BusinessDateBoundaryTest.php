<?php

use App\Models\Intern;
use App\Services\InternWorkCalendar;
use Illuminate\Support\Carbon;

/**
 * Date-only intern logic (days_remaining, expiringSoon window, intern work
 * calendar) uses the Asia/Manila business date from config('gips.business_timezone').
 * 00:00 Asia/Manila == 16:00 UTC the previous day.
 */
afterEach(function () {
    Carbon::setTestNow();
});

it('computes days_remaining from the Manila business date', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC')); // Manila 2026-12-28 04:12

    $make = fn (?string $end) => Intern::factory()->create(['contract_end_date' => $end]);

    expect($make('2026-12-27')->days_remaining)->toBe(-1) // ended yesterday in Manila
        ->and($make('2026-12-28')->days_remaining)->toBe(0) // ends today in Manila
        ->and($make('2026-12-29')->days_remaining)->toBe(1) // ends tomorrow in Manila
        ->and($make(null)->days_remaining)->toBeNull();

    expect($make('2026-12-28')->isExpiringSoon(7))->toBeTrue()
        ->and($make('2027-01-05')->isExpiringSoon(7))->toBeFalse(); // 8 days out
});

it('keeps days_remaining on the previous Manila date just before 00:00 Manila', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 15:59:00', 'UTC')); // Manila 2026-12-27 23:59

    $make = fn (?string $end) => Intern::factory()->create(['contract_end_date' => $end]);

    expect($make('2026-12-26')->days_remaining)->toBe(-1)
        ->and($make('2026-12-27')->days_remaining)->toBe(0)
        ->and($make('2026-12-28')->days_remaining)->toBe(1);
});

it('windows the expiringSoon scope on Manila calendar dates at the UTC/Manila day boundary', function () {
    foreach (['2026-12-26', '2026-12-27', '2026-12-28', '2027-01-26', '2027-01-27'] as $endDate) {
        Intern::factory()->create(['status' => 'active', 'contract_end_date' => $endDate]);
    }
    Intern::factory()->create(['status' => 'inactive', 'contract_end_date' => '2026-12-28']);

    $ends = fn () => Intern::expiringSoon(30)
        ->pluck('contract_end_date')
        ->map(fn ($date) => $date->toDateString())
        ->sort()
        ->values()
        ->all();

    // Manila 2026-12-27 23:59 (15:59 UTC): window = 2026-12-27 .. 2027-01-26.
    Carbon::setTestNow(Carbon::parse('2026-12-27 15:59:00', 'UTC'));
    expect($ends())->toBe(['2026-12-27', '2026-12-28', '2027-01-26']);

    // Manila 2026-12-28 00:00 (16:00 UTC): window = 2026-12-28 .. 2027-01-27.
    Carbon::setTestNow(Carbon::parse('2026-12-27 16:00:00', 'UTC'));
    expect($ends())->toBe(['2026-12-28', '2027-01-26', '2027-01-27']);
});

it('marks the Manila today and contract bounds on the intern work calendar', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC')); // Manila 2026-12-28 04:12

    $intern = Intern::factory()->create([
        'contract_start_date' => '2026-12-01',
        'contract_end_date' => '2026-12-31',
    ]);

    $calendar = app(InternWorkCalendar::class)->month($intern);

    expect($calendar['month'])->toBe('2026-12')
        ->and($calendar['label'])->toBe('December 2026')
        ->and($calendar['cells'])->toHaveCount(42);

    $cells = collect($calendar['cells'])->keyBy('date');

    expect($cells['2026-12-28']['today'])->toBeTrue()
        ->and($cells['2026-12-27']['today'])->toBeFalse()
        ->and($cells['2026-12-01']['in_contract'])->toBeTrue()
        ->and($cells['2026-12-31']['in_contract'])->toBeTrue()
        ->and($cells['2027-01-01']['in_contract'])->toBeFalse();

    // Contract start boundary is a plain calendar-date comparison (no 08:00 UTC shift).
    $lateStart = Intern::factory()->create([
        'contract_start_date' => '2026-12-28',
        'contract_end_date' => '2027-01-31',
    ]);
    $lateCells = collect(app(InternWorkCalendar::class)->month($lateStart)['cells'])->keyBy('date');

    expect($lateCells['2026-12-27']['in_contract'])->toBeFalse()
        ->and($lateCells['2026-12-28']['in_contract'])->toBeTrue();
});

it('defaults the work calendar to the Manila month across New Year', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-31 16:30:00', 'UTC')); // Manila 2027-01-01 00:30

    $intern = Intern::factory()->create([
        'contract_start_date' => '2026-12-01',
        'contract_end_date' => '2027-03-31',
    ]);

    $calendar = app(InternWorkCalendar::class)->month($intern);

    expect($calendar['month'])->toBe('2027-01')
        ->and($calendar['label'])->toBe('January 2027');

    $cells = collect($calendar['cells'])->keyBy('date');

    expect($cells['2027-01-01']['today'])->toBeTrue()
        ->and($cells['2026-12-31']['today'])->toBeFalse()
        ->and($cells['2026-12-31']['in_contract'])->toBeTrue();
});

it('honours an explicit work month and still picks today from the Manila date', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC')); // Manila 2026-12-28

    $intern = Intern::factory()->create([
        'contract_start_date' => '2026-10-01',
        'contract_end_date' => '2027-03-31',
    ]);

    $november = app(InternWorkCalendar::class)->month($intern, '2026-11');
    expect($november['month'])->toBe('2026-11')
        ->and($november['label'])->toBe('November 2026')
        ->and(collect($november['cells'])->firstWhere('today', true))->toBeNull();

    $december = app(InternWorkCalendar::class)->month($intern, '2026-12');
    expect(collect($december['cells'])->firstWhere('today', true)['date'])->toBe('2026-12-28');
});
