<?php

use App\Enums\WidgetHeight;
use App\Enums\WidgetOrigin;
use App\Enums\WidgetWidth;
use App\Features\CustomDashboards;
use App\Mcp\Resources\WidgetPreview;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\CreateDashboard;
use App\Mcp\Tools\CreateWidget;
use App\Mcp\Tools\GetWidget;
use App\Mcp\Tools\GetWidgetSdk;
use App\Mcp\Tools\ListDashboards;
use App\Mcp\Tools\PlaceWidget;
use App\Mcp\Tools\RemoveWidget;
use App\Mcp\Tools\SetWidgetState;
use App\Mcp\Tools\UpdateWidget;
use App\Models\Account;
use App\Models\Category;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Label;
use App\Models\User;
use App\Models\WidgetDefinition;
use App\Services\Widgets\Gateway\ManifestValidator;
use App\Services\Widgets\WidgetCompiler;
use App\Services\Widgets\WidgetDefinitionService;
use App\Services\Widgets\WidgetRules;
use App\Services\Widgets\WidgetStateSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Pennant\Feature;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withHeaders;

/**
 * Call a dashboard tool as $user with a read & write token, with the
 * CustomDashboards flag on unless $flag says otherwise.
 *
 * @param  class-string  $tool
 * @param  array<string, mixed>  $arguments
 */
function callDashboardTool(User $user, string $tool, array $arguments = [], bool $flag = true): TestResponse
{
    if ($flag) {
        Feature::for($user)->activate(CustomDashboards::class);
    }

    $user->withAccessToken($user->createToken('mcp', ['mcp:read', 'mcp:write'])->accessToken);

    return WhisperMoneyServer::actingAs($user)->tool($tool, $arguments);
}

/**
 * The JSON-RPC result of a tool call, `_meta` included.
 *
 * @return array<string, mixed>
 */
function dashboardToolResult(TestResponse $response): array
{
    return (fn (): array => $this->response->toArray()['result'])->call($response);
}

/**
 * The JSON the tool answered with.
 *
 * @return array<string, mixed>
 */
