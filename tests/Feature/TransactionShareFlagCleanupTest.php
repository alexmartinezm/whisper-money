<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

test('the migration deletes the stored TransactionShare assignments and nothing else', function () {
    $scope = User::class.'|'.User::factory()->create()->id;
    $other = User::class.'|'.User::factory()->create()->id;

    DB::table('features')->insert([
        ['name' => 'App\Features\TransactionShare', 'scope' => $scope, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'App\Features\TransactionShare', 'scope' => $other, 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'App\Features\TransactionSplitting', 'scope' => $scope, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'App\Features\Forecast', 'scope' => $scope, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'App\Features\CustomDashboards', 'scope' => $other, 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $migration = require database_path('migrations/2026_12_19_123634_delete_transaction_share_feature_assignments.php');
    $migration->up();

    expect(DB::table('features')->orderBy('name')->get(['name', 'scope', 'value'])->map(fn ($row): array => (array) $row)->all())
        ->toBe([
            ['name' => 'App\Features\CustomDashboards', 'scope' => $other, 'value' => 'false'],
            ['name' => 'App\Features\Forecast', 'scope' => $scope, 'value' => 'true'],
            ['name' => 'App\Features\TransactionSplitting', 'scope' => $scope, 'value' => 'true'],
        ]);
});
