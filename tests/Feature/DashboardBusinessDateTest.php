<?php

use App\Models\Intern;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Support\Carbon;

/**
 * The dashboard's date-only "today" logic (date pill, calendar "today" cell,
 * current-month test, default cal_date and default year) follows the
 * Asia/Manila business date from config('gips.business_timezone'), while
 * config/app.php and stored timestamps stay UTC.
 *
 * Boundary: 00:00 Asia/Manila == 16:00 UTC the previous day.
 */
beforeEach(function () {
    config(['sanctum.stateful' => ['localhost']]);
    $this->withHeader('Origin', 'http://localhost')->withHeader('Accept', 'application/json');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps the app clock on UTC while the business date follows Asia/Manila', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC'));

    expect(config('app.timezone'))->toBe('UTC')
        ->and(config('gips.business_timezone'))->toBe('Asia/Manila')
        // The app clock is unchanged (still 27 December in UTC)...
        ->and(now()->toDateString())->toBe('2026-12-27')
        // ...but the business date is already 28 December in Manila (04:12).
        ->and(BusinessTime::todayString())->toBe('2026-12-28');
});

it('shows the Manila date on the web dashboard pill and grid at 04:12 Manila (20:12 UTC)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC'));

    $response = $this->actingAs(User::factory()->admin()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Dec 28, 2026')
        ->assertDontSee('Dec 27, 2026')
        ->assertSee('December 2026');

    $html = $response->getContent();

    // The "today" highlight is on 28 December and not on 27 December.
    expect($html)
        ->toMatch('/calendar-day current today">\s*28\s*<\/div>/')
        ->not->toMatch('/calendar-day current today">\s*27\s*<\/div>/');
});

it('returns the Manila date and today flag from the API dashboard', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC'));

    $response = $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/dashboard')
        ->assertOk()
        ->assertJsonPath('calendar.pill_date', '2026-12-28')
        ->assertJsonPath('calendar.date', '2026-12-01')
        ->assertJsonPath('calendar.is_current_month', true)
        ->assertJsonPath('calendar.year', '2026')
        ->assertJsonPath('calendar.month_name', 'December')
        ->assertJsonPath('year', '2026');

    $cells = collect($response->json('calendar.data'));

    $today = $cells->firstWhere('today', true);
    expect($today)->not->toBeNull()
        ->and($today['day'])->toBe(28)
        ->and($today['current_month'])->toBeTrue();

    $yesterday = $cells->first(fn (array $cell) => $cell['current_month'] && $cell['day'] === 27);
    expect($yesterday['today'])->toBeFalse();
});

it('flips the dashboard day at 00:00 Manila (16:00 UTC), not at 00:00 UTC', function (string $utc, string $expectedDate, int $expectedDay, int $otherDay) {
    Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

    $user = User::factory()->admin()->create();

    // Web (Blade) dashboard.
    $web = $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $web->assertSee(Carbon::parse($expectedDate)->format('M d, Y'));
    expect($web->getContent())
        ->toMatch('/calendar-day current today">\s*'.$expectedDay.'\s*<\/div>/')
        ->not->toMatch('/calendar-day current today">\s*'.$otherDay.'\s*<\/div>/');

    // API dashboard.
    $api = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk();
    $api->assertJsonPath('calendar.pill_date', $expectedDate)
        ->assertJsonPath('calendar.is_current_month', true);

    $cells = collect($api->json('calendar.data'));
    $today = $cells->firstWhere('today', true);

    expect($today)->not->toBeNull()
        ->and($today['day'])->toBe($expectedDay)
        ->and($today['current_month'])->toBeTrue();

    $other = $cells->first(fn (array $cell) => $cell['current_month'] && $cell['day'] === $otherDay);
    expect($other['today'])->toBeFalse();
})->with([
    'Manila 2026-12-27 23:59 (15:59 UTC)' => ['2026-12-27 15:59:00', '2026-12-27', 27, 28],
    'Manila 2026-12-28 00:00 (16:00 UTC)' => ['2026-12-27 16:00:00', '2026-12-28', 28, 27],
]);

