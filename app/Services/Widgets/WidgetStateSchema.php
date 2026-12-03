<?php

namespace App\Services\Widgets;

/**
 * The state a widget's manifest declares under `state`: each key with its
 * type and default. The user writes it from the widget (useWidgetState) and
 * the agent with set_widget_state; it is kept with the widget, the same on
 * every dashboard it is on.
 *
 * A key is a string, a number, a boolean, a list of one of those (`array`)
 * or an object of one of those by string keys (`record`); `of` names the
 * item type of the last two. Nothing nests deeper. All the values together
 * stay under MaxBytes of JSON, weighed as UTF-8 (see bytes()); text that is
 * not valid UTF-8 is no string a key can hold.
 *
 * @phpstan-type Declaration array{type: string, of?: string, default?: mixed}
 * @phpstan-type StoredState array<string, array{value: mixed, updated_at: string}>
 */
final readonly class WidgetStateSchema
{
    public const array Types = ['string', 'number', 'boolean', 'array', 'record'];

    public const array ItemTypes = ['string', 'number', 'boolean'];

    /** The most keys one widget may declare. */
    public const int MaxKeys = 20;

    /** The most the values of one widget may weigh together, as JSON. */
    public const int MaxBytes = 16_384;

    /** The longest key a `record` value may have. */
    public const int MaxRecordKeyLength = 100;

    /** The longest name a declared state key may have. */
    public const int MaxKeyLength = 64;

    /**
     * How the state is written to be weighed: as UTF-8, the way the column
     * keeps it and the SDK weighs it (JSON.stringify), not with every
     * non-ASCII character escaped as \uXXXX.
     */
    private const int JsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /**
     * @param  array<string, Declaration>  $declarations
     */
    public function __construct(private array $declarations) {}

    /**
     * @param  array<string, mixed>  $manifest
     */
    public static function of(array $manifest): self
    {
        /** @var array<string, Declaration> $declarations */
        $declarations = $manifest['state'] ?? [];

        return new self($declarations);
    }

    public function declares(string $key): bool
    {
        return array_key_exists($key, $this->declarations);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->declarations));
    }

    /**
     * Why $value cannot be kept under $key, or null when it can.
     */
    public function errorFor(string $key, mixed $value): ?string
    {
        if (! $this->declares($key)) {
            return $this->keys() === []
                ? "The widget declares no state key \"{$key}\": its manifest has no state."
                : "The widget declares no state key \"{$key}\". It declares: ".implode(', ', $this->keys()).'.';
        }

        return self::valueError($this->declarations[$key], $value);
    }

    /**
     * Why $value is not of the type $declaration says, or null when it is.
     *
     * @param  Declaration  $declaration
     */
    public static function valueError(array $declaration, mixed $value): ?string
    {
        $type = $declaration['type'];
        $of = $declaration['of'] ?? 'string';

        return match ($type) {
            'array' => self::isListOf($value, $of) ? null : "It must be a list of {$of}s.",
            'record' => self::isRecordOf($value, $of) ? null : "It must be an object of {$of}s, by keys of 1 to ".self::MaxRecordKeyLength.' characters.',
            default => self::isOfType($value, $type) ? null : "It must be a {$type}.",
        };
    }

    private static function isListOf(mixed $value, string $type): bool
    {
        return is_array($value) && array_is_list($value) && self::allOfType($value, $type);
    }

    private static function isRecordOf(mixed $value, string $type): bool
    {
        return is_array($value) && self::hasRecordKeys($value) && self::allOfType($value, $type);
    }

    /**
     * Every declared key's value: the stored one, else the default. Records
     * are objects, so an empty one stays `{}` in JSON.
     *
     * @param  StoredState|null  $stored
     * @return array<string, mixed>
     */
    public function values(?array $stored): array
    {
        $values = [];

        foreach ($this->declarations as $key => $declaration) {
            $key = (string) $key;
            $value = array_key_exists($key, $stored ?? []) ? $stored[$key]['value'] : self::defaultOf($declaration);
            $values[$key] = $declaration['type'] === 'record' ? (object) $value : $value;
        }

        return $values;
    }

    /**
     * The stored keys this schema still declares with a value it accepts:
     * what a widget keeps when its manifest changes.
     *
     * @param  StoredState|null  $stored
     * @return StoredState
     */
    public function keep(?array $stored): array
    {
        return array_filter(
            $stored ?? [],
            fn (array $entry, string|int $key): bool => $this->errorFor((string) $key, $entry['value']) === null,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * How much $values weigh together, as UTF-8 JSON. What JSON cannot write
     * (text that is not UTF-8, an infinite number) weighs more than any state
     * may, so it is never kept.
     *
     * @param  array<string, mixed>  $values
     */
    public static function bytes(array $values): int
    {
        try {
            return strlen(self::encode($values));
        } catch (\JsonException) {
            return PHP_INT_MAX;
        }
    }

    /**
     * $value as the JSON the column keeps.
     *
     * @throws \JsonException
     */
    public static function encode(mixed $value): string
    {
        return json_encode($value, self::JsonFlags);
    }

    /**
     * @param  Declaration  $declaration
     */
    public static function defaultOf(array $declaration): mixed
    {
        if (array_key_exists('default', $declaration)) {
            return $declaration['default'];
        }

        return match ($declaration['type']) {
            'string' => '',
            'number' => 0,
            'boolean' => false,
            // An empty record, an object once values() presents it.
            default => [],
        };
    }

    /**
     * @param  array<mixed>  $values
     */
    private static function allOfType(array $values, string $type): bool
    {
        foreach ($values as $value) {
            if (! self::isOfType($value, $type)) {
                return false;
            }
        }

        return true;
    }

    private static function isOfType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value) && mb_check_encoding($value, 'UTF-8'),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function hasRecordKeys(array $value): bool
    {
        foreach (array_keys($value) as $key) {
            $key = (string) $key;
            $length = mb_strlen($key);

            if ($length < 1 || $length > self::MaxRecordKeyLength || ! mb_check_encoding($key, 'UTF-8')) {
                return false;
            }
        }

        return true;
    }
}