function dashboardToolJson(TestResponse $response): array
{
    return json_decode(dashboardToolResult($response)['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mcpWidgetManifest(array $overrides = []): array
{
    return [
        'name' => 'Supermercado por mes',
        'size' => ['width' => '1/2', 'height' => 'm', 'allowed_widths' => ['1/2', '1/1']],
        'data' => [
            'accounts' => ['endpoint' => 'GET /accounts'],
        ],
        ...$overrides,
    ];
}

function mcpWidgetSource(): string
{
    return <<<'TSX'
        import { useWidgetData, Amount } from '@whisper-money/widget-sdk';

        export default function Widget() {
            const { accounts } = useWidgetData();

            return (
                <div className="flex h-full flex-col gap-2 p-4">
                    <p className="text-sm text-muted-foreground">Cuentas: {accounts.data.length}</p>
                    <Amount amount={1234} currency="EUR" />
                </div>
            );
        }
        TSX;
}

function savedMcpWidget(User $user, array $manifest = []): WidgetDefinition
{
    return app(WidgetDefinitionService::class)->create($user, mcpWidgetManifest($manifest), mcpWidgetSource(), WidgetOrigin::Mcp);
}

describe('dashboards', function () {
    it('lists the user\'s dashboards, what is on them and every widget they have', function () {
        $user = User::factory()->create();
        $dashboard = Dashboard::factory()->for($user)->create(['name' => 'Gastos']);
        $user->forceFill(['default_dashboard_id' => $dashboard->id])->save();
        $widget = WidgetDefinition::factory()->for($user)->create(['name' => 'Supermercado']);
        $placement = DashboardWidget::factory()->create(['dashboard_id' => $dashboard->id, 'widget_definition_id' => $widget->id, 'width' => '1/2', 'height' => 'm']);
        Dashboard::factory()->create(['name' => 'Someone else\'s']);

        $json = dashboardToolJson(callDashboardTool($user, ListDashboards::class)->assertOk());

        expect($json['default_dashboard_id'])->toBe($dashboard->id)
            ->and($json['dashboards'])->toHaveCount(1)
            ->and($json['dashboards'][0])->toMatchArray(['id' => $dashboard->id, 'name' => 'Gastos', 'is_default' => true])
            ->and($json['dashboards'][0]['widgets'][0])->toMatchArray(['placement_id' => $placement->id, 'widget_id' => $widget->id, 'width' => '1/2', 'height' => 'm'])
            ->and($json['widgets'][0])->toMatchArray(['id' => $widget->id, 'name' => 'Supermercado', 'last_error' => null]);
    });

    it('creates a dashboard after the user\'s others', function () {
        $user = User::factory()->create();
        Dashboard::factory()->for($user)->create(['position' => 3]);

        $json = dashboardToolJson(callDashboardTool($user, CreateDashboard::class, ['name' => 'Supermercado'])->assertOk());

        expect($user->dashboards()->whereKey($json['id'])->sole())
            ->name->toBe('Supermercado')
            ->position->toBe(4)
            ->and($json['url'])->toContain($json['id']);
    });

    it('refuses a dashboard past the cap or without a name', function () {
        $user = User::factory()->create();

        callDashboardTool($user, CreateDashboard::class, ['name' => ''])->assertHasErrors();

        Dashboard::factory()->for($user)->count(Dashboard::MAX_PER_USER)->create();

        callDashboardTool($user, CreateDashboard::class, ['name' => 'One more'])
            ->assertHasErrors(['You can have up to '.Dashboard::MAX_PER_USER.' dashboards.']);
    });
});

describe('widget reference', function () {
    it('documents the SDK, the closed lists, the classes, the endpoints and the rules', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());

        expect($json['rules'])->not->toBeEmpty()
            ->and(implode("\n", $json['rules']))->toContain('<Amount', 'privacyMode', 'dark:', 'container', 'language', "get(obj, 'target')", 'network', 'new RegExp(pattern, flags)')
            ->and($json['modules']['@whisper-money/widget-sdk']['values'])->toContain('useWidgetData', 'useWidgetEnv', 'get', 'wm')
            ->and($json['modules']['@whisper-money/widget-sdk']['components'])->toHaveKey('Amount')
            ->and($json['modules']['recharts']['components']['Bar'])->toHaveKey('dataKey')
            ->and($json['modules']['react']['exports'])->toContain('useState')->not->toContain('useRef')
            ->and($json['globals'])->toContain('Math')->not->toContain('fetch', 'RegExp')
            ->and($json['constructor_only'])->toBe(['RegExp'])
            ->and($json['tags']['html'])->toContain('div')->not->toContain('img')
            ->and($json['forbidden_property_names'])->toContain('constructor', 'target')
            ->and($json['classes']['base'])->toContain('flex')
            ->and($json['classes']['container_variants']['variants'])->toContain('@sm:', '@3xl:')
            ->and($json['manifest']['widths'])->toBe(['1/3', '1/2', '1/1'])
            ->and($json['manifest']['heights'])->toBe(['m', 'l', 'a'])
            ->and($json['manifest']['variables'])->toBe(['{{range.from}}', '{{range.to}}'])
            ->and($json['manifest']['frames'])->toBe(['card', 'none'])
            ->and($json['manifest']['shape'])->toContain('frame?')
            ->and($json['manifest']['example_frameless']['frame'])->toBe('none')
            ->and($json['manifest']['example_frameless']['size']['height'])->toBe('a')
            ->and(implode("\n", $json['rules']))->toContain('frame: "none"', 'never nest cards', 'on a phone it grows with the widget', 'a (auto) is for content with a height of its own', 'never a')
            ->and(collect($json['endpoints'])->firstWhere('endpoint', 'GET /analytics/aggregate')['params'])->toHaveKeys(['group_by', 'from', 'to', 'category_ids'])
            ->and(collect($json['endpoints'])->firstWhere('endpoint', 'GET /transactions')['listable'])->toBeTrue();
    });

    it('documents widget state as the save and the SDK take it', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $example = $json['manifest']['example_with_state'];

        expect($json['modules']['@whisper-money/widget-sdk']['values'])->toContain('useWidgetState')
            ->and($json['manifest']['shape'])->toContain('state?')
            ->and($json['manifest']['state_types'])->toBe(['string', 'number', 'boolean', 'array', 'record'])
            ->and($json['limits']['state_bytes_per_widget'])->toBe(16_384)
            ->and($json['limits']['state_keys_per_widget'])->toBe(20)
            ->and($json['limits']['state_key_length'])->toBe(64)
            ->and(implode("\n", $json['rules']))->toContain('useWidgetState', 'only from a user action on the widget', 'never writes', 'on the demo account')
            ->and(app(ManifestValidator::class)->validate($example)['state'])->toBe($example['state']);

        $source = <<<'TSX'
            import { Button, useWidgetState } from '@whisper-money/widget-sdk';

            export default function Rent() {
                const [skipped, setSkipped] = useWidgetState('skippedMonths');
                const month = '2026-08';

                return (
                    <Button variant="ghost" size="sm" onClick={() => setSkipped((months) => (months.includes(month) ? months.filter((m) => m !== month) : [...months, month]))}>
                        {skipped.includes(month) ? 'Esperado' : 'No esperado'}
                    </Button>
                );
            }
            TSX;

        expect(app(WidgetCompiler::class)->compile($source)->errors)->toBe([]);
    });

    it('documents wm.open: its destinations, and that it only works from a user action', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $rules = implode("\n", $json['rules']);

        expect($rules)->toContain(
            'wm.download(filename, content)',
            'wm.open(destination)',
            'only work from a user action on the widget',
            '{ account: accountId }',
            '{ budget: budgetId }',
            '{ transactions: { categoryIds, categoryTypes, accountIds, labelIds, dateFrom, dateTo, cashflowBlock, amountMin, amountMax, creditorName, debtorName, categorySource, search } }',
            'YYYY-MM-DD',
            'needs both dateFrom and dateTo',
            'minor units',
            'Never a URL',
        )->not->toContain(
            'need currency',
        );
    });

    it('documents the dialogs wm.open opens: new transaction and import, on an optional account, saving nothing unconfirmed', function () {
        $rules = implode("\n", dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk())['rules']);

        expect($rules)->toContain(
            '{ newTransaction: { accountId? } }',
            '{ import: { accountId? } }',
            'nothing is saved or imported until the user confirms',
            'the dashboard reloads',
            'opens on its usual default',
        );
    });

    it('puts the phone first: every widget is drawn on the desktop grid and on a phone', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $instructions = (new ReflectionClass(WhisperMoneyServer::class))->getAttributes(Instructions::class)[0]->getArguments()[0];

        expect($json['rules'][0])->toContain('drawn twice', '1/3, 1/2 or 1/1', 'on a phone', '342px', 'isCompact is true', 'container variants', 'never viewport ones', 'responsive_example')
            // Said once, up front: no other rule repeats it.
            ->and(collect($json['rules'])->slice(1)->filter(fn (string $rule): bool => str_contains($rule, 'viewport')))->toBeEmpty()
            ->and($instructions)->toContain('Every widget is', 'on a phone (one', '342px wide')
            // Nothing here draws a widget on the server.
            ->and(implode("\n", $json['rules']).$instructions)->not->toContain('render_widget');
    });

    it('shows a responsive widget that compiles: stacked on a phone, side by side from @xl', function () {
        $example = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk())['responsive_example'];

        expect($example['source'])->toContain('@xl:flex-row', 'flex-col', 'isCompact')
            ->and($example['manifest']['data']['spending']['endpoint'])->toBe('GET /analytics/spending-by-category');

        $compilation = app(WidgetCompiler::class)->compile($example['source']);

        expect($compilation->ok)->toBeTrue(json_encode($compilation->errors) ?: '');
    });

    it('documents <TransactionList>: every prop it takes, and an example that compiles', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $docs = $json['component_docs']['TransactionList'];
        $props = array_values(array_diff(array_keys($json['modules']['@whisper-money/widget-sdk']['components']['TransactionList']), ['key']));

        expect(implode("\n", $json['rules']))->toContain('<TransactionList', 'not a hand-made Table')
            ->and(array_keys($docs['props']))->toEqualCanonicalizing($props)
            ->and($docs['example']['manifest']['data']['tx']['endpoint'])->toBe('GET /transactions');

        $compilation = app(WidgetCompiler::class)->compile($docs['example']['source']);

        expect($compilation->ok)->toBeTrue(json_encode($compilation->errors) ?: '');
    });

    it('documents <Tabs> and the inline controls: every Tabs prop, and an example that compiles', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $docs = $json['component_docs']['Tabs'];
        $components = $json['modules']['@whisper-money/widget-sdk']['components'];
        $props = array_values(array_diff(array_keys($components['Tabs']), ['key']));
        $rules = implode("\n", $json['rules']);

        expect($rules)->toContain('<Tabs>', 'never an event', 'component_docs.Tabs', 'never autofilled', 'no dialog, popover or menu for a widget', 'a section the user expands')
            ->and(array_keys($docs['props']))->toEqualCanonicalizing($props)
            ->and($components['Input']['onCommit'])->toBe('callback')
            ->and($components['Input']['type'])->toBe('inputType')
            ->and($docs['example']['source'])->toContain('<Tabs', '<TabsContent', 'BarChart', '<Input', '<Select', '<Switch', '<Label');

        foreach (['Tabs', 'TabsContent', 'Input', 'Switch', 'Select', 'SelectItem', 'Label'] as $component) {
            expect($docs['summary'])->toContain("<{$component}");
        }

        // The docs offer only what the SDK takes.
        expect($rules.$docs['summary'])->toContain('type "text" or "number"', 'type="text|number"')
            ->not->toContain('password"', 'render_widget', 'open_dialogs');

        $compilation = app(WidgetCompiler::class)->compile($docs['example']['source']);

        expect($compilation->ok)->toBeTrue(json_encode($compilation->errors) ?: '');
    });

    it('never offers the overlays withheld from widgets, in get_widget_sdk nor in the server instructions', function () {
        $answer = (string) json_encode(dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk()));
        $instructions = (new ReflectionClass(WhisperMoneyServer::class))->getAttributes(Instructions::class)[0]->getArguments()[0];

        expect($answer)->not->toContain('Dialog', 'DropdownMenu', 'Popover')
            ->and($instructions)->not->toContain('Dialog', 'DropdownMenu', 'Popover')
            ->and($instructions)->toContain('no dialog, popover or menu of its own');

        $refused = app(WidgetCompiler::class)->compile(<<<'TSX'
            import { Dialog } from '@whisper-money/widget-sdk';

            export default function Detail() {
                return <Dialog open title="Detalle" />;
            }
            TSX);

        expect($refused->ok)->toBeFalse()
            ->and($refused->errors[0]['code'])->toBe('import')
            ->and($refused->errors[0]['message'])->toContain('"Dialog" is not exported by @whisper-money/widget-sdk');
    });
});

