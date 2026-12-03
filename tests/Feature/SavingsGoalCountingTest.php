<?php

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AutomationRule;
use App\Models\Label;
use App\Models\SavingsGoal;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

function countingUser(): User
{
    return User::factory()->create(['onboarded_at' => now(), 'currency_code' => 'USD']);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function countingAccount(User $user, AccountType $type = AccountType::Savings, ?int $balance = null, array $attributes = []): Account
{
    $account = Account::factory()->create([
        'user_id' => $user->id,
        'type' => $type,
        'name' => 'High-yield savings',
        'currency_code' => 'USD',
        ...$attributes,
    ]);

    if ($balance !== null) {
        AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-01', 'balance' => 100]);
        AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-29', 'balance' => $balance]);
    }

    return $account;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createOneOffGoal(User $user, array $attributes = []): SavingsGoal
{
    test()->actingAs($user)->post('/savings-goals', [
        'name' => 'Holiday',
        'target_amount' => 500000,
        'target_date' => '2027-07-31',
        ...$attributes,
    ])->assertRedirect()->assertSessionHasNoErrors();

    return SavingsGoal::query()->where('user_id', $user->id)->where('name', $attributes['name'] ?? 'Holiday')->firstOrFail();
}

/**
 * A space $owner shares with $member, the one both are working in.
 */
function countingSharedSpace(User $member, User $owner): Space
{
    $space = Space::factory()->create(['owner_id' => $owner->id, 'personal' => false]);
    $space->members()->attach($member->id, ['id' => (string) Str::uuid(), 'role' => 'member']);

    foreach ([$member, $owner] as $user) {
        $user->forceFill(['current_space_id' => $space->id])->save();
    }

    return $space;
}

/**
 * What $member is answered, as JSON, by every form that takes the account a
 * goal counts from, given $accountId: a new one-off goal, a new monthly goal,
 * and how one of their goals counts.
 *
 * @return array<string, TestResponse>
 */
function autoTagAccountAnswers(User $member, string $accountId): array
{
    $goal = createOneOffGoal($member, ['name' => 'Decided later']);

    return [
        'one-off goal' => test()->actingAs($member)->postJson('/savings-goals', [
            'name' => 'Car',
            'target_amount' => 100000,
            'auto_tag_account_id' => $accountId,
        ]),
        'monthly goal' => test()->actingAs($member)->postJson('/savings-goals', [
            'name' => 'Emergency fund',
            'kind' => 'monthly',
            'monthly_target_type' => 'amount',
            'monthly_target_amount' => 30000,
            'auto_tag' => true,
            'auto_tag_account_id' => $accountId,
        ]),
        'how a goal counts' => test()->actingAs($member)->putJson("/savings-goals/{$goal->id}/counting", [
            'auto_tag_account_id' => $accountId,
        ]),
    ];
}

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-11-30 12:00:00')));

test('a one-off goal can count from a savings account, from now on only', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 2496000);
    $earlier = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $savings->id, 'amount' => 10000, 'transaction_date' => '2026-11-02']);

    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);

    $rule = AutomationRule::query()->findOrFail($goal->auto_tag_rule_id);
    expect($goal->auto_tag_account_id)->toBe($savings->id)
        ->and($rule->labels->pluck('id')->all())->toBe([$goal->label_id])
        // Today's balance, and the transfers already in it, are not saved for the goal.
        ->and($goal->initial_amount)->toBe(0)
        ->and($earlier->labels()->count())->toBe(0)
        ->and($goal->savedAmountInCents())->toBe(0);
});

test('ticking the option counts the account\'s balance today as already saved', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 2496000);

    $goal = createOneOffGoal($user, [
        'auto_tag_account_id' => $savings->id,
        'count_current_balance' => true,
        'initial_amount' => 999,
    ]);

    expect($goal->initial_amount)->toBe(2496000)
        ->and($goal->savedAmountInCents())->toBe(2496000);
});

