import {
    type ComponentType,
    createElement,
    Fragment,
    type ReactNode,
} from 'react';
import { sealComponent } from './runtime/seal-component';
import {
    cleanCopy,
    MAX_CHART_DEPTH,
    MAX_CHART_ITEMS,
    sanitizeChartData,
} from './sanitize-chart-data';
import {
    isPlainObject,
    ownDataValue,
    primitiveText,
    readEntries,
    type Reader,
    readList,
    REFUSED,
} from './sdk/widget-input';
import {
    hasExternalUrl,
    isPaintColor,
    STYLE_PROPERTIES,
} from './validator/allowlist';
import {
    isNameEveryObjectHas,
    isPlainChartKey,
    type PropKind,
    RECHARTS_COMPONENTS,
    TICK_KEYS,
} from './validator/component-props';

/**
 * The boundary between a widget and Recharts: every Recharts component the
 * widget module registry hands out is one of these.
 *
 * The validator checks the props it can read in the code; the boundary holds
 * the same closed lists at runtime, whatever the validator saw:
 *
 * - Only the props RECHARTS_COMPONENTS lists reach Recharts, each read as an
 *   own data property of the widget's props (never through a getter, never a
 *   method of the widget's value, see sdk/widget-input.ts) and passed through
 *   the reader of its kind into a new props object.
 * - A chart key or id is a plain name (isPlainChartKey) or a finite number.
 * - Every widget function Recharts calls receives clean, frozen copies of
 *   its arguments, as a plain call, and what it answers is read as one more
 *   widget value: text for formatters, a value for key functions. A date
 *   never has two holders: each one crossing the boundary is a new one
 *   (cleanCopy).
 * - Values hold no function, element or class instance at any depth, and a
 *   value given as text is not a name every object has.
 * - `Pie` and `Bar` get cells rebuilt here from the registry's own `Cell`
 *   elements; containers pass their children on for React to render, each
 *   registry component being its own boundary; everything else gets none.
 *
 * The statics are captured at module load: they belong to frozen
 * constructors (runtime/harden-intrinsics.ts), not to a widget's value.
 */
const { isArray } = Array;
const {
    entries: ownEntries,
    freeze,
    fromEntries,
    hasOwn,
    keys: ownKeys,
} = Object;
const { apply } = Reflect;
const isFiniteNumber = Number.isFinite;

/** What React marks its elements with, read from one of its own. */
const ELEMENT_TYPE: unknown = ownDataValue(createElement(Fragment), '$$typeof');

/**
 * How a widget function Recharts calls is wrapped, by what Recharts does
 * with its answer:
 *
 * - `key`: a `dataKey` or `nameKey` function; its answer is a value
 *   (a number, a name, a `[low, high]` range, a date), copied.
 * - `tickText`: `tickFormatter`; the answer is the tick's text.
 * - `tooltipValue`: `Tooltip`'s `formatter`; the answer is the value's text,
 *   a `[value, name]` pair of texts, or null to leave the row out.
 * - `tooltipLabel`: `Tooltip`'s `labelFormatter`; the label's text.
 * - `legendText`: `Legend`'s `formatter`; the item's text.
 */
export type FunctionTreatment =
    'key' | 'tickText' | 'tooltipValue' | 'tooltipLabel' | 'legendText';

/**
 * The treatment of every prop of kind `dataKey` or `formatter`, by component.
 * Exhaustive: createChartBoundary refuses a registry where such a prop has no
 * treatment, or where a treatment names a prop of another kind.
 */
export const FUNCTION_TREATMENTS: Readonly<
    Record<string, Readonly<Record<string, FunctionTreatment>>>
> = {
    Bar: { dataKey: 'key' },
    Line: { dataKey: 'key' },
    Area: { dataKey: 'key' },
    Pie: { dataKey: 'key', nameKey: 'key' },
    XAxis: { dataKey: 'key', tickFormatter: 'tickText' },
    YAxis: { dataKey: 'key', tickFormatter: 'tickText' },
    Tooltip: { formatter: 'tooltipValue', labelFormatter: 'tooltipLabel' },
    Legend: { formatter: 'legendText' },
};

/**
 * What happens to the children of a component: `render`, passed on for React
 * to render (containers); `cells`, rebuilt from the registry's `Cell`
 * elements (the components Recharts reads cells from). Any other component
 * gets no children.
 */
export const CHILDREN_TREATMENTS: Readonly<Record<string, 'render' | 'cells'>> =
    {
        ResponsiveContainer: 'render',
        BarChart: 'render',
        LineChart: 'render',
        AreaChart: 'render',
        PieChart: 'render',
        Pie: 'cells',
        Bar: 'cells',
    };