describe('widgets', function () {
    it('creates a widget from a manifest and TSX and hands its preview to the MCP App', function () {
        $user = User::factory()->create(['currency_code' => 'EUR']);
        Account::factory()->create(['user_id' => $user->id]);
        $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Moto', 'icon' => 'Car', 'color' => 'red']);
        $label = Label::factory()->create(['user_id' => $user->id, 'name' => 'Panigale', 'color' => 'blue']);

        $response = callDashboardTool($user, CreateWidget::class, ['manifest' => mcpWidgetManifest(), 'source' => mcpWidgetSource()])->assertOk();
        $json = dashboardToolJson($response);
        $preview = dashboardToolResult($response)['_meta']['whisper-money/widget-preview'];
        $widget = $user->widgetDefinitions()->sole();

        expect($json['saved'])->toBeTrue()
            ->and($json['widget'])->toMatchArray(['id' => $widget->id, 'name' => 'Supermercado por mes', 'revision' => 1, 'created_via' => 'mcp', 'source' => mcpWidgetSource()])
            ->and($json['widget'])->not->toHaveKey('compiled_js')
            ->and($json['data_failures'])->toBe([])
            ->and($preview)->toMatchArray(['widget_id' => $widget->id, 'revision' => 1, 'js' => $widget->compiled_js, 'size' => ['width' => '1/2', 'height' => 'm'], 'frame' => 'card', 'failures' => [], 'data_too_large' => false, 'currency' => 'EUR', 'chart_color_scheme' => 'colorful'])
            ->and($preview['data']['accounts']['data'])->toHaveCount(1)
            ->and($preview['categories'])->toContain(['id' => $category->id, 'name' => 'Moto', 'icon' => 'Car', 'color' => 'red', 'type' => $category->type->value, 'cashflow_direction' => $category->cashflow_direction->value, 'parent_id' => null])
            ->and($preview['labels'])->toBe([['id' => $label->id, 'name' => 'Panigale', 'color' => 'blue']]);
    });

    it('hands the frame the manifest asks for to the preview', function () {
        $user = User::factory()->create();

        $response = callDashboardTool($user, CreateWidget::class, ['manifest' => mcpWidgetManifest(['frame' => 'none']), 'source' => mcpWidgetSource()])->assertOk();

        expect(dashboardToolResult($response)['_meta']['whisper-money/widget-preview']['frame'])->toBe('none')
            ->and($user->widgetDefinitions()->sole()->manifest['frame'])->toBe('none');
    });

    it('hands back every reason a widget was not saved, where and why', function () {
        $user = User::factory()->create();

        $response = callDashboardTool($user, CreateWidget::class, [
            'manifest' => mcpWidgetManifest(['data' => ['accounts' => ['endpoint' => 'DELETE /accounts']]]),
            'source' => "export default function W() { return <div>{fetch('https://evil.test')}</div>; }",
        ])->assertHasErrors();
        $errors = json_decode(dashboardToolResult($response)['content'][0]['text'], true)['errors'];

        expect(collect($errors)->pluck('path'))->toContain('manifest.data.accounts.endpoint')
            ->and(collect($errors)->firstWhere('path', 'manifest.data.accounts.endpoint')['message'])->toContain('only GET endpoints')
            ->and(collect($errors)->first(fn (array $error): bool => str_starts_with($error['path'], 'source:'))['message'])->toContain('fetch')
            ->and($user->widgetDefinitions()->exists())->toBeFalse();
    });

    it('tells the agent which data calls the API refuses, which the dashboard would show instead of the widget', function () {
        $user = User::factory()->create();
        $manifest = mcpWidgetManifest(['data' => ['accounts' => ['endpoint' => 'GET /analytics/aggregate', 'params' => ['group_by' => ['nonsense']]]]]);

        $response = callDashboardTool($user, CreateWidget::class, ['manifest' => $manifest, 'source' => mcpWidgetSource()])->assertOk();
        $failures = dashboardToolJson($response)['data_failures'];

        expect($failures)->toHaveCount(1)
            ->and($failures[0])->toMatchArray(['key' => 'accounts', 'status' => 422])
            ->and($failures[0]['message'])->not->toBeEmpty()
            ->and(dashboardToolResult($response)['_meta']['whisper-money/widget-preview']['failures'])->toBe($failures);
    });

    it('lists a lazy call the API refuses with the manifest\'s own params among the data failures', function () {
        $user = User::factory()->create();
        $manifest = mcpWidgetManifest(['data' => [
            'accounts' => ['endpoint' => 'GET /accounts'],
            'year' => ['endpoint' => 'GET /analytics/aggregate', 'params' => ['group_by' => ['nonsense']], 'lazy' => true],
        ]]);

        $response = callDashboardTool($user, CreateWidget::class, ['manifest' => $manifest, 'source' => mcpWidgetSource()])->assertOk();
        $failures = dashboardToolJson($response)['data_failures'];

        expect($failures)->toHaveCount(1)
            ->and($failures[0])->toMatchArray(['key' => 'year', 'status' => 422, 'lazy' => true])
            ->and(dashboardToolResult($response)['_meta']['whisper-money/widget-preview']['data'])->toHaveKey('accounts')->not->toHaveKey('year');
    });

    it('documents lazy data as the gateway and the SDK take it', function () {
        $json = dashboardToolJson(callDashboardTool(User::factory()->create(), GetWidgetSdk::class)->assertOk());
        $example = $json['manifest']['example_with_lazy_data'];

        expect($json['modules']['@whisper-money/widget-sdk']['values'])->toContain('useLazyWidgetData')
            ->and($json['manifest']['shape'])->toContain('lazy?')
            ->and($json['limits']['lazy_loads_per_minute'])->toBe(30)
            ->and(implode("\n", $json['rules']))->toContain('useLazyWidgetData', 'lazy: true', 'never another endpoint')->not->toContain('render_widget')
            ->and(app(ManifestValidator::class)->validate($example)['data'])->toBe($example['data']);
    });

    it('saves a fix as a new revision, keeping what was not passed, and clears the old error', function () {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user);
        app(WidgetDefinitionService::class)->recordError($widget, 1, ['phase' => 'render', 'message' => 'accounts is undefined', 'stack' => null, 'component_stack' => null]);
        $fixed = str_replace('Cuentas', 'Mis cuentas', mcpWidgetSource());

        $json = dashboardToolJson(callDashboardTool($user, UpdateWidget::class, ['widget_id' => $widget->id, 'source' => $fixed])->assertOk());

        expect($json['widget'])->toMatchArray(['revision' => 2, 'source' => $fixed, 'last_error' => null])
            ->and($json['widget']['manifest'])->toEqual($widget->manifest)
            ->and(collect($json['widget']['revisions'])->pluck('number')->all())->toBe([2, 1]);
    });

    it('needs something to change', function () {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user);

        callDashboardTool($user, UpdateWidget::class, ['widget_id' => $widget->id])
            ->assertHasErrors(['Pass the new manifest, the new source or both.']);
    });

    it('returns the last runtime error the dashboard caught, with its revision', function () {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user);
        app(WidgetDefinitionService::class)->recordError($widget, 1, [
            'phase' => 'render',
            'message' => "Cannot read properties of undefined (reading 'length')",
            'stack' => "TypeError: Cannot read properties of undefined (reading 'length')\n    at k (data:text/javascript;charset=utf-8,import%7BuseMemo%20as%20g%7Dfrom%22data%3Atext%22;function%20k()%7B%7Dexport%7Bk%20as%20default%7D%3B:1:1816)",
            'component_stack' => null,
        ]);

        $json = dashboardToolJson(callDashboardTool($user, GetWidget::class, ['widget_id' => $widget->id])->assertOk());

        expect($json['widget']['last_error'])->toMatchArray([
            'revision' => 1,
            'phase' => 'render',
            'message' => "Cannot read properties of undefined (reading 'length')",
            'stack' => "TypeError: Cannot read properties of undefined (reading 'length')\n    at k (widget.js:1:1816)",
        ])->and($json['widget']['last_error']['at'])->not->toBeNull();
    });

    it('places a widget at its default size or one its manifest allows, never another', function () {
        $user = User::factory()->create();
        $dashboard = Dashboard::factory()->for($user)->create();
        $widget = savedMcpWidget($user);

        $default = dashboardToolJson(callDashboardTool($user, PlaceWidget::class, ['dashboard_id' => $dashboard->id, 'widget_id' => $widget->id])->assertOk());
        $wide = dashboardToolJson(callDashboardTool($user, PlaceWidget::class, ['dashboard_id' => $dashboard->id, 'widget_id' => $widget->id, 'width' => '1/1', 'height' => 'm'])->assertOk());

        callDashboardTool($user, PlaceWidget::class, ['dashboard_id' => $dashboard->id, 'widget_id' => $widget->id, 'width' => '1/3', 'height' => 'm'])
            ->assertHasErrors()
            ->assertSee('does not admit the size 1/3');

        expect($default)->toMatchArray(['placed' => true, 'width' => '1/2', 'height' => 'm'])
            ->and($wide)->toMatchArray(['width' => '1/1', 'height' => 'm'])
            ->and($dashboard->widgets()->get())
            ->toHaveCount(2)
            ->each(fn ($placement) => $placement->height->toBe(WidgetHeight::Medium))
            ->and($dashboard->widgets()->pluck('width')->map->value->all())->toBe([WidgetWidth::Half->value, WidgetWidth::Full->value]);
    });

    it('places a widget at the auto height only when its manifest allows it', function () {
        $user = User::factory()->create();
        $dashboard = Dashboard::factory()->for($user)->create();
        $fixed = savedMcpWidget($user);
        $auto = savedMcpWidget($user, ['name' => 'KPIs', 'size' => ['width' => '1/1', 'height' => 'm', 'allowed_heights' => ['m', 'a']]]);

        callDashboardTool($user, PlaceWidget::class, ['dashboard_id' => $dashboard->id, 'widget_id' => $fixed->id, 'width' => '1/2', 'height' => 'a'])
            ->assertHasErrors()
            ->assertSee('does not admit the size 1/2 × a');

        $placed = dashboardToolJson(callDashboardTool($user, PlaceWidget::class, ['dashboard_id' => $dashboard->id, 'widget_id' => $auto->id, 'width' => '1/1', 'height' => 'a'])->assertOk());

        expect($placed)->toMatchArray(['placed' => true, 'width' => '1/1', 'height' => 'a'])
            ->and($dashboard->widgets()->sole()->height)->toBe(WidgetHeight::Auto);
    });

    it('takes a widget off a dashboard and keeps the widget', function () {
        $user = User::factory()->create();
        $dashboard = Dashboard::factory()->for($user)->create();
        $widget = savedMcpWidget($user);
        $placement = app(WidgetDefinitionService::class)->place($dashboard, $widget);

        callDashboardTool($user, RemoveWidget::class, ['dashboard_id' => $dashboard->id, 'placement_id' => $placement->id])
            ->assertOk()
            ->assertSee('"removed":true');

        expect($dashboard->widgets()->exists())->toBeFalse()
            ->and($widget->fresh())->not->toBeNull();
    });
});