test('without an account the balance option does nothing and the typed amount stands', function () {
    $user = countingUser();

    $goal = createOneOffGoal($user, ['count_current_balance' => true, 'initial_amount' => 5000]);

    expect($goal->initial_amount)->toBe(5000)
        ->and($goal->auto_tag_account_id)->toBeNull()
        ->and(AutomationRule::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('an account feeds one running goal, whatever its kind', function () {
    $user = countingUser();
    $savings = countingAccount($user);
    createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);

    $this->actingAs($user)->post('/savings-goals', [
        'name' => 'Emergency fund',
        'kind' => 'monthly',
        'monthly_target_type' => 'amount',
        'monthly_target_amount' => 30000,
        'auto_tag_account_id' => $savings->id,
    ])->assertSessionHasErrors(['auto_tag_account_id' => 'This account already feeds “Holiday”. Pick another one, or leave contributions to be linked by hand.']);

    $this->actingAs($user)->post('/savings-goals', [
        'name' => 'Car',
        'target_amount' => 100000,
        'auto_tag_account_id' => $savings->id,
    ])->assertSessionHasErrors('auto_tag_account_id');
});

test('a one-off goal only counts from a savings account', function () {
    $user = countingUser();

    $this->actingAs($user)->post('/savings-goals', [
        'name' => 'Holiday',
        'target_amount' => 500000,
        'auto_tag_account_id' => countingAccount($user, AccountType::Checking)->id,
    ])->assertSessionHasErrors('auto_tag_account_id');

    expect(SavingsGoal::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a goal decided later can start counting from an account', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 120000);
    $goal = createOneOffGoal($user);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", [
        'auto_tag_account_id' => $savings->id,
        'count_current_balance' => true,
    ])->assertRedirect("/savings-goals/{$goal->id}")->assertSessionHasNoErrors();

    $goal->refresh();
    expect($goal->auto_tag_account_id)->toBe($savings->id)
        ->and($goal->auto_tag_rule_id)->not->toBeNull()
        ->and($goal->initial_amount)->toBe(120000);
});

test('switching back to tagged transactions retires the rule and keeps what it tagged', function () {
    $user = countingUser();
    $savings = countingAccount($user);
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);
    $ruleId = $goal->auto_tag_rule_id;
    // A new transfer into the account: the rule tags it.
    $tagged = Transaction::factory()->plaintext()->create(['user_id' => $user->id, 'account_id' => $savings->id, 'amount' => 20000, 'transaction_date' => '2026-11-30']);
    expect($tagged->labels()->pluck('labels.id')->all())->toBe([$goal->label_id]);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", [
        'auto_tag_account_id' => null,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $goal->refresh();
    expect($goal->auto_tag_account_id)->toBeNull()
        ->and($goal->auto_tag_rule_id)->toBeNull()
        ->and(AutomationRule::query()->find($ruleId))->toBeNull()
        ->and($goal->savedAmountInCents())->toBe(20000);
});

test('a rule the user gave other actions keeps them when the goal stops following the account', function () {
    $user = countingUser();
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => countingAccount($user)->id]);
    $rule = AutomationRule::query()->findOrFail($goal->auto_tag_rule_id);
    $rule->update(['action_note' => 'Moved to savings']);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", ['auto_tag_account_id' => null])->assertRedirect();

    expect($rule->fresh())->not->toBeNull()
        ->and($rule->fresh()->labels()->count())->toBe(0);
});

test('keeping the same account leaves its rule alone', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 50000);
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);
    $ruleId = $goal->auto_tag_rule_id;

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", [
        'auto_tag_account_id' => $savings->id,
        'count_current_balance' => true,
    ])->assertSessionHasNoErrors();

    expect($goal->fresh()->auto_tag_rule_id)->toBe($ruleId)
        ->and($goal->fresh()->initial_amount)->toBe(50000)
        ->and(AutomationRule::query()->where('user_id', $user->id)->count())->toBe(1);
});