/** The prop kinds a Recharts component may list, each with its reader. */
const KIND_READERS: Readonly<Partial<Record<PropKind, Reader<unknown>>>> = {
    value: readValue,
    boolean: (value) => (typeof value === 'boolean' ? value : REFUSED),
    text: (value) => textOf(value) ?? REFUSED,
    color: readColor,
    className: (value) => (typeof value === 'string' ? value : REFUSED),
    style: readStyle,
    tick: readTick,
    id: readName,
};

/** Every prop kind a Recharts component may list: each one has a boundary. */
export const CHART_PROP_KINDS: ReadonlySet<PropKind> = new Set<PropKind>([
    ...(ownKeys(KIND_READERS) as PropKind[]),
    'dataKey',
    'formatter',
]);

export type WidgetFunction = (...args: unknown[]) => unknown;

type AnswerReader = (answer: unknown, copies: readonly unknown[]) => unknown;

const ANSWER_READERS: Readonly<Record<FunctionTreatment, AnswerReader>> = {
    key: (answer) => cleanCopy(answer),
    tickText: textOrFirst,
    tooltipValue: readTooltipValue,
    tooltipLabel: textOrFirst,
    legendText: textOrFirst,
};

/** One wrapper per widget function and treatment, so it stays the same. */
const wrappers: Readonly<Record<FunctionTreatment, WeakMap<object, unknown>>> =
    {
        key: new WeakMap(),
        tickText: new WeakMap(),
        tooltipValue: new WeakMap(),
        tooltipLabel: new WeakMap(),
        legendText: new WeakMap(),
    };

/** Every component createChartBoundary made. */
const boundaries = new WeakSet<object>();

type PropPlan = readonly (readonly [string, Reader<unknown>])[];

/**
 * The Recharts components widgets get, by name: one boundary for each
 * component RECHARTS_COMPONENTS lists, made from `recharts`, the module (or
 * a stand-in with the same names). Throws when a component is missing or a
 * prop has no treatment, so nothing reaches widgets without a boundary.
 */
export function createChartBoundary(
    recharts: Readonly<Record<string, unknown>>,
): Readonly<Record<string, ComponentType<object>>> {
    const cellPlan = propPlan('Cell');
    const RechartsCell = componentOf(recharts, 'Cell');

    /** The registry's `Cell`: it draws nothing; `Pie` and `Bar` read it. */
    function ChartCell(): null {
        return null;
    }

    const SealedCell = sealComponent(ChartCell, 'Cell');
    const components: Record<string, ComponentType<object>> = {};

    for (const name of ownKeys(RECHARTS_COMPONENTS)) {
        const boundary =
            name === 'Cell'
                ? SealedCell
                : sealComponent(
                      boundaryOf(
                          name,
                          componentOf(recharts, name),
                          (children) =>
                              rebuildCells(
                                  children,
                                  SealedCell,
                                  RechartsCell,
                                  cellPlan,
                              ),
                      ),
                      name,
                  );

        boundaries.add(boundary);
        components[name] = boundary as ComponentType<object>;
    }

    return components;
}

/** Whether a component is one of the boundaries createChartBoundary made. */
export function isChartBoundary(component: unknown): boolean {
    return (
        typeof component === 'object' &&
        component !== null &&
        boundaries.has(component)
    );
}

/**
 * A widget function as Recharts may call it: the widget's function gets
 * clean, frozen copies of the arguments as a plain call, and what it
 * answers is read by its treatment. The same function and treatment always
 * give the same wrapper. What the widget's function throws goes on up.
 */
export function wrapWidgetFunction(
    fn: WidgetFunction,
    treatment: FunctionTreatment,
): WidgetFunction {
    const known = wrappers[treatment];
    let wrapped = known.get(fn) as WidgetFunction | undefined;

    if (wrapped === undefined) {
        const readAnswer = ANSWER_READERS[treatment];

        wrapped = (...args: unknown[]): unknown => {
            const copies = copiesOf(args);

            return readAnswer(apply(fn, undefined, copies), copies);
        };

        known.set(fn, wrapped);
    }

    return wrapped;
}

/**
 * Call a widget function the way the chart boundary does: a plain call (it
 * cannot tell who calls it through `this`), with clean, frozen copies of the
 * arguments. Its answer is still the widget's: the caller reads it.
 */