describe('permissions', function () {
    it('treats another user\'s dashboards and widgets as ones that do not exist', function (string $tool, Closure $arguments, string $message) {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $theirDashboard = Dashboard::factory()->for($other)->create();
        $theirWidget = savedMcpWidget($other);
        $ownDashboard = Dashboard::factory()->for($user)->create();
        $ownWidget = savedMcpWidget($user);
        $theirPlacement = app(WidgetDefinitionService::class)->place($theirDashboard, $theirWidget);

        callDashboardTool($user, $tool, $arguments($theirDashboard, $theirWidget, $ownDashboard, $ownWidget, $theirPlacement))
            ->assertHasErrors()
            ->assertSee($message);

        expect($theirWidget->fresh()->revision)->toBe(1)
            ->and($theirDashboard->widgets()->count())->toBe(1);
    })->with([
        'get_widget' => [GetWidget::class, fn ($dashboard, $widget) => ['widget_id' => $widget->id], 'No widget with id'],
        'update_widget' => [UpdateWidget::class, fn ($dashboard, $widget) => ['widget_id' => $widget->id, 'source' => mcpWidgetSource()], 'No widget with id'],
        'set_widget_state' => [SetWidgetState::class, fn ($dashboard, $widget) => ['widget_id' => $widget->id, 'values' => ['note' => 'x']], 'No widget with id'],
        'place their widget' => [PlaceWidget::class, fn ($dashboard, $widget, $ownDashboard) => ['dashboard_id' => $ownDashboard->id, 'widget_id' => $widget->id], 'No widget with id'],
        'place on their dashboard' => [PlaceWidget::class, fn ($dashboard, $widget, $ownDashboard, $ownWidget) => ['dashboard_id' => $dashboard->id, 'widget_id' => $ownWidget->id], 'No dashboard with id'],
        'remove from their dashboard' => [RemoveWidget::class, fn ($dashboard, $widget, $ownDashboard, $ownWidget, $placement) => ['dashboard_id' => $dashboard->id, 'placement_id' => $placement->id], 'No dashboard with id'],
        'remove their placement through own dashboard' => [RemoveWidget::class, fn ($dashboard, $widget, $ownDashboard, $ownWidget, $placement) => ['dashboard_id' => $ownDashboard->id, 'placement_id' => $placement->id], 'No widget placed with id'],
    ]);

    it('refuses a read-only token on the write tools', function () {
        $user = User::factory()->create();
        Feature::for($user)->activate(CustomDashboards::class);
        $user->withAccessToken($user->createToken('mcp', ['mcp:read'])->accessToken);

        WhisperMoneyServer::actingAs($user)->tool(CreateDashboard::class, ['name' => 'Nope'])
            ->assertHasErrors(['This token is read-only. Create a read & write token to make changes.']);
    });
});

