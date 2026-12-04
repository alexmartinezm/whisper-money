<?php

use App\Features\CustomDashboards;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\WidgetDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/*
 * The fork's net worth projection card is retired and `SystemWidget` lost its
 * `net-worth-projection` case. Its saved placements are written here with
 * DB::table(), as the model can no longer write them.
 */

/**
 * Places a widget on a dashboard as a raw row, the way it sits in the table.
 *
 * @param  array<string, mixed>  $attributes
 */
function rawDashboardWidget(Dashboard $dashboard, array $attributes): string
{
    $id = (string) Str::uuid();

    DB::table('dashboard_widgets')->insert([
        'id' => $id,
        'dashboard_id' => $dashboard->id,
        'system_widget' => null,
        'widget_definition_id' => null,
        'width' => '1/1',
        'height' => 'l',
        'config' => null,
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);

    return $id;
}

function runNetWorthProjectionWidgetCleanup(): void
{
    $migration = require database_path('migrations/2026_12_04_114917_delete_net_worth_projection_dashboard_widgets.php');
    $migration->up();
}

it('deletes the placements of the projection card and nothing else', function () {
    $owner = User::factory()->onboarded()->create();
    $dashboard = Dashboard::factory()->for($owner)->create(['name' => 'Wealth']);
    $definition = WidgetDefinition::factory()->for($owner)->create();
    $netWorth = rawDashboardWidget($dashboard, ['system_widget' => 'net-worth', 'position' => 0]);
    rawDashboardWidget($dashboard, ['system_widget' => 'net-worth-projection', 'position' => 1]);
    $cashflow = rawDashboardWidget($dashboard, ['system_widget' => 'cashflow', 'position' => 2, 'width' => '1/2', 'height' => 'm']);
    $userWidget = rawDashboardWidget($dashboard, ['widget_definition_id' => $definition->id, 'position' => 3, 'width' => '1/2', 'height' => 'm']);

    $someoneElse = Dashboard::factory()->for(User::factory()->onboarded())->create();
    $topLabels = rawDashboardWidget($someoneElse, ['system_widget' => 'top-labels', 'position' => 0, 'height' => 'm']);
    rawDashboardWidget($someoneElse, ['system_widget' => 'net-worth-projection', 'position' => 1]);

    $before = DB::table('dashboard_widgets')->where('system_widget', '!=', 'net-worth-projection')
        ->orWhereNull('system_widget')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();

    runNetWorthProjectionWidgetCleanup();

    expect(DB::table('dashboard_widgets')->where('system_widget', 'net-worth-projection')->exists())->toBeFalse()
        ->and(DB::table('dashboard_widgets')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all())->toBe($before)
        ->and(DB::table('dashboard_widgets')->where('dashboard_id', $dashboard->id)->orderBy('position')->pluck('position', 'id')->all())
        ->toBe([$netWorth => 0, $cashflow => 2, $userWidget => 3])
        ->and(DB::table('dashboard_widgets')->where('dashboard_id', $someoneElse->id)->pluck('id')->all())->toBe([$topLabels]);
});

it('opens the dashboard that had the card afterwards, with its other widgets in order', function () {
    $owner = User::factory()->onboarded()->create();
    Feature::for($owner)->activate(CustomDashboards::class);
    $dashboard = Dashboard::factory()->for($owner)->create(['name' => 'Wealth']);
    $definition = WidgetDefinition::factory()->for($owner)->create();
    rawDashboardWidget($dashboard, ['system_widget' => 'net-worth', 'position' => 0]);
    rawDashboardWidget($dashboard, ['system_widget' => 'net-worth-projection', 'position' => 1]);
    rawDashboardWidget($dashboard, ['system_widget' => 'cashflow', 'position' => 2, 'width' => '1/2', 'height' => 'm']);
    rawDashboardWidget($dashboard, ['widget_definition_id' => $definition->id, 'position' => 3, 'width' => '1/2', 'height' => 'm']);

    runNetWorthProjectionWidgetCleanup();

    $this->actingAs($owner)
        ->get(route('dashboard', ['dashboard' => $dashboard->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->where('selectedDashboard.id', $dashboard->id)
            ->where('selectedDashboard.widgets', fn ($widgets): bool => collect($widgets)
                ->map(fn (array $widget): array => [$widget['system_widget'], $widget['widget_definition_id'], $widget['position']])
                ->all() === [['net-worth', null, 0], ['cashflow', null, 2], [null, $definition->id, 3]])
            ->loadDeferredProps('dashboard', fn (AssertableInertia $reload) => $reload
                ->has("userWidgets.{$definition->id}")
                ->missing('netWorthProjection')));
});

it('is needed: a placement of the card left behind breaks its dashboard', function () {
    $owner = User::factory()->onboarded()->create();
    Feature::for($owner)->activate(CustomDashboards::class);
    $dashboard = Dashboard::factory()->for($owner)->create();
    rawDashboardWidget($dashboard, ['system_widget' => 'net-worth', 'position' => 0]);
    rawDashboardWidget($dashboard, ['system_widget' => 'net-worth-projection', 'position' => 1]);

    expect(fn () => DashboardWidget::query()->where('dashboard_id', $dashboard->id)->get()->map->system_widget)
        ->toThrow(ValueError::class);

    $this->actingAs($owner)
        ->get(route('dashboard', ['dashboard' => $dashboard->id]))
        ->assertServerError();
});
