import { cn } from '@/lib/utils';
import { maskDigits } from '@/utils/currency';
import { type ReactNode } from 'react';
import { Tooltip } from 'recharts';
import { callWithCopies, type WidgetFunction } from '../chart-boundary';
import { isPaintColor } from '../validator/allowlist';
import { useWidgetEnv } from './context';
import { ownDataValue, primitiveText, REFUSED } from './widget-input';

interface TooltipItem {
    name?: unknown;
    value?: unknown;
    color?: unknown;
    dataKey?: unknown;
}

interface ContentProps {
    active?: boolean;
    payload?: readonly TooltipItem[];
    label?: unknown;
}

interface ChartTooltipProps {
    /** `(value, name) => text` for each series' value. */
    valueFormatter?: unknown;
    /** `(label) => text` for the hovered point's label. */
    labelFormatter?: unknown;
    hideLabel?: unknown;
    indicator?: unknown;
    cursor?: unknown;
}

/**
 * What a widget's formatter returns, as text: never a node it built. The
 * formatter gets clean, frozen copies of the values, as a plain call, never
 * the objects Recharts keeps.
 */
function formatWith(formatter: unknown, ...values: unknown[]): string {
    return primitiveText(
        typeof formatter === 'function'
            ? callWithCopies(formatter as WidgetFunction, values)
            : values[0],
    );
}

/**
 * A series color, when it is one a paint takes (isPaintColor); exported for
 * tests.
 */
export function safeColor(color: unknown): string | undefined {
    return typeof color === 'string' && isPaintColor(color) ? color : undefined;
}

/** The tooltip box; exported for tests, widgets get `<ChartTooltip>`. */
export function ChartTooltipContent({
    active,
    payload,
    label,
    valueFormatter,
    labelFormatter,
    hideLabel,
    indicator,
}: ContentProps & ChartTooltipProps): ReactNode {
    const { privacyMode } = useWidgetEnv();

    if (!active || !payload?.length) {
        return null;
    }

    const title = hideLabel === true ? '' : formatWith(labelFormatter, label);

    return (
        <div className="grid min-w-32 gap-1.5 rounded-lg border border-border/50 bg-background px-2.5 py-1.5 text-xs shadow-xl">
            {title !== '' && <div className="font-medium">{title}</div>}
            {payload.map((item, index) => (
                <div
                    key={`${primitiveText(item.dataKey ?? item.name)}-${index}`}
                    className="flex items-center gap-2"
                >
                    <span
                        className={cn(
                            'shrink-0',
                            indicator === 'line'
                                ? 'h-3 w-1 rounded-full'
                                : 'size-2.5 rounded-xs',
                        )}
                        style={{ backgroundColor: safeColor(item.color) }}
                    />
                    <span className="min-w-0 flex-1 truncate text-muted-foreground">
                        {formatWith(undefined, item.name)}
                    </span>
                    <span className="font-mono font-medium text-foreground tabular-nums">
                        {privacyMode
                            ? maskDigits(
                                  formatWith(
                                      valueFormatter,
                                      item.value,
                                      item.name,
                                  ),
                              )
                            : formatWith(valueFormatter, item.value, item.name)}
                    </span>
                </div>
            ))}
        </div>
    );
}

/** A prop as an own data property of the widget's props, or undefined. */
function propOf(props: object, name: keyof ChartTooltipProps): unknown {
    const value = ownDataValue(props, name);

    return value === REFUSED ? undefined : value;
}

/**
 * Recharts' `<Tooltip>` with our styling, in place of `<Tooltip content>`,
 * which the validator rejects (a render prop gets the chart's internals).
 * The widget only passes formatters, which receive values and return text;
 * values are masked while privacy mode is on. The props object is the
 * widget's: each prop is read as an own data property, never through a
 * getter (see widget-input.ts).
 */
export function ChartTooltip(props: ChartTooltipProps) {
    const valueFormatter = propOf(props, 'valueFormatter');
    const labelFormatter = propOf(props, 'labelFormatter');
    const hideLabel = propOf(props, 'hideLabel');
    const indicator = propOf(props, 'indicator');
    const cursor = propOf(props, 'cursor');

    return (
        <Tooltip
            cursor={cursor !== false}
            isAnimationActive={false}
            content={(props) => (
                <ChartTooltipContent
                    active={props.active}
                    payload={props.payload as readonly TooltipItem[]}
                    label={props.label}
                    valueFormatter={valueFormatter}
                    labelFormatter={labelFormatter}
                    hideLabel={hideLabel}
                    indicator={indicator}
                />
            )}
        />
    );
}