export function callWithCopies(
    fn: WidgetFunction,
    args: readonly unknown[],
): unknown {
    return apply(fn, undefined, copiesOf(args));
}

function copiesOf(args: readonly unknown[]): unknown[] {
    const copies: unknown[] = [];

    for (let index = 0; index < args.length; index++) {
        copies[index] = cleanCopy(args[index]);
    }

    return copies;
}

function componentOf(
    recharts: Readonly<Record<string, unknown>>,
    name: string,
): ComponentType<object> {
    const component = hasOwn(recharts, name) ? recharts[name] : undefined;

    if (
        typeof component !== 'function' &&
        (typeof component !== 'object' || component === null)
    ) {
        throw new Error(`Recharts has no ${name} for widgets.`);
    }

    return component as ComponentType<object>;
}

function boundaryOf(
    name: string,
    Chart: ComponentType<object>,
    readCells: (children: unknown) => ReactNode[],
): ComponentType<object> {
    const plan = propPlan(name);
    const children = hasOwn(CHILDREN_TREATMENTS, name)
        ? CHILDREN_TREATMENTS[name]
        : null;

    function ChartBoundary(props: object): ReactNode {
        const clean = readProps(plan, props);

        if (children !== null) {
            const given = ownDataValue(props, 'children');

            if (children === 'render' && given !== REFUSED) {
                clean.children = given;
            } else if (children === 'cells') {
                const cells = readCells(given);

                if (cells.length > 0) {
                    clean.children = cells;
                }
            }
        }

        return createElement(Chart, clean);
    }

    ChartBoundary.displayName = name;

    return ChartBoundary;
}

/** Each listed prop of a component (React's `key` aside) with its reader. */
function propPlan(name: string): PropPlan {
    const treatments = hasOwn(FUNCTION_TREATMENTS, name)
        ? FUNCTION_TREATMENTS[name]
        : {};

    for (const prop of ownKeys(treatments)) {
        const kind = RECHARTS_COMPONENTS[name][prop];

        if (kind !== 'dataKey' && kind !== 'formatter') {
            throw new Error(`${name}.${prop} is not a function prop.`);
        }
    }

    return ownEntries(RECHARTS_COMPONENTS[name])
        .filter(([prop]) => prop !== 'key')
        .map(
            ([prop, kind]) =>
                [
                    prop,
                    readerOf(
                        name,
                        prop,
                        kind,
                        hasOwn(treatments, prop) ? treatments[prop] : null,
                    ),
                ] as const,
        );
}

function readerOf(
    name: string,
    prop: string,
    kind: PropKind,
    treatment: FunctionTreatment | null,
): Reader<unknown> {
    if (prop === 'data' && kind === 'value') {
        return (value) => sanitizeChartData(value) ?? REFUSED;
    }

    if (kind === 'dataKey' && treatment === 'key') {
        return (value) =>
            typeof value === 'function'
                ? wrapWidgetFunction(value as WidgetFunction, 'key')
                : readName(value);
    }

    if (kind === 'formatter' && treatment !== null && treatment !== 'key') {
        return (value) =>
            typeof value === 'function'
                ? wrapWidgetFunction(value as WidgetFunction, treatment)
                : REFUSED;
    }

    const reader = KIND_READERS[kind];

    if (reader === undefined || treatment !== null) {
        throw new Error(`${name}.${prop} has no chart boundary for its kind.`);
    }

    return reader;
}

/**
 * A new props object of the listed props the widget passed, each read as an
 * own data property and through its reader. Anything a reader refuses, and
 * any prop not listed, is left out: Recharts draws its default.
 */
function readProps(plan: PropPlan, props: object): Record<string, unknown> {
    const clean: [string, unknown][] = [];

    for (let index = 0; index < plan.length; index++) {
        const [prop, read] = plan[index];
        const given = ownDataValue(props, prop);
        const value =
            given === REFUSED || given === undefined ? REFUSED : read(given);

        if (value !== REFUSED) {
            clean[clean.length] = [prop, value];
        }
    }

    return fromEntries(clean);
}

/**
 * Real Recharts cells for `Pie` and `Bar`, made here, with the listed props
 * of each registry `Cell` among the widget's children (in lists and
 * fragments, as Recharts walks them). Anything else in there is dropped.
 */
function rebuildCells(
    children: unknown,
    ChartCell: unknown,
    RechartsCell: ComponentType<object>,
    cellPlan: PropPlan,
): ReactNode[] {
    const found: object[] = [];

    collectCells(children, ChartCell, found, 0);

    const cells: ReactNode[] = [];

    for (let index = 0; index < found.length; index++) {
        cells[index] = createElement(RechartsCell, {
            ...readProps(cellPlan, found[index]),
            key: index,
        });
    }

    return cells;
}