describe('gate', function () {
    $tools = [
        'list_dashboards' => [ListDashboards::class],
        'create_dashboard' => [CreateDashboard::class],
        'get_widget_sdk' => [GetWidgetSdk::class],
        'create_widget' => [CreateWidget::class],
        'update_widget' => [UpdateWidget::class],
        'get_widget' => [GetWidget::class],
        'place_widget' => [PlaceWidget::class],
        'remove_widget' => [RemoveWidget::class],
        'set_widget_state' => [SetWidgetState::class],
    ];

    it('neither lists nor runs them without the flag', function (string $tool) {
        $name = app($tool)->name();

        callDashboardTool(User::factory()->create(), $tool, flag: false)
            ->assertHasErrors(["Tool [{$name}] not found."]);
    })->with($tools);

    it('refuses them without the flag even when one is reached', function (string $tool) {
        actingAs(User::factory()->create());

        $response = app($tool)->handle(new Request);

        expect($response->isError())->toBeTrue()
            ->and((string) $response->content())->toBe('Custom dashboards and widgets are not enabled for this account.');
    })->with($tools);

    it('lists the tools and the preview only to a user with the flag', function () {
        $tools = ['list_dashboards', 'create_dashboard', 'get_widget_sdk', 'create_widget', 'update_widget', 'get_widget', 'place_widget', 'remove_widget', 'set_widget_state'];
        $listed = function (User $user, string $method, string $key): array {
            $token = $user->createToken('mcp', ['mcp:read', 'mcp:write'])->plainTextToken;
            app('auth')->forgetGuards();

            return withHeaders(['Authorization' => "Bearer {$token}"])
                ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method])
                ->assertOk()
                ->json("result.{$key}");
        };

        $without = User::factory()->create();
        $with = User::factory()->create();
        Feature::for($with)->activate(CustomDashboards::class);

        expect(collect($listed($without, 'tools/list', 'tools'))->pluck('name'))->not->toContain(...$tools)->toContain('list_accounts')
            ->and(collect($listed($without, 'resources/list', 'resources'))->pluck('uri'))->not->toContain('ui://whisper-money/widget-preview')
            ->and(collect($listed($with, 'tools/list', 'tools'))->pluck('name'))->toContain(...$tools)
            ->and(collect($listed($with, 'resources/list', 'resources'))->pluck('uri'))->toContain('ui://whisper-money/widget-preview');
    });

    it('is closed to the shared demo account', function (string $tool) {
        config(['app.demo.email' => 'demo@example.test']);

        callDashboardTool(User::factory()->create(['email' => 'demo@example.test']), $tool)
            ->assertHasErrors(['The demo account cannot be connected to an AI assistant.']);
    })->with($tools);
});

