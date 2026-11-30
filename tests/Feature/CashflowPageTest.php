<?php

use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

test('guests are redirected to registration', function () {
    $this->get(route('cashflow'))->assertRedirect(route('register'));
});

test('period prop is null when no query param given', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow'))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', null)
                ->where('periodType', 'month')
        );
});

test('valid month period query param is passed to page props', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period' => '2025-03']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', '2025-03')
                ->where('periodType', 'month')
        );
});

test('valid quarter period query param is passed to page props', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period_type' => 'quarter', 'period' => '2025-Q3']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', '2025-Q3')
                ->where('periodType', 'quarter')
        );
});

test('valid year period query param is passed to page props', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period_type' => 'year', 'period' => '2025']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', '2025')
                ->where('periodType', 'year')
        );
});

test('invalid period query param is sanitized to null', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period' => 'not-a-date']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', null)
                ->where('periodType', 'month')
        );
});

test('malformed period format is rejected', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period' => '2025-3']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', null)
                ->where('periodType', 'month')
        );
});

test('period must match selected period type', function () {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', ['period_type' => 'quarter', 'period' => '2025-03']))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('cashflow/index')
                ->where('period', null)
                ->where('periodType', 'quarter')
        );
});

test('a custom range is read from the query, and dropped when it is not a real range', function (array $query, string $expectedPeriodType, ?string $expectedFrom, ?string $expectedTo) {
    $this->actingAs(User::factory()->onboarded()->create());

    $this->get(route('cashflow', $query))
        ->assertOk()
        ->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('periodType', $expectedPeriodType)
                ->where('from', $expectedFrom)
                ->where('to', $expectedTo)
        );
})->with([
    'valid range' => [['period_type' => 'custom', 'from' => '2026-09-01', 'to' => '2026-11-30'], 'custom', '2026-09-01', '2026-11-30'],
    'one day' => [['period_type' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-01'], 'custom', '2026-09-01', '2026-09-01'],
    'backwards' => [['period_type' => 'custom', 'from' => '2026-11-30', 'to' => '2026-09-01'], 'month', null, null],
    'not a real date' => [['period_type' => 'custom', 'from' => '2026-02-31', 'to' => '2026-03-31'], 'month', null, null],
    'missing end' => [['period_type' => 'custom', 'from' => '2026-09-01'], 'month', null, null],
    'longer than ten years' => [['period_type' => 'custom', 'from' => '2000-01-01', 'to' => '2026-01-01'], 'month', null, null],
    'range without the custom type' => [['from' => '2026-09-01', 'to' => '2026-11-30'], 'month', null, null],
]);

test('the comparison and the isolated category are read from the query', function () {
    $this->actingAs(User::factory()->onboarded()->create());
    $categoryId = (string) Str::uuid();

    $this->get(route('cashflow', ['compare' => 1, 'category' => $categoryId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('compare', true)->where('category', $categoryId));

    $this->get(route('cashflow', ['category' => $categoryId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('compare', false)->where('category', null));

    $this->get(route('cashflow', ['compare' => 1, 'category' => 'not-a-uuid']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('compare', true)->where('category', null));
});