function collectCells(
    node: unknown,
    ChartCell: unknown,
    found: object[],
    depth: number,
): void {
    if (depth > MAX_CHART_DEPTH || found.length >= MAX_CHART_ITEMS) {
        return;
    }

    if (isArray(node)) {
        const length = ownDataValue(node, 'length');

        if (typeof length !== 'number' || length > MAX_CHART_ITEMS) {
            return;
        }

        for (let index = 0; index < length; index++) {
            collectCells(
                ownDataValue(node, `${index}`),
                ChartCell,
                found,
                depth + 1,
            );
        }

        return;
    }

    if (
        !isPlainObject(node) ||
        ownDataValue(node, '$$typeof') !== ELEMENT_TYPE
    ) {
        return;
    }

    const type = ownDataValue(node, 'type');
    const props = ownDataValue(node, 'props');

    if (!isPlainObject(props)) {
        return;
    }

    if (type === ChartCell) {
        found[found.length] = props;
    } else if (type === Fragment) {
        collectCells(
            ownDataValue(props, 'children'),
            ChartCell,
            found,
            depth + 1,
        );
    }
}

function readValue(value: unknown): unknown {
    if (typeof value === 'string' && isNameEveryObjectHas(value)) {
        return REFUSED;
    }

    const copy = cleanCopy(value);

    return copy === undefined ? REFUSED : copy;
}

/** A chart key or id written as text, or a number. */
function readName(value: unknown): unknown {
    if (typeof value === 'string') {
        return isPlainChartKey(value) ? value : REFUSED;
    }

    return typeof value === 'number' && isFiniteNumber(value) ? value : REFUSED;
}

/** A number, or text `accepts` takes. */
function readNumberOrText(
    value: unknown,
    accepts: (text: string) => boolean,
): unknown {
    if (typeof value === 'string') {
        return accepts(value) ? value : REFUSED;
    }

    return typeof value === 'number' ? value : REFUSED;
}

/**
 * A color: text a paint takes (isPaintColor), or a number, which draws as no
 * color at all.
 */
function readColor(value: unknown): unknown {
    return readNumberOrText(value, isPaintColor);
}

/**
 * A style value: a number, or text that loads nothing. No property of
 * STYLE_PROPERTIES takes an image.
 */
function readStyleValue(value: unknown): unknown {
    return readNumberOrText(value, (text) => !hasExternalUrl(text));
}

function readStyle(value: unknown): unknown {
    return readKeyed(value, (key) =>
        STYLE_PROPERTIES.has(key) ? readStyleValue : undefined,
    );
}

function readTick(value: unknown): unknown {
    if (typeof value === 'boolean') {
        return value;
    }

    return readKeyed(value, (key) =>
        hasOwn(TICK_KEYS, key) ? KIND_READERS[TICK_KEYS[key]] : undefined,
    );
}

/**
 * A new frozen object of the keys `readerFor` has a reader for, each value
 * read by it, from a plain object of the widget's.
 */
function readKeyed(
    value: unknown,
    readerFor: (key: string) => Reader<unknown> | undefined,
): unknown {
    const entries = readEntries(value);

    if (entries === null) {
        return REFUSED;
    }

    const clean: [string, unknown][] = [];

    for (let index = 0; index < entries.length; index++) {
        const [key, item] = entries[index];
        const read = readerFor(key);
        const value = read === undefined ? REFUSED : read(item);

        if (value !== REFUSED) {
            clean[clean.length] = [key, value];
        }
    }

    return freeze(fromEntries(clean));
}

function textOf(value: unknown): string | number | undefined {
    return typeof value === 'string' || typeof value === 'number'
        ? value
        : undefined;
}

/** The answer as text, or else the value it was asked to format. */
function textOrFirst(answer: unknown, copies: readonly unknown[]): unknown {
    return textOf(answer) ?? primitiveText(copies[0]);
}

/**
 * Recharts leaves a tooltip row out when its formatter answers null or
 * undefined, and takes a list as the `[value, name]` pair.
 */
function readTooltipValue(
    answer: unknown,
    copies: readonly unknown[],
): unknown {
    if (answer === null || answer === undefined) {
        return null;
    }

    const text = textOf(answer);

    if (text !== undefined) {
        return text;
    }

    const pair = readList(answer, textOf, 2);

    return pair === null ? primitiveText(copies[0]) : freeze(pair);
}
