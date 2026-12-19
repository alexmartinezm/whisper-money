<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The browser's back (a phone's back gesture) closes what the Transactions
 * page opened on top of itself, innermost first, instead of leaving for the
 * page before it.
 */
beforeEach(function () {
    config(['subscriptions.enabled' => false]);

    // A frozen clock: the history below is built for this day, and a charge more
    // than a week overdue counts as stopped, so on a later date Netflix would
    // drop out of the recurring charges panel.
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->create([
        'currency_code' => 'EUR',
        'paywall_seen_at' => now(),
    ]);
    [$this->checking] = recurringChargesHistory($this->user);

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

function historyEntryIndex(mixed $page): int
{
    return (int) $page->script('navigation.currentEntry.index');
}

/**
 * A modal closed from the page pops its own entry with a `history.go(-1)` that
 * lands later on a busy page (see useBackCloses), and a back made before it
 * lands is taken for that pop: it stays on the page instead of leaving it.
 */
function assertBackOnHistoryEntry(mixed $page, int $index): mixed
{
    return $page->assertScript('navigation.currentEntry.index', $index);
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

it('closes the transaction dialog before leaving the page', function () {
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

/**
 * Opens the user menu sheet from the bottom bar's More tab, with the tab
 * tagged so a back that remounted the page shows as the tag being gone.
 */
function openUserMenuSheet(mixed $page): mixed
{
    $page->script("document.querySelector('[data-test=\"mobile-nav-more\"]').dataset.tag = 'kept'");

    return $page->click('[data-test="mobile-nav-more"]')
        ->assertVisible('[data-testid="user-menu-sheet"]');
}

function assertMenuNotRemounted(mixed $page): mixed
{
    return $page->assertPresent('[data-test="mobile-nav-more"][data-tag="kept"]');
}

it('closes the user menu sheet before leaving the page', function () {
    $page = openUserMenuSheet(transactionsFromDashboard(390, 844));

    assertMenuNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[data-testid="user-menu-sheet"]');

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('leaves a level of the user menu sheet, then the sheet, before leaving the page', function () {
    $page = openUserMenuSheet(transactionsFromDashboard(390, 844))
        ->click('[data-testid="user-menu-sheet"] [data-level="settings"]')
        ->assertVisible('[data-testid="user-menu-sheet"] h2[tabindex="-1"]');

    assertMenuNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertVisible('[data-testid="user-menu-sheet"] [data-level="settings"]')
        ->assertMissing('[data-testid="user-menu-sheet"] h2[tabindex="-1"]');

    assertMenuNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[data-testid="user-menu-sheet"]');

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('keeps the visit when an entry of the user menu sheet navigates', function () {
    $page = openUserMenuSheet(transactionsFromDashboard(390, 844))
        ->click('[data-testid="user-menu-sheet"] a[href$="/accounts"]')
        ->wait(1)
        ->assertPathIs('/accounts')
        ->assertMissing('[data-testid="user-menu-sheet"]');

    goBack($page)->assertPathIs('/transactions');
    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('keeps the visit when an entry inside a level of the user menu sheet navigates', function () {
    $page = openUserMenuSheet(transactionsFromDashboard(390, 844))
        ->click('[data-testid="user-menu-sheet"] [data-level="settings"]')
        ->click('[data-testid="user-menu-sheet"] a[href$="/settings/connections"]')
        ->wait(1)
        ->assertPathIs('/settings/connections')
        ->assertMissing('[data-testid="user-menu-sheet"]');

    goBack($page)->assertPathIs('/transactions');
    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('keeps the visit when the entry tapped was already prefetched', function () {
    // A prefetched visit can resolve before the sheet's entry is popped.
    $page = openUserMenuSheet(transactionsFromDashboard(390, 844))
        ->hover('[data-testid="user-menu-sheet"] a[href$="/accounts"]')
        ->wait(2)
        ->click('[data-testid="user-menu-sheet"] a[href$="/accounts"]')
        ->wait(1)
        ->assertPathIs('/accounts')
        ->assertMissing('[data-testid="user-menu-sheet"]');

    goBack($page)->assertPathIs('/transactions');
    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('closes the delete confirmation the transaction dialog hands over to', function () {
    // Delete closes the dialog and opens the confirmation in one go: the
    // confirmation's entry waits for the dialog's to be popped.
    $page = transactionsFromDashboard(390, 844)
        ->click('MAPFRE HOGAR')
        ->assertVisible('[role="dialog"]');
    tagPage($page)
        ->click('[role="dialog"] button:has-text("Delete")')
        ->assertVisible('[role="alertdialog"]');

    assertNotRemounted(goBack($page))
        ->assertPathIs('/transactions')
        ->assertMissing('[role="alertdialog"]')
        ->assertMissing('[role="dialog"]');

    goBack($page)->assertPathIs('/dashboard')->assertNoJavascriptErrors();
});

it('closes the account edit drawer before leaving the page', function () {
    // On a phone the account's edit dialog is a drawer, and back closes it
    // like any other modal, discarding what was typed as Escape does.
    $account = "/accounts/{$this->checking->id}";
    // Once the account's list has loaded, as transactionsFromDashboard()
    // waits: a click on a page still rendering can run out of time after its
    // pointerdown opened the menu, and the retried click then finds the
    // trigger behind the open menu.
    $page = visit('/accounts')->resize(390, 844)
        ->navigate($account)
        ->assertSee('32 transactions total')
        ->click('[aria-label="More options"]')
        ->click('[role="menuitem"]:has-text("Edit…")')
        ->assertVisible('[data-vaul-drawer]');
    $page->script("document.querySelector('[aria-label=\"More options\"]').dataset.tag = 'kept'");

    goBack($page)
        ->assertPresent('[aria-label="More options"][data-tag="kept"]')
        ->assertPathIs($account)
        ->assertMissing('[data-vaul-drawer]');

    goBack($page)->assertPathIs('/accounts')->assertNoJavascriptErrors();
});

it('closes the integration requests onto the dashboard, and back then leaves it', function () {
    // /integration-requests is the dashboard with the drawer open on top.
    // Closing it visits the dashboard in that URL's place, so the next back
    // leaves for the page before instead of opening the drawer again.
    $page = visit('/accounts')->resize(390, 844);
    $integrationRequestsEntry = historyEntryIndex($page) + 1;

    $page->navigate('/integration-requests')
        ->assertVisible('[data-vaul-drawer]')
        ->keys('[data-vaul-drawer]', 'Escape')
        ->wait(2)
        ->assertPathIs('/dashboard')
        ->assertMissing('[data-vaul-drawer]');
    assertBackOnHistoryEntry($page, $integrationRequestsEntry);

    goBack($page)
        ->assertPathIs('/accounts')
        ->assertMissing('[data-vaul-drawer]')
        ->assertNoJavascriptErrors();
});

it('closes the integration requests on back too, and the next back leaves', function () {
    // The visitor has touched the page, as in every other case here, where
    // the modal opens on a click.
    $page = visit('/accounts')->resize(390, 844)
        ->navigate('/integration-requests')
        ->assertVisible('[data-vaul-drawer]')
        ->click('[data-slot="drawer-title"]');

    goBack($page)
        ->wait(1)
        ->assertPathIs('/dashboard')
        ->assertMissing('[data-vaul-drawer]');

    goBack($page)
        ->assertPathIs('/accounts')
        ->assertMissing('[data-vaul-drawer]')
        ->assertNoJavascriptErrors();
});