test('how a goal counts can only be changed on a running one-off goal of your own', function (Closure $goal) {
    $user = countingUser();

    $this->actingAs($user)->put('/savings-goals/'.$goal($user)->id.'/counting', [
        'auto_tag_account_id' => null,
    ])->assertForbidden();
})->with([
    'monthly goal' => [fn (User $user) => SavingsGoal::factory()->monthly()->create(['user_id' => $user->id])],
    'archived goal' => [fn (User $user) => SavingsGoal::factory()->create(['user_id' => $user->id, 'archived_at' => now()])],
    'someone else\'s goal' => [fn (User $user) => SavingsGoal::factory()->create(['user_id' => countingUser()->id])],
]);

test('the budgets page lists savings accounts with their balance and the goal each feeds', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 2496000);
    createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);

    $this->actingAs($user)
        ->get('/budgets', ['X-Inertia-Partial-Data' => 'autoTagAccounts', 'X-Inertia-Partial-Component' => 'budgets/index', 'X-Inertia' => 'true'])
        ->assertJsonPath('props.autoTagAccounts.0.id', $savings->id)
        ->assertJsonPath('props.autoTagAccounts.0.balance', 2496000)
        ->assertJsonPath('props.autoTagAccounts.0.used_by', 'Holiday');
});

test('the goal page offers its own account as free to keep', function () {
    $user = countingUser();
    $savings = countingAccount($user);
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);

    $this->actingAs($user)
        ->get("/savings-goals/{$goal->id}", ['X-Inertia-Partial-Data' => 'autoTagAccounts', 'X-Inertia-Partial-Component' => 'savings-goals/show', 'X-Inertia' => 'true'])
        ->assertJsonPath('props.autoTagAccounts.0.used_by', null);
});

test('a fresh goal starts this month rather than reading on track', function () {
    $user = countingUser();
    $goal = createOneOffGoal($user);

    $this->actingAs($user)->get("/savings-goals/{$goal->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.status', 'starting')
            // Created in the month's last days: the first verdict waits for December.
            ->where('stats.first_check', '2026-12-31'));
});

test('nothing is late during the first month', function () {
    $start = Carbon::parse('2026-11-02');
    $target = Carbon::parse('2027-07-31');

    // Nothing added yet: no pace to be on.
    expect(SavingsGoal::project(0, 500000, $start, $target, Carbon::parse('2026-11-03'))['status'])->toBe('starting')
        // Behind the ideal line, but the first month is not over.
        ->and(SavingsGoal::project(100, 500000, $start, $target, Carbon::parse('2026-11-29'))['status'])->toBe('starting')
        // Ahead stays ahead.
        ->and(SavingsGoal::project(200000, 500000, $start, $target, Carbon::parse('2026-11-29'))['status'])->toBe('ahead')
        // Once the first month is over, nothing saved is behind.
        ->and(SavingsGoal::project(0, 500000, $start, $target, Carbon::parse('2026-12-02'))['status'])->toBe('behind');
});

test('a target inside the first month gets its verdict right away', function () {
    $stats = SavingsGoal::project(0, 500000, Carbon::parse('2026-11-02'), Carbon::parse('2026-11-20'), Carbon::parse('2026-11-10'));

    expect($stats['status'])->toBe('behind');
});

test('counting an account\'s balance does not count twice what the goal already tagged', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 300000);
    $goal = createOneOffGoal($user, ['initial_amount' => 1000]);
    $tagged = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $savings->id, 'amount' => 50000, 'transaction_date' => '2026-11-30']);
    $tagged->labels()->attach($goal->label_id);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", [
        'auto_tag_account_id' => $savings->id,
        'count_current_balance' => true,
    ])->assertSessionHasNoErrors();

    expect($goal->fresh()->savedAmountInCents())->toBe(300000);
});