describe('widget state', function () {
    $stateManifest = fn (array $state = ['skippedMonths' => ['type' => 'array', 'of' => 'string'], 'expectedRent' => ['type' => 'number', 'default' => 900]]): array => ['state' => $state];

    it('returns every declared key with its value and when it was written', function () use ($stateManifest) {
        $this->freezeTime();
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());
        app(WidgetDefinitionService::class)->setState($widget, ['skippedMonths' => ['2026-08']]);

        $response = callDashboardTool($user, GetWidget::class, ['widget_id' => $widget->id])->assertOk();

        // MySQL keeps JSON keys in an order of its own.
        expect(dashboardToolJson($response)['widget']['state'])->toEqual([
            'skippedMonths' => ['value' => ['2026-08'], 'updated_at' => now()->toIso8601String()],
            'expectedRent' => ['value' => 900, 'updated_at' => null],
        ])->and(dashboardToolResult($response)['_meta']['whisper-money/widget-preview']['state'])
            ->toEqual((object) ['skippedMonths' => ['2026-08'], 'expectedRent' => 900]);
    });

    it('writes the keys it is given, leaves the rest and saves no revision', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());
        app(WidgetDefinitionService::class)->setState($widget, ['skippedMonths' => ['2026-08']]);

        $json = dashboardToolJson(callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id, 'values' => ['expectedRent' => 950.5]])->assertOk());

        expect($json['saved'])->toBeTrue()
            ->and($json['state']['expectedRent']['value'])->toBe(950.5)
            ->and($json['state']['skippedMonths']['value'])->toBe(['2026-08'])
            ->and($widget->fresh()->revision)->toBe(1);
    });

    it('answers the state only: never the widget\'s code, not even of a neutralised widget', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());
        $module = $widget->compiled_js;
        $widget->forceFill(['rules_version' => WidgetRules::VERSION - 1])->save();

        $response = callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id, 'values' => ['expectedRent' => 1]])->assertOk();

        expect(array_keys(dashboardToolJson($response)))->toBe(['saved', 'widget_id', 'state', 'next'])
            ->and(dashboardToolResult($response))->not->toHaveKey('_meta')
            ->and(dashboardToolResult($response)['content'][0]['text'])->not->toContain($module)
            ->and($widget->fresh())->compiled_js->toBe($module)->rules_version->toBe(WidgetRules::VERSION - 1);

        $widget->forceFill(['compiled_js' => WidgetRules::InertModule, 'rules_version' => WidgetRules::VERSION, 'last_error' => ['revision' => 1, 'phase' => WidgetRules::ErrorPhase, 'message' => 'blocked', 'stack' => null, 'component_stack' => null, 'errors' => []]])->save();

        callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id, 'values' => ['expectedRent' => 2]])->assertOk();

        expect($widget->fresh())->compiled_js->toBe(WidgetRules::InertModule)
            ->and($widget->fresh()->stateValues()['expectedRent'])->toBe(2);
    });

    it('refuses keys the manifest does not declare and values of another type, writing none', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());

        callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id, 'values' => ['expectedRent' => 1000, 'skippedMonths' => 'august', 'rent' => 1]])
            ->assertHasErrors()
            ->assertSee(['state.skippedMonths', 'It must be a list of strings.', 'state.rent', 'It declares: ']);

        expect($widget->fresh()->state)->toBeNull();
    });

    it('refuses what the declaration cannot keep: nested, non-finite, too long a record key, too large', function (array $values) use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest([
            'skippedMonths' => ['type' => 'array', 'of' => 'string'],
            'byMonth' => ['type' => 'record', 'of' => 'number'],
            'note' => ['type' => 'string'],
        ]));

        callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id, 'values' => $values])->assertHasErrors();

        expect($widget->fresh()->state)->toBeNull();
    })->with([
        'nested list' => [['skippedMonths' => [['2026-08']]]],
        'nested record' => [['byMonth' => ['2026-08' => ['rent' => 1]]]],
        'infinite number' => [['byMonth' => ['2026-08' => INF]]],
        'record key too long' => [['byMonth' => [str_repeat('k', WidgetStateSchema::MaxRecordKeyLength + 1) => 1]]],
        'past the size' => [['note' => str_repeat('x', WidgetStateSchema::MaxBytes)]],
        'more keys than a widget declares' => [array_combine(
            array_map(fn (int $index): string => "key{$index}", range(1, WidgetStateSchema::MaxKeys + 1)),
            array_fill(0, WidgetStateSchema::MaxKeys + 1, 'x'),
        )],
    ]);

    it('needs values to write', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());

        callDashboardTool($user, SetWidgetState::class, ['widget_id' => $widget->id])
            ->assertHasErrors(['Pass values: the state keys to write, each with its new value.']);
    });

    it('tells the agent which stored keys a new manifest dropped', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());
        app(WidgetDefinitionService::class)->setState($widget, ['skippedMonths' => ['2026-08'], 'expectedRent' => 950]);

        $json = dashboardToolJson(callDashboardTool($user, UpdateWidget::class, [
            'widget_id' => $widget->id,
            'manifest' => mcpWidgetManifest($stateManifest(['skippedMonths' => ['type' => 'array', 'of' => 'string']])),
        ])->assertOk());

        expect($json['state_dropped_keys'])->toBe(['expectedRent'])
            ->and($json['widget']['state'])->toHaveKeys(['skippedMonths'])
            ->and($json['widget']['state']['skippedMonths']['value'])->toBe(['2026-08']);
    });

    it('says nothing about state when the update drops none', function () use ($stateManifest) {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user, $stateManifest());
        app(WidgetDefinitionService::class)->setState($widget, ['skippedMonths' => ['2026-08']]);

        $json = dashboardToolJson(callDashboardTool($user, UpdateWidget::class, ['widget_id' => $widget->id, 'source' => mcpWidgetSource()])->assertOk());

        expect($json)->not->toHaveKey('state_dropped_keys')
            ->and($json['widget']['state']['skippedMonths']['value'])->toBe(['2026-08']);
    });

    it('answers an empty state as an object', function () {
        $user = User::factory()->create();
        $widget = savedMcpWidget($user);

        $text = dashboardToolResult(callDashboardTool($user, GetWidget::class, ['widget_id' => $widget->id])->assertOk())['content'][0]['text'];

        expect($text)->toContain('"state":{}');
    });
});

