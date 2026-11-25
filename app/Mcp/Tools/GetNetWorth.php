<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\NetWorthAnalyticsService;
use App\Services\PeriodComparator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description(<<<'TEXT'
Net worth for a date range as JSON: the current total vs the previous period, plus the
per-account balance evolution over time. Set granularity to "monthly" (default) or "daily".
Amounts are in minor units (cents).

Unlike most tools here this one takes no `space`: it aggregates every space the user has,
and there is no way to narrow it to one. Do not set its figures against a space-filtered
total without saying so — the difference is the other spaces, not a discrepancy.
TEXT)]
class GetNetWorth extends McpTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('Start date, YYYY-MM-DD.')->required(),
            'to' => $schema->string()->description('End date, YYYY-MM-DD.')->required(),
            'granularity' => $schema->string()->enum(['monthly', 'daily'])->description('Evolution granularity (default monthly). An account\'s balance in the evolution is null for a period it has no figure for: before its first recorded balance, or once it is archived.'),
        ];
    }

    protected function respond(Request $request, User $user): Response
    {
        $request->validate([
            ...PeriodComparator::rules(),
            'granularity' => ['sometimes', 'in:monthly,daily'],
        ]);

        return $this->json([
            'currency' => $this->reportingCurrency($user),
            ...app(NetWorthAnalyticsService::class)->forRange(
                $user,
                $this->requestedPeriod($request),
                $request->string('granularity')->toString() === 'daily',
                unknownAsNull: true,
            ),
        ]);
    }
}