test('a balance in another currency is not taken as saved', function () {
    $user = countingUser();
    $savings = countingAccount($user, balance: 300000);
    $savings->update(['currency_code' => 'EUR']);

    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id, 'count_current_balance' => true]);

    expect($goal->initial_amount)->toBe(0)
        ->and($goal->auto_tag_account_id)->toBe($savings->id);
});

test('a goal with money added on pace during its first month reads on track', function () {
    $start = Carbon::parse('2026-11-01');

    $stats = SavingsGoal::project(37000, 500000, $start, Carbon::parse('2027-07-31'), Carbon::parse('2026-11-21'));

    expect($stats['status'])->toBe('on_track')
        ->and($stats['first_check'])->toBe('2026-11-30');
});

test('an account whose name is still encrypted on the device cannot be counted from, so no rule stores its ciphertext', function () {
    $user = countingUser();
    $savings = countingAccount($user);
    $savings->forceFill(['name' => 'c2VjcmV0', 'name_iv' => 'aXZpdml2aXZpdml2', 'encrypted' => true])->save();
    $goal = createOneOffGoal($user);

    $this->actingAs($user)->post('/savings-goals', [
        'name' => 'Car',
        'target_amount' => 100000,
        'auto_tag_account_id' => $savings->id,
    ])->assertSessionHasErrors('auto_tag_account_id');

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", [
        'auto_tag_account_id' => $savings->id,
    ])->assertSessionHasErrors('auto_tag_account_id');

    expect($goal->fresh()->auto_tag_account_id)->toBeNull()
        ->and(SavingsGoal::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(AutomationRule::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('the balance counted as saved is the one of the owner\'s today, on either side of UTC', function (string $timezone, string $utcNow, int $expected) {
    $this->travelTo(Carbon::parse($utcNow, 'UTC'));
    $user = countingUser();
    $user->update(['timezone' => $timezone]);
    $savings = countingAccount($user, balance: 120000);
    // Dated the owner's today in the east, still tomorrow for the owner in the west.
    AccountBalance::factory()->create(['account_id' => $savings->id, 'balance_date' => '2026-11-30', 'balance' => 150000]);

    $goal = createOneOffGoal($user, ['auto_tag_account_id' => $savings->id, 'count_current_balance' => true]);

    expect($goal->initial_amount)->toBe($expected);
})->with([
    // 00:30 on 30 November in Auckland, 29 November in UTC.
    'east of UTC, just after the owner\'s midnight' => ['Pacific/Auckland', '2026-11-29 11:30:00', 150000],
    // 23:30 on 29 November in Los Angeles, 30 November in UTC.
    'west of UTC, just before the owner\'s midnight' => ['America/Los_Angeles', '2026-11-30 07:30:00', 120000],
]);

test('another member\'s account is refused without naming the goal it feeds', function () {
    $member = countingUser();
    $owner = countingUser();
    $space = countingSharedSpace($member, $owner);
    $theirs = countingAccount($owner, attributes: ['space_id' => $space->id]);
    SavingsGoal::factory()->create(['user_id' => $owner->id, 'space_id' => $space->id, 'name' => 'Secret surgery', 'auto_tag_account_id' => $theirs->id]);

    foreach (autoTagAccountAnswers($member, $theirs->id) as $form => $response) {
        $response->assertUnprocessable();

        expect($response->json('errors.auto_tag_account_id'))->toBe(['Pick one of your savings accounts.'], $form)
            ->and($response->getContent())->not->toContain('Secret surgery');
    }
});

test('the member\'s own account another member\'s goal feeds is refused without naming that goal', function () {
    $member = countingUser();
    $owner = countingUser();
    $space = countingSharedSpace($member, $owner);
    $mine = countingAccount($member, attributes: ['space_id' => $space->id]);
    // MCP tools are space-wide: an agent can point the owner's goal at it.
    SavingsGoal::factory()->create(['user_id' => $owner->id, 'space_id' => $space->id, 'name' => 'Secret surgery', 'auto_tag_account_id' => $mine->id]);

    foreach (autoTagAccountAnswers($member, $mine->id) as $form => $response) {
        $response->assertUnprocessable();

        expect($response->json('errors.auto_tag_account_id'))->toBe(['This account already feeds another goal. Pick another one, or leave contributions to be linked by hand.'], $form)
            ->and($response->getContent())->not->toContain('Secret surgery');
    }
});

test('the goal of your own that already feeds an account is named', function () {
    $user = countingUser();
    $savings = countingAccount($user);
    createOneOffGoal($user, ['auto_tag_account_id' => $savings->id]);

    foreach (autoTagAccountAnswers($user, $savings->id) as $form => $response) {
        $response->assertUnprocessable();

        expect($response->json('errors.auto_tag_account_id'))->toBe(['This account already feeds “Holiday”. Pick another one, or leave contributions to be linked by hand.'], $form);
    }
});

test('a rule the user rewrote to tag their own label stays when the goal changes how it counts', function (Closure $counting) {
    $user = countingUser();
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => countingAccount($user)->id]);
    $rule = AutomationRule::query()->findOrFail($goal->auto_tag_rule_id);
    // The user swaps the goal's label for one of their own, and nothing else.
    $own = Label::factory()->create(['user_id' => $user->id]);
    $rule->labels()->sync([$own->id]);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", $counting($user))
        ->assertRedirect()->assertSessionHasNoErrors();

    // Not fresh(): it would find the rule soft-deleted too.
    $kept = AutomationRule::query()->find($rule->id);
    expect($kept)->not->toBeNull()
        ->and($kept->labels()->pluck('labels.id')->all())->toBe([$own->id])
        ->and($goal->fresh()->auto_tag_rule_id)->not->toBe($rule->id);
})->with([
    'to tagged transactions' => [fn (User $user) => ['auto_tag_account_id' => null]],
    'to another account' => [fn (User $user) => ['auto_tag_account_id' => countingAccount($user, attributes: ['name' => 'Rainy day'])->id]],
]);

