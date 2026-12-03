<?php

namespace App\Http\Requests\Widgets;

use App\Services\Widgets\WidgetDefinitionService;
use Closure;

/**
 * What the page sends when a widget loads one of its lazy data calls
 * (useLazyWidgetData().load(params)): the dashboard's variables, as for the
 * rest of its data, and `params`, a JSON object of the endpoint parameters
 * to read with over the manifest's own. The widget chose them, so they are
 * bounded here before anything reads them: at most MaxParams of them, each
 * named like an API parameter, each a string, a number, a boolean or a flat
 * list of strings and numbers, of bounded size. Which parameters the
 * endpoint takes and what they may hold is the endpoint's to say
 * ({@see WidgetDefinitionService::loadLazy()}).
 */
class LoadLazyWidgetDataRequest extends WidgetDataRequest
{
    /**
     * A query string is no place for more; no endpoint takes that much.
     *
     * @api The tests ask at this limit.
     */
    public const int MaxParamsLength = 4_000;

    /** No endpoint takes more parameters than this. */
    public const int MaxParams = 20;

    /**
     * The longest parameter name, and the longest text a value may hold.
     *
     * @api The tests ask at this limit.
     */
    public const int MaxNameLength = 64;

    public const int MaxValueLength = 255;

    /** The most items a list parameter may hold. */
    public const int MaxListItems = 100;

    private const string NotAnObject = 'The params must be a JSON object of the endpoint\'s parameters.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // bail: a query string's params[x]=… is an array, refused as
            // not a string before anything reads it as one.
            'params' => ['bail', 'sometimes', 'string', 'max:'.self::MaxParamsLength, function (string $attribute, mixed $value, Closure $fail): void {
                $error = is_string($value)
                    ? self::paramsError(json_decode($value, true))
                    : self::NotAnObject;

                if ($error !== null) {
                    $fail($error);
                }
            }],
        ];
    }

    /**
     * The parameters to read with over the manifest's, by name.
     *
     * @return array<string, mixed>
     */
    public function overrides(): array
    {
        $params = $this->validated('params');

        return $params === null ? [] : json_decode($params, true);
    }

    /**
     * Why $params are not ones a widget may pass, or null when they are.
     */
    private static function paramsError(mixed $params): ?string
    {
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            return self::NotAnObject;
        }

        if (count($params) > self::MaxParams) {
            return 'A load takes at most '.self::MaxParams.' params.';
        }

        foreach ($params as $name => $value) {
            // D: $ is the end of the name, never before a trailing newline.
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,'.(self::MaxNameLength - 1).'}$/D', (string) $name) !== 1) {
                return 'Each param is named like an endpoint parameter, such as "from".';
            }

            if (! self::isParamValue($value)) {
                return "The {$name} param must be a string of up to ".self::MaxValueLength.' characters, a number, a boolean, or a list of up to '.self::MaxListItems.' of those strings and numbers.';
            }
        }

        return null;
    }

    private static function isParamValue(mixed $value): bool
    {
        if (is_array($value)) {
            return array_is_list($value) && count($value) <= self::MaxListItems
                && array_all($value, fn (mixed $item): bool => ! is_bool($item) && self::isScalarValue($item));
        }

        return self::isScalarValue($value);
    }

    private static function isScalarValue(mixed $value): bool
    {
        return match (true) {
            is_string($value) => mb_strlen($value) <= self::MaxValueLength,
            is_float($value) => is_finite($value),
            default => is_int($value) || is_bool($value),
        };
    }
}
