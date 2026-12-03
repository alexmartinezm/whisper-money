<?php

use App\Features\RecurringChargesInTransactions;
use App\Models\User;
use Laravel\Pennant\Feature;

use function Pest\Laravel\actingAs;

/**
 * The browser's back (a phone's back gesture) closes what the Transactions
 * page opened on top of itself, innermost first, instead of leaving for the
 * page before it. The transaction dialog does it for everyone; the recurring
 * charges panel only exists with its flag on.
 */
beforeEach(function () {
    config(['subscriptions.enabled' => false]);

    $this->user = User::factory()->onboarded()->create([
        'currency_code' => 'EUR',
        'paywall_seen_at' => now(),
    ]);
    recurringChargesHistory($this->user);

    actingAs($this->user);
});

/**
 * Opens Transactions coming from the Dashboard, so there is a page to go back
 * to, once its list has loaded: a click before that can miss on a slow run.
 */
function transactionsFromDashboard(int $width, int $height): mixed
{
    $page = visit('/dashboard')->resize($width, $height);

    return $page->navigate('/transactions')->assertSee('39 transactions loaded');
}

function goBack(mixed $page): mixed
{
    $page->script('window.history.back()');

    return $page->wait(1);
}

/**
 * Tags the page's header actions, which every user has, so a back that
 * remounted the page (Inertia restoring it from history) shows as the tag
 * being gone.
 */
function tagPage(mixed $page): mixed
{
    $page->script("document.querySelector('[data-testid=\"transactions-header-actions\"]').dataset.tag = 'kept'");

    return $page;
}

function assertNotRemounted(mixed $page): mixed
{
    return $page->assertPresent('[data-testid="transactions-header-actions"][data-tag="kept"]');
}

it('closes a recurring charge, then the panel, before leaving the page', function () {
    // The detector reads the owner's today: the day the history was booked for.
    $this->travelTo('2026-11-26 12:00:00');
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);

    $page = transactionsFromDashboard(390, 844)
        ->click('[data-testid="recurring-charges-button"]')
        ->assertVisible('[data-test="recurring-charges-panel"]')
        ->click('Netflix')
        ->assertVisible('[data-test="recurring-charge-detail"]');
    tagPage($page);

    assertNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[data-test="recurring-charge-detail"]')
        ->assertVisible('[data-test="recurring-charges-list"]');

    assertNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[data-test="recurring-charges-panel"]');

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('closes the transaction dialog before leaving the page, with no flag on', function () {
    $page = transactionsFromDashboard(390, 844)
        ->click('MAPFRE HOGAR')
        ->assertVisible('[role="dialog"]');
    tagPage($page);

    assertNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[role="dialog"]')
        ->assertSee('MAPFRE HOGAR');

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('leaves the page as before once the dialog closed from its own button', function () {
    $page = transactionsFromDashboard(1440, 900)
        ->click('MAPFRE HOGAR')
        ->assertVisible('[role="dialog"]');
    tagPage($page)
        ->click('[role="dialog"] [data-slot="dialog-close"]')
        ->wait(1)
        ->assertMissing('[role="dialog"]');
    assertNotRemounted($page);

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});
