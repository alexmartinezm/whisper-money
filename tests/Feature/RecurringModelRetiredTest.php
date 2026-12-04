<?php

use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * The fork's own recurring model is retired: upstream's Forecast and the
 * Transactions page's "Recurring charges" panel replace it. No web route
 * reaches it any more. Upstream's panel lives under `forecast/recurring-charges`
 * and is not affected.
 */

it('answers 404 on every path the retired Recurring page used to serve', function (string $method, string $uri) {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)->json($method, $uri)->assertNotFound();
})->with([
    'the page' => ['GET', '/recurring'],
    'renaming a series' => ['PATCH', '/recurring/01k0000000000000000000000'],
    'deleting a series' => ['DELETE', '/recurring/01k0000000000000000000000'],
    'asking for a rescan' => ['POST', '/recurring/detect'],
    'polling a rescan' => ['GET', '/recurring/detect/status/some-job'],
]);

it('serves the retired Recurring page as a 404 page to a signed-in user', function () {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)->get('/recurring')->assertNotFound();
});

it('has no named route of the retired Recurring page left', function () {
    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RoutingRoute $route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'recurring.'))
        ->values()
        ->all();

    expect($names)->toBe([])
        ->and(Route::has('recurring.index'))->toBeFalse();
});
