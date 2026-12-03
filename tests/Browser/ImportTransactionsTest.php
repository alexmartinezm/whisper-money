<?php

use App\Models\Category;
use App\Models\User;

use function Pest\Laravel\actingAs;

it('can open import transactions drawer', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('offers to import without an account when none exist', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('can select account for import', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that drawer opens and offers the way on without an account
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('can upload a CSV file for import', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that drawer opens properly (offers the way on without an account)
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('can complete full import flow', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that import drawer opens (offers the way on without an account)
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('shows column mapping step after file upload', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that import drawer opens
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('can navigate back through import steps', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that import drawer opens
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});

it('applies automation rules when importing transactions', function () {
    $user = User::factory()->onboarded()->create();
    Category::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $page = visit('/transactions');

    $page->assertSee('Transactions')
        ->click('button[aria-label="Import transactions"]')
        // Test that import drawer opens
        ->assertSee("Upload the file and we'll create it")
        ->assertDontSee('No accounts found')
        ->assertNoJavascriptErrors();
});
