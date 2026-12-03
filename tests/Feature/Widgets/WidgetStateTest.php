<?php

use App\Enums\WidgetOrigin;
use App\Features\CustomDashboards;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\WidgetDefinition;
use App\Services\Widgets\InvalidWidget;
use App\Services\Widgets\WidgetDefinitionService;
use App\Services\Widgets\WidgetRules;
use App\Services\Widgets\WidgetStateSchema;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/**
 * The rent widget of the plan: the rent the user expects each month and the
 * months they marked as not expected. Its owner has the CustomDashboards
 * flag, the only gate on user widgets here, unless $user says otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function rentWidget(?User $user = null, array $attributes = []): WidgetDefinition
{
    if ($user === null) {
        $user = User::factory()->onboarded()->create();
        Feature::for($user)->activate(CustomDashboards::class);
    }

    return WidgetDefinition::factory()->for($user)->declaringState([
        'expectedRent' => ['type' => 'record', 'of' => 'number', 'default' => []],
        'skippedMonths' => ['type' => 'array', 'of' => 'string', 'default' => []],
        'note' => ['type' => 'string'],
    ])->create($attributes);
}

describe('writing it from the dashboard', function () {
    it('keeps the value the owner writes, with when', function () {
        $this->freezeTime();
        $widget = rentWidget();

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'skippedMonths', 'value' => ['2026-08']])
            ->assertOk()
            ->assertExactJson(['key' => 'skippedMonths', 'value' => ['2026-08'], 'updated_at' => now()->toIso8601String()]);

        expect($widget->fresh())
            ->state->toBe(['skippedMonths' => ['value' => ['2026-08'], 'updated_at' => now()->toIso8601String()]])
            ->revision->toBe(1);
    });

    it('leaves the other keys as they are: the last write of each key wins', function () {
        $widget = rentWidget();
        $owner = $widget->user;

        $this->actingAs($owner)->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'first'])->assertOk();
        $this->actingAs($owner)->patchJson(route('widgets.state.update', $widget), ['key' => 'expectedRent', 'value' => ['2026-11' => 950]])->assertOk();
        $this->actingAs($owner)->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'second'])->assertOk();

        expect($widget->fresh()->stateValues())->toEqual([
            'expectedRent' => (object) ['2026-11' => 950],
            'skippedMonths' => [],
            'note' => 'second',
        ]);
    });

    it('answers an empty record as an object', function () {
        $widget = rentWidget();

        $response = $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'expectedRent', 'value' => (object) []])
            ->assertOk();

        expect($response->getContent())->toContain('"value":{}');
    });

    it('keeps text as it was typed: empty, spaced, or the word null', function (string $key, mixed $value) {
        $widget = rentWidget();

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => $key, 'value' => $value])
            ->assertOk()
            ->assertJsonPath('value', $value);

        expect($widget->fresh()->stateValues()[$key])->toBe($value);
    })->with([
        'empty string' => ['note', ''],
        'spaces kept' => ['note', '  rent  '],
        'the word null' => ['note', 'null'],
        'a blank entry' => ['skippedMonths', ['2026-08', '']],
    ]);

    it('refuses a key the manifest does not declare, or a value its declaration does not take', function (string $key, mixed $value) {
        $widget = rentWidget();

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => $key, 'value' => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        expect($widget->fresh()->state)->toBeNull();
    })->with([
        'undeclared key' => ['rent', 950],
        'inherited name' => ['constructor', 'x'],
        'number for a string' => ['note', 5],
        'list of numbers for strings' => ['skippedMonths', [1, 2]],
        'record for a list' => ['skippedMonths', ['a' => 'b']],
        'nested list' => ['skippedMonths', [['2026-08']]],
        'nested record' => ['expectedRent', ['2026-11' => ['amount' => 950]]],
        'record key too long' => ['expectedRent', [str_repeat('k', WidgetStateSchema::MaxRecordKeyLength + 1) => 1]],
        'empty record key' => ['expectedRent', ['' => 1]],
        'null' => ['note', null],
        'boolean for a string' => ['note', true],
    ]);

    it('refuses a number JSON can only write as infinite', function () {
        $widget = rentWidget();

        $this->actingAs($widget->user)
            ->call('PATCH', route('widgets.state.update', $widget), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"key":"expectedRent","value":{"2026-11":1e999}}')
            ->assertUnprocessable();

        expect($widget->fresh()->state)->toBeNull();
    });

    it('refuses a value that would take the state past its size, alone or with the rest', function () {
        $widget = rentWidget();
        $owner = $widget->user;
        $half = str_repeat('x', intdiv(WidgetStateSchema::MaxBytes, 2));

        $this->actingAs($owner)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => str_repeat('x', WidgetStateSchema::MaxBytes)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->actingAs($owner)->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => $half])->assertOk();
        $this->actingAs($owner)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'skippedMonths', 'value' => [$half]])
            ->assertUnprocessable();

        expect(array_keys($widget->fresh()->state))->toBe(['note']);
    });

    it('weighs text as UTF-8, as the SDK does, up to the last byte', function (string $character, int $width) {
        $widget = rentWidget();
        $owner = $widget->user;
        // {"note":"…"} is 11 bytes around the text.
        $fits = intdiv(WidgetStateSchema::MaxBytes - 11, $width);

        $this->actingAs($owner)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => str_repeat($character, $fits + 1)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->actingAs($owner)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => str_repeat($character, $fits)])
            ->assertOk();

        expect($widget->fresh()->stateValues()['note'])->toBe(str_repeat($character, $fits))
            ->and(WidgetStateSchema::bytes(['note' => str_repeat($character, $fits)]))->toBeLessThanOrEqual(WidgetStateSchema::MaxBytes)
            ->and(WidgetStateSchema::bytes(['note' => str_repeat($character, $fits + 1)]))->toBeGreaterThan(WidgetStateSchema::MaxBytes);
    })->with([
        'two-byte letters' => ['ñ', 2],
        'four-byte emoji' => ['🏠', 4],
        'slashes, unescaped' => ['/', 1],
    ]);

    it('weighs a number as PHP writes it, within the margin the SDK counts', function () {
        $user = User::factory()->onboarded()->create();
        Feature::for($user)->activate(CustomDashboards::class);
        $widget = WidgetDefinition::factory()->for($user)->declaringState([
            'n' => ['type' => 'array', 'of' => 'number', 'default' => []],
        ])->create();
        // The list as JavaScript writes it: 1e21 is 1e+21 there, 1.0e+21 here.
        $write = fn (int $ones) => $this->actingAs($user)->call(
            'PATCH',
            route('widgets.state.update', $widget),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"key":"n","value":[1e+21'.str_repeat(',1', $ones).']}',
        );

        // The most the SDK takes (state.test.tsx): 16,381 bytes in JavaScript, 16,383 here.
        $write(8184)->assertOk();
        // One more fits in JavaScript's 16,383 bytes but not in PHP's 16,385: the SDK refuses it too.
        $write(8185)->assertUnprocessable()->assertJsonValidationErrors('value');

        expect(WidgetStateSchema::bytes(['n' => [1e21, ...array_fill(0, 8184, 1)]]))->toBe(WidgetStateSchema::MaxBytes - 1);
    });

    it('refuses text that is not UTF-8, which JSON cannot weigh or keep', function (string $key, mixed $value) {
        $widget = rentWidget();

        expect(fn () => app(WidgetDefinitionService::class)->setState($widget, [$key => $value]))
            ->toThrow(InvalidWidget::class);

        expect($widget->fresh()->state)->toBeNull()
            ->and(WidgetStateSchema::bytes([$key => $value]))->toBe(PHP_INT_MAX);
    })->with([
        'a string' => ['note', "caf\xE9"],
        'a list item' => ['skippedMonths', ["\xB1"]],
        'a record key' => ['expectedRent', ["\xB1" => 1]],
    ]);

    it('caps the key a write names at the longest a manifest may declare', function () {
        $widget = rentWidget();

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => str_repeat('k', WidgetStateSchema::MaxKeyLength + 1), 'value' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('key');
    });

    it('answers the state entry only, never the widget\'s code', function () {
        $widget = rentWidget();

        $response = $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertOk();

        expect(array_keys($response->json()))->toBe(['key', 'value', 'updated_at'])
            ->and($response->getContent())->not->toContain($widget->compiled_js);
    });

    it('does not let another user write it, answering as the other widget routes do', function () {
        $widget = rentWidget();
        $other = User::factory()->onboarded()->create();
        Feature::for($other)->activate(CustomDashboards::class);

        $this->actingAs($other)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'mine'])
            ->assertNotFound();

        expect($widget->fresh()->state)->toBeNull();
    });

    it('refuses its owner without the CustomDashboards flag', function () {
        $widget = rentWidget(User::factory()->onboarded()->create());

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertForbidden();

        expect($widget->fresh()->state)->toBeNull();
    });

    it('keeps the shared demo account from writing it', function () {
        config(['app.demo.email' => 'demo@example.test']);
        $demo = User::factory()->onboarded()->create(['email' => 'demo@example.test']);
        Feature::for($demo)->activate(CustomDashboards::class);
        $widget = rentWidget($demo);

        $this->actingAs($demo)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is not available on the demo account.');

        expect($widget->fresh()->state)->toBeNull();
    });

    it('throttles writes per user', function () {
        $widget = rentWidget();

        foreach (range(1, 120) as $attempt) {
            $this->actingAs($widget->user)->patchJson(route('widgets.state.update', $widget), ['key' => 'rent', 'value' => 1])->assertUnprocessable();
        }

        $this->actingAs($widget->user)->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])->assertTooManyRequests();

        expect($widget->fresh()->state)->toBeNull();
    });
});

describe('a widget the widget rules have not cleared', function () {
    it('writes the state of a widget saved under older rules without serving or checking its code', function () {
        $widget = rentWidget(attributes: ['rules_version' => WidgetRules::VERSION - 1]);
        $module = $widget->compiled_js;

        $response = $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertOk();

        expect(array_keys($response->json()))->toBe(['key', 'value', 'updated_at'])
            ->and($widget->fresh())
            ->compiled_js->toBe($module)
            ->rules_version->toBe(WidgetRules::VERSION - 1);
    });

    it('keeps a neutralised widget inert: a write never brings its module back', function () {
        $widget = rentWidget(attributes: [
            'compiled_js' => WidgetRules::InertModule,
            'last_error' => ['revision' => 1, 'phase' => WidgetRules::ErrorPhase, 'message' => 'blocked', 'stack' => null, 'component_stack' => null, 'errors' => []],
        ]);

        $response = $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertOk();

        expect(array_keys($response->json()))->toBe(['key', 'value', 'updated_at'])
            ->and($widget->fresh())
            ->compiled_js->toBe(WidgetRules::InertModule)
            ->last_error->phase->toBe(WidgetRules::ErrorPhase);
    });

    it('takes no write while its saved manifest no longer passes the manifest rules', function () {
        $widget = rentWidget();
        $manifest = $widget->manifest;
        $manifest['data'] = ['gone' => ['endpoint' => 'GET /not-an-endpoint']];
        $widget->forceFill(['manifest' => $manifest])->save();

        $this->actingAs($widget->user)
            ->patchJson(route('widgets.state.update', $widget), ['key' => 'note', 'value' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        expect($widget->fresh()->state)->toBeNull();
    });
});

describe('the dashboard page', function () {
    it('hands every widget its state, defaults included, with the widget', function () {
        $widget = rentWidget();
        app(WidgetDefinitionService::class)->setState($widget, ['skippedMonths' => ['2026-08']]);
        $dashboard = Dashboard::factory()->for($widget->user)->create();
        DashboardWidget::factory()->for($dashboard)->create(['system_widget' => null, 'widget_definition_id' => $widget->id, 'width' => '1/2', 'height' => 'm']);

        $this->actingAs($widget->user)
            ->get(route('dashboard', ['dashboard' => $dashboard->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('dashboard', fn (AssertableInertia $reload) => $reload
                ->where("userWidgets.{$widget->id}.state.skippedMonths", ['2026-08'])
                ->where("userWidgets.{$widget->id}.state.note", '')));
    });
});

describe('a new manifest', function () {
    it('keeps the values it still accepts and drops the rest', function () {
        $widget = rentWidget();
        $service = app(WidgetDefinitionService::class);
        $service->setState($widget, ['skippedMonths' => ['2026-08'], 'note' => 'hi', 'expectedRent' => ['2026-11' => 950]]);

        $manifest = [...$widget->manifest, 'state' => [
            'skippedMonths' => ['type' => 'array', 'of' => 'string'],
            // Retyped: the stored record is no longer a list of numbers.
            'expectedRent' => ['type' => 'array', 'of' => 'number'],
        ]];

        $updated = $service->update($widget, $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp);

        expect(array_keys($updated->state))->toBe(['skippedMonths'])
            ->and($updated->stateValues())->toEqual(['skippedMonths' => ['2026-08'], 'expectedRent' => []]);
    });

    it('drops the whole state of a manifest that declares none', function () {
        $widget = rentWidget();
        $service = app(WidgetDefinitionService::class);
        $service->setState($widget, ['note' => 'hi']);

        $manifest = $widget->manifest;
        unset($manifest['state']);

        expect($service->update($widget, $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp)->state)->toBeNull();
    });

    it('keeps on a revert only what the revision gone back to declares', function () {
        $widget = rentWidget();
        $service = app(WidgetDefinitionService::class);
        $source = 'export default function Widget() { return <div />; }';
        $manifest = $widget->manifest;
        $withoutPaid = $service->update($widget, $manifest, $source, WidgetOrigin::Mcp)->revision;
        $service->update($widget, [...$manifest, 'state' => [...$manifest['state'], 'paid' => ['type' => 'boolean']]], $source, WidgetOrigin::Mcp);
        $service->setState($widget, ['paid' => true, 'note' => 'kept']);

        $reverted = $service->revert($widget, $withoutPaid, WidgetOrigin::Web);

        expect(array_keys($reverted->state))->toBe(['note'])
            ->and($reverted->stateValues()['note'])->toBe('kept');
    });

    it('refuses state declarations the widget could not keep', function (array $state, string $path) {
        $manifest = [
            'name' => 'Rent',
            'size' => ['width' => '1/2', 'height' => 'm'],
            'data' => ['accounts' => ['endpoint' => 'GET /accounts']],
            'state' => $state,
        ];

        try {
            app(WidgetDefinitionService::class)->create(User::factory()->onboarded()->create(), $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp);
            $this->fail('The widget was saved.');
        } catch (InvalidWidget $exception) {
            expect(array_column($exception->errors, 'path'))->toContain($path);
        }
    })->with([
        'unknown type' => [['a' => ['type' => 'date']], 'manifest.state.a.type'],
        'array without of' => [['a' => ['type' => 'array']], 'manifest.state.a.of'],
        'of on a string' => [['a' => ['type' => 'string', 'of' => 'string']], 'manifest.state.a.of'],
        'nested of' => [['a' => ['type' => 'record', 'of' => 'array']], 'manifest.state.a.of'],
        'default of another type' => [['a' => ['type' => 'number', 'default' => '1']], 'manifest.state.a.default'],
        'not an identifier' => [['my-key' => ['type' => 'string']], 'manifest.state.my-key'],
        'a reserved name' => [['__proto__' => ['type' => 'string']], 'manifest.state.__proto__'],
        'a name longer than a write may name' => [[str_repeat('k', WidgetStateSchema::MaxKeyLength + 1) => ['type' => 'string']], 'manifest.state.'.str_repeat('k', WidgetStateSchema::MaxKeyLength + 1)],
        'unknown field' => [['a' => ['type' => 'string', 'min' => 1]], 'manifest.state.a'],
        'defaults too large' => [['a' => ['type' => 'string', 'default' => str_repeat('x', WidgetStateSchema::MaxBytes)]], 'manifest.state'],
        'more keys than a widget keeps' => [array_combine(
            array_map(fn (int $index): string => "key{$index}", range(1, WidgetStateSchema::MaxKeys + 1)),
            array_fill(0, WidgetStateSchema::MaxKeys + 1, ['type' => 'boolean']),
        ), 'manifest.state'],
    ]);

    it('takes a key name as long as a write may name, and the widget writes it', function () {
        $key = 'k'.str_repeat('e', WidgetStateSchema::MaxKeyLength - 1);
        $manifest = [
            'name' => 'Rent',
            'size' => ['width' => '1/2', 'height' => 'm'],
            'data' => ['accounts' => ['endpoint' => 'GET /accounts']],
            'state' => [$key => ['type' => 'string']],
        ];
        $owner = User::factory()->onboarded()->create();
        Feature::for($owner)->activate(CustomDashboards::class);

        $widget = app(WidgetDefinitionService::class)->create($owner, $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp);

        $this->actingAs($owner)
            ->patchJson(route('widgets.state.update', $widget), ['key' => $key, 'value' => 'x'])
            ->assertOk();
    });

    it('gives every type a default when the manifest declares none', function () {
        $manifest = [
            'name' => 'Rent',
            'size' => ['width' => '1/2', 'height' => 'm'],
            'data' => ['accounts' => ['endpoint' => 'GET /accounts']],
            'state' => [
                'note' => ['type' => 'string'],
                'rent' => ['type' => 'number'],
                'paid' => ['type' => 'boolean'],
                'months' => ['type' => 'array', 'of' => 'string'],
                'byMonth' => ['type' => 'record', 'of' => 'number'],
            ],
        ];

        $widget = app(WidgetDefinitionService::class)->create(User::factory()->onboarded()->create(), $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp);

        expect($widget->stateValues())->toEqual(['note' => '', 'rent' => 0, 'paid' => false, 'months' => [], 'byMonth' => (object) []])
            ->and(json_encode($widget->stateValues()))->toContain('"byMonth":{}');
    });

    it('saves a manifest with state, keeping its declarations', function () {
        $manifest = [
            'name' => 'Rent',
            'size' => ['width' => '1/2', 'height' => 'm'],
            'data' => ['accounts' => ['endpoint' => 'GET /accounts']],
            'state' => ['skippedMonths' => ['type' => 'array', 'of' => 'string', 'default' => ['2026-01']]],
        ];

        $widget = app(WidgetDefinitionService::class)->create(User::factory()->onboarded()->create(), $manifest, 'export default function Widget() { return <div />; }', WidgetOrigin::Mcp);

        expect($widget->manifest['state'])->toBe($manifest['state'])
            ->and($widget->stateValues())->toBe(['skippedMonths' => ['2026-01']]);
    });
});