it('defaults the year and calendar to the Manila year across New Year at 00:00 Manila', function (string $utc, string $expectedYear, string $expectedPillDate, string $expectedCalendarDate) {
    Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    $user = User::factory()->admin()->create();

    $web = $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $web->assertSee(Carbon::parse($expectedPillDate)->format('M d, Y'))
        ->assertSee(Carbon::parse($expectedPillDate)->format('F Y'));

    $api = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk();
    $api->assertJsonPath('year', $expectedYear)
        ->assertJsonPath('calendar.year', $expectedYear)
        ->assertJsonPath('calendar.date', $expectedCalendarDate)
        ->assertJsonPath('calendar.pill_date', $expectedPillDate)
        ->assertJsonPath('calendar.is_current_month', true);

    expect(collect($api->json('calendar.data'))->firstWhere('today', true))
        ->not->toBeNull()
        ->and(collect($api->json('calendar.data'))->firstWhere('today', true)['day'])->toBe((int) Carbon::parse($expectedPillDate)->day);
})->with([
    'Manila 2026-12-31 23:59 (15:59 UTC)' => ['2026-12-31 15:59:00', '2026', '2026-12-31', '2026-12-01'],
    'Manila 2027-01-01 00:30 (2026-12-31 16:30 UTC)' => ['2026-12-31 16:30:00', '2027', '2027-01-01', '2027-01-01'],
]);

it('keeps the browsed month pill and current-month flag correct at the Manila boundary', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC'));
    $user = User::factory()->admin()->create();

    $api = $this->actingAs($user)
        ->getJson('/api/v1/dashboard?cal_date=2026-11-15')
        ->assertOk()
        ->assertJsonPath('calendar.pill_date', '2026-11-01')
        ->assertJsonPath('calendar.date', '2026-11-01')
        ->assertJsonPath('calendar.is_current_month', false)
        ->assertJsonPath('calendar.year', '2026')
        ->assertJsonPath('calendar.month_name', 'November');

    // No cell is "today" when browsing a different month.
    expect(collect($api->json('calendar.data'))->firstWhere('today', true))->toBeNull();

    $this->actingAs($user)
        ->get(route('dashboard', ['cal_date' => '2026-11-15']))
        ->assertOk()
        ->assertSee('Nov 01, 2026')
        ->assertSee('November 2026');
});

it('counts contracts expiring within the Manila-date window on the API dashboard', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 20:12:00', 'UTC')); // Manila 2026-12-28 04:12

    $admin = User::factory()->admin()->create();

    // Window (30 days, inclusive): 2026-12-28 .. 2027-01-27 (Manila dates).
    $endsToday = Intern::factory()->create(['status' => 'active', 'contract_end_date' => '2026-12-28']);
    $endsLastDay = Intern::factory()->create(['status' => 'active', 'contract_end_date' => '2027-01-27']);
    $endedYesterday = Intern::factory()->create(['status' => 'active', 'contract_end_date' => '2026-12-27']);
    $endsDay31 = Intern::factory()->create(['status' => 'active', 'contract_end_date' => '2027-01-28']);
    $inactiveToday = Intern::factory()->create(['status' => 'inactive', 'contract_end_date' => '2026-12-28']);

    $api = $this->actingAs($admin)->getJson('/api/v1/dashboard')->assertOk();

    expect($api->json('expiring_soon_count'))->toBe(2);

    $ids = collect($api->json('expiring_contracts'))->pluck('id');

    expect($ids)->toContain($endsToday->id)
        ->and($ids)->toContain($endsLastDay->id)
        ->and($ids)->not->toContain($endedYesterday->id)
        ->and($ids)->not->toContain($endsDay31->id)
        ->and($ids)->not->toContain($inactiveToday->id);
});