test('a rule left as the goal made it goes when the goal follows another account', function () {
    $user = countingUser();
    $goal = createOneOffGoal($user, ['auto_tag_account_id' => countingAccount($user)->id]);
    $ruleId = $goal->auto_tag_rule_id;
    $other = countingAccount($user, attributes: ['name' => 'Rainy day']);

    $this->actingAs($user)->put("/savings-goals/{$goal->id}/counting", ['auto_tag_account_id' => $other->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $goal->refresh();
    expect(AutomationRule::query()->find($ruleId))->toBeNull()
        ->and($goal->auto_tag_account_id)->toBe($other->id)
        ->and(AutomationRule::query()->findOrFail($goal->auto_tag_rule_id)->labels->pluck('id')->all())->toBe([$goal->label_id]);
});

test('an account whose name is still encrypted on the device is not offered to count from', function () {
    $user = countingUser();
    $plain = countingAccount($user);
    $encrypted = countingAccount($user, attributes: ['name' => 'c2VjcmV0', 'name_iv' => 'aXZpdml2aXZpdml2', 'encrypted' => true]);
    $goal = createOneOffGoal($user);

    $offered = fn (string $url, string $component) => collect($this->actingAs($user)
        ->get($url, ['X-Inertia-Partial-Data' => 'autoTagAccounts', 'X-Inertia-Partial-Component' => $component, 'X-Inertia' => 'true'])
        ->json('props.autoTagAccounts'))->pluck('id')->all();

    expect($offered('/budgets', 'budgets/index'))->toBe([$plain->id])
        ->and($offered("/savings-goals/{$goal->id}", 'savings-goals/show'))->toBe([$plain->id])
        ->and($encrypted->name_iv)->not->toBeNull();
});
