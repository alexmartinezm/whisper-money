<?php

namespace App\Services\Widgets;

use App\Models\Account;
use App\Models\Label;
use App\Models\User;
use App\Models\WidgetDefinition;
use App\Services\Widgets\Gateway\DashboardVariables;

/**
 * What the widget preview MCP App (App\Mcp\Resources\WidgetPreview) needs to
 * draw a widget as the dashboard would: its compiled module, its data
 * resolved through the gateway as the user for their current month (each
 * call's body, as the dashboard hands it over), its lazy calls read with the
 * manifest's own params (what useLazyWidgetData().load() answers in the
 * preview, whatever params it is given: the preview reads nothing on
 * demand), the calls the API refused, and the user's currency, locale, chart colors, accounts, categories and
 * labels.
 *
 * The lazy calls are read in the same resolution as the rest, so the
 * preview reads no more rows than one load of widget data may
 * (`widgets.gateway.max_rows_per_resolution`), and the data and the lazy
 * data together stay under MaxDataBytes: the lazy data is left out first,
 * then the data ({@see self::oversized()}).
 *
 * A widget saved under older widget rules is checked again first, and one
 * that no longer passes them is served as an inert module
 * ({@see WidgetDefinitionService::recheck()}).
 *
 * The widget tools put it in their result's `_meta` under MetaKey
 * (resources/js/widgets/preview/main.tsx reads the same key), so the agent
 * never pays for the module and the data in its context.
 */
class WidgetPreviewPayload
{
    public const string MetaKey = 'whisper-money/widget-preview';

    /**
     * Past this much data the preview says so instead of carrying it: chat
     * clients cap what a tool result may hold.
     *
     * @api The tests weigh payloads at this limit.
     */
    public const int MaxDataBytes = 1_000_000;

    public function __construct(private WidgetDefinitionService $widgets) {}

    /**
     * @return array{widget_id: string, name: string, revision: int, js: string, size: array{width: string, height: string}, frame: 'card'|'none', data: array<string, mixed>|null, lazy_data: object|null, lazy_data_too_large: bool, data_too_large: bool, state: object, failures: list<array{key: string, status: int, message: string, lazy: bool}>, currency: string, locale: string, chart_color_scheme: string, accounts: array<string, array{type: string, bankName: string|null, bankLogo: string|null}>, categories: list<array<string, mixed>>, labels: list<array{id: string, name: string, color: string}>}
     */
    public function for(User $user, WidgetDefinition $widget): array
    {
        // A widget saved under older rules is checked again before its module
        // leaves the server; one that fails is served inert.
        $this->widgets->recheck($widget);

        $answers = $this->widgets->previewData($user, $widget, DashboardVariables::currentMonthOf($user));

        $data = array_map(fn (array $answer): mixed => $answer['body'], $answers['data']);
        $lazyData = $this->bodies($answers['lazy']);
        ['data' => $tooLarge, 'lazy_data' => $lazyTooLarge] = self::oversized($data, $lazyData);
        $size = $widget->defaultSize();

        return [
            'widget_id' => $widget->id,
            'name' => $widget->name,
            'revision' => $widget->revision,
            'js' => $widget->compiled_js,
            'size' => ['width' => $size['width']->value, 'height' => $size['height']->value],
            'frame' => $widget->frame()->value,
            'data' => $tooLarge ? null : $data,
            'lazy_data' => $lazyTooLarge ? null : (object) $lazyData,
            'lazy_data_too_large' => $lazyTooLarge,
            'data_too_large' => $tooLarge,
            // Drawn as the user left it; the preview never writes it.
            'state' => (object) $widget->stateValues(),
            'failures' => [...$this->failures($answers['data'], lazy: false), ...$this->failures($answers['lazy'], lazy: true)],
            'currency' => $user->currency_code ?? 'EUR',
            'locale' => $user->formatLocale(),
            'chart_color_scheme' => $user->setting?->chart_color_scheme->value ?? 'colorful',
            'accounts' => $user->accounts()->with('bank:id,name,logo')->get()
                ->mapWithKeys(fn (Account $account): array => [$account->id => [
                    'type' => $account->type->value,
                    'bankName' => $account->bank?->name,
                    'bankLogo' => $account->bank?->logo,
                ]])->all(),
            // What <TransactionList> draws a row's category circle and labels with.
            'categories' => $user->categories()->forDisplay()
                ->get(['id', 'name', 'icon', 'color', 'type', 'cashflow_direction', 'parent_id'])
                ->toArray(),
            'labels' => $user->labels()->orderBy('name')->get(['id', 'name', 'color'])
                ->map(fn (Label $label): array => ['id' => $label->id, 'name' => $label->name, 'color' => $label->color])
                ->all(),
        ];
    }

    /**
     * Which of the data and the lazy data the payload leaves out so the two
     * together stay under MaxDataBytes: the lazy data first, so a large lazy
     * call never keeps the rest of the widget from drawing, then the data
     * when it does not fit even alone.
     *
     * @api The tests call it at the limit, without building a payload.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $lazyData
     * @return array{data: bool, lazy_data: bool}
     */
    public static function oversized(array $data, array $lazyData): array
    {
        $dataBytes = self::bytes($data);

        return [
            'data' => $dataBytes > self::MaxDataBytes,
            'lazy_data' => $lazyData !== [] && $dataBytes + self::bytes($lazyData) > self::MaxDataBytes,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function bytes(array $data): int
    {
        return strlen((string) json_encode($data));
    }

    /**
     * The body of each call that answered, by key: a refused one fails the
     * load() instead ({@see self::failures()}).
     *
     * @param  array<string, array{status: int, body: array<mixed>}>  $answers
     * @return array<string, mixed>
     */
    private function bodies(array $answers): array
    {
        return array_map(fn (array $answer): mixed => $answer['body'], array_filter($answers, fn (array $answer): bool => $answer['status'] < 400));
    }

    /**
     * The calls the API refused. The dashboard shows a refused call in the
     * widget's place instead of drawing it; a refused lazy call only fails
     * its load().
     *
     * @param  array<string, array{status: int, body: array<mixed>}>  $answers
     * @return list<array{key: string, status: int, message: string, lazy: bool}>
     */
    private function failures(array $answers, bool $lazy): array
    {
        $failures = [];

        foreach ($answers as $key => $answer) {
            if ($answer['status'] >= 400) {
                $message = $answer['body']['message'] ?? null;
                $failures[] = [
                    'key' => (string) $key,
                    'status' => $answer['status'],
                    'message' => is_string($message) ? $message : "The call failed with status {$answer['status']}.",
                    'lazy' => $lazy,
                ];
            }
        }

        return $failures;
    }
}
