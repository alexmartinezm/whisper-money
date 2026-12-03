<?php

namespace App\Mcp\Tools\Concerns;

use App\Mcp\Tools\McpTool;
use App\Models\User;
use App\Services\Forecast\ForecastAudience;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * The forecast's MCP tools are behind the Forecast flag, like the page, and
 * read through ForecastAudience like every other way into the forecast
 * (sync adaptation, the same pattern as GuardsCustomDashboards). A user
 * without the flag never sees them: they are left out of `tools/list`, and a
 * call by name answers "not found". The refusal stays as a second check,
 * before the MCP's own gate ({@see McpTool::refusal()}), so nothing of the
 * forecast is read for a user without the flag.
 */
trait GuardsForecast
{
    /**
     * @api Called by Laravel MCP (Primitive::eligibleForRegistration()) on
     *      every list and call, never by application code.
     */
    public function shouldRegister(Request $request): bool
    {
        return self::forecastEnabledFor($request->user());
    }

    protected function refusal(User $user): ?Response
    {
        if (! self::forecastEnabledFor($user)) {
            return Response::error('The forecast is not enabled for this account.');
        }

        return null;
    }

    private static function forecastEnabledFor(mixed $user): bool
    {
        return $user instanceof User && app(ForecastAudience::class)->isActive($user);
    }
}