describe('preview app', function () {
    it('is linked from the widget tools', function () {
        foreach ([CreateWidget::class, UpdateWidget::class, GetWidget::class] as $tool) {
            expect((new $tool)->toArray()['_meta']['ui']['resourceUri'])->toBe('ui://whisper-money/widget-preview');
        }
    });

    it('is not served without the flag', function () {
        WhisperMoneyServer::actingAs(User::factory()->create())->resource(WidgetPreview::class)
            ->assertHasErrors(['Resource [ui://whisper-money/widget-preview] not found.']);
    });

    it('serves the whole preview inline, as an MCP App', function () {
        $directory = public_path('build/widget-preview');
        $built = is_dir($directory);
        $files = ['widget-preview.js' => 'const end = "</script>"; document.title = "preview";', 'widget-preview.css' => '.wm-widget{container-type:inline-size}'];

        if (! $built) {
            mkdir($directory, recursive: true);

            foreach ($files as $file => $contents) {
                file_put_contents("{$directory}/{$file}", $contents);
            }
        }

        try {
            $user = User::factory()->create();
            Feature::for($user)->activate(CustomDashboards::class);
            $response = WhisperMoneyServer::actingAs($user)->resource(WidgetPreview::class);
            $result = (fn (): array => $this->response->toArray()['result'])->call($response);
            $content = $result['contents'][0];

            expect($content['uri'])->toBe('ui://whisper-money/widget-preview')
                ->and($content['mimeType'])->toBe('text/html;profile=mcp-app')
                ->and($content['_meta']['ui']['prefersBorder'])->toBeTrue()
                ->and($content['text'])->toStartWith('<!DOCTYPE html>')
                ->toContain('<div id="widget-preview"></div>', '<script type="module">', 'createMcpApp', '.wm-widget')
                // The MCP SDK's and the preview's own: none inside the inlined code.
                ->and(substr_count(strtolower($content['text']), '</script>'))->toBe(2);
        } finally {
            if (! $built) {
                foreach (array_keys($files) as $file) {
                    unlink("{$directory}/{$file}");
                }

                rmdir($directory);
            }
        }
    });
});
