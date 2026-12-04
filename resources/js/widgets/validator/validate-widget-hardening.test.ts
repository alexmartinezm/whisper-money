// @vitest-environment node
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import { FORBIDDEN_PROPERTY_NAMES } from './allowlist';
import { GET_FORBIDDEN_KEYS } from './sdk-spec';
import { validateWidget } from './validate-widget';

const imports = `import { useEffect, useMemo, useState } from 'react';
import { Bar } from 'recharts';
import { Button, get, useWidgetData, wm } from '@whisper-money/widget-sdk';
`;

/** A widget whose body runs `setup` before rendering `jsx`. */
function widget(setup: string, jsx = '<div />'): string {
    return `${imports}
export default function Widget() {
    const data = useWidgetData();
    ${setup}
    return (${jsx});
}`;
}

/** A widget that runs `code` at the top level of its module. */
function topLevel(code: string): string {
    return `${imports}
${code}
export default function Widget() { return <div />; }`;
}

/** A source of tests/Fixtures/widgets/rejected: validator input only. */
function rejectedFixture(file: string): string {
    return readFileSync(
        path.resolve(
            __dirname,
            '../../../../tests/Fixtures/widgets/rejected',
            file,
        ),
        'utf8',
    );
}

/**
 * The chain the hardening closes, kept as validator input only: a widget that
 * swaps `Array.from` at load, waits for the app to call it with a NodeList and
 * writes HTML through the node. It is never compiled or run.
 */
const CHAIN_FIXTURE = rejectedFixture('array-from-chain.tsx');

const WRITES: [name: string, source: string][] = [
    ['static method of Array', topLevel('Array.from = (x) => [];')],
    ['static method of Object', topLevel('Object.keys = (o) => [];')],
    ['JSON.parse', topLevel('JSON.parse = (s) => s;')],
    ['Math.max', topLevel('Math.max = () => 0;')],
    ['Date.now', topLevel('Date.now = () => 0;')],
    ['Intl constructor', topLevel('Intl.NumberFormat = (a) => a;')],
    [
        'static of an Intl constructor',
        topLevel('Intl.NumberFormat.supportedLocalesOf = () => [];'),
    ],
    ['the global itself', topLevel('Math = { max: () => 0 };')],
    ['an unknown global', topLevel('parseInt = () => 0;')],
    ['compound assignment', topLevel('Math.PI += 1;')],
    ['logical assignment', topLevel('Date.now ??= () => 0;')],
    ['prefix increment', topLevel('++Math.PI;')],
    ['postfix decrement', topLevel('Math.PI--;')],
    ['delete', topLevel('delete JSON.parse;')],
    ['delete with optional chaining', topLevel('delete JSON?.parse;')],
    ['bracket literal', topLevel('JSON["parse"] = (s) => s;')],
    ['parenthesised', topLevel('(Math).max = () => 0;')],
    ['as wrapper', topLevel('(Math as any).max = () => 0;')],
    ['non-null wrapper', topLevel('Math!.max = () => 0;')],
    ['comma expression', topLevel('(0, Math).max = () => 0;')],
    ['deep path through a call', topLevel('Array.from([]).length = 3;')],
    [
        'inside a nested function',
        topLevel('function f() { Number.isFinite = () => true; }'),
    ],
    [
        'inside an effect',
        widget('useEffect(() => { Object.entries = () => []; }, []);'),
    ],
    [
        'inside an event handler',
        widget(
            '',
            '<button type="button" onClick={() => { Date.now = () => 0; }}>x</button>',
        ),
    ],
    ['an SDK import', topLevel('wm.download = () => undefined;')],
    ['a component import', topLevel('Button.render = () => null;')],
    ['a React import', topLevel('useMemo.x = 1;')],
    ['a recharts import', topLevel('Bar.defaultProps = {};')],
    ['for-of target', topLevel('for (Math.x of [1]) {}')],
    ['for-in target', topLevel('for (JSON.y in {}) {}')],
];

const ALIASES: [name: string, source: string][] = [
    ['alias variable', topLevel('const M = Math; M.max = () => 0;')],
    ['alias of a constructor', topLevel('const D = Date; D.now = () => 0;')],
    ['alias of an Intl constructor', topLevel('const F = Intl.NumberFormat;')],
    [
        'object literal holding the global',
        topLevel('const o = { m: Math }; o.m.max = () => 0;'),
    ],
    ['shorthand property', topLevel('const o = { JSON };')],
    ['shorthand property of a page global', topLevel('const o = { window };')],
    ['array literal', topLevel('const list = [Date];')],
    ['spread', topLevel('const o = { ...Math };')],
    [
        'argument to an own function',
        topLevel('function f(m) { m.max = () => 0; }\nf(Math);'),
    ],
    [
        'constructor as an argument to an own function',
        topLevel('function f(n) { n.isFinite = () => true; }\nf(Number);'),
    ],
    [
        'default parameter',
        topLevel('function f(m = Math) { m.max = () => 0; }'),
    ],
    [
        'destructuring default',
        topLevel('const { m = JSON } = {}; m.parse = (s) => s;'),
    ],
    ['destructuring the global', topLevel('const { max } = Math;')],
    ['returned', topLevel('function f() { return Set; }')],
    ['ternary', topLevel('const x = true ? Map : null;')],
    ['comma aliasing', topLevel('const x = (0, Math);')],
    ['JSX attribute', widget('', '<div title={String} />')],
];

describe('validateWidget: writes to globals and imports', () => {
    it.each(WRITES)('rejects a write to %s', (_name, source) => {
        expect(validateWidget(source).map((error) => error.code)).toContain(
            'mutate-global',
        );
    });

    it.each(ALIASES)(
        'rejects the shared global through %s',
        (_name, source) => {
            const codes = validateWidget(source).map((error) => error.code);

            expect(codes).toContain('global');
        },
    );

    it('rejects the exact chain that reached script execution', () => {
        const codes = validateWidget(CHAIN_FIXTURE).map((error) => error.code);

        expect(codes).toContain('mutate-global');
        expect(codes).toContain('forbidden-property');
    });

    it('tells the agent to keep a copy of its own', () => {
        const [error] = validateWidget(topLevel('Array.from = (x) => [];'));

        expect(error.code).toBe('mutate-global');
        expect(error.message).toContain('Array');
        expect(error.message).toContain('in a variable declared in the widget');
    });
});

describe('validateWidget: shared methods', () => {
    it.each([
        [
            'hasOwnProperty',
            topLevel(
                'const hop = ({}).hasOwnProperty; hop.call = () => false;',
            ),
        ],
        [
            'slice',
            topLevel('const s = [].slice; s.call = (x) => Array.from(x);'),
        ],
        [
            'toString',
            topLevel(
                "const o = {}; o.toString.call = (v) => '[object Object]';",
            ),
        ],
        ['push', topLevel('[].push.apply = (t, a) => 0;')],
        ['at', topLevel("''.at.call = (s, i) => s;")],
        [
            'destructured call',
            topLevel('const f = () => 1; const { call } = f;'),
        ],
        ['bracketed call', topLevel("const f = () => 1; const c = f['call'];")],
        ['optional call', topLevel('const f = () => 1; const c = f?.call;')],
        ['bind', topLevel('const f = () => 1; const g = f.bind(null);')],
        [
            'call through get()',
            widget("const f = () => 1; const c = get(f, 'call');"),
        ],
    ])('rejects reaching .call/.apply/.bind: %s', (_name, source) => {
        expect(validateWidget(source).map((error) => error.code)).toContain(
            'forbidden-property',
        );
    });
});

describe('validateWidget: DOM and React internals', () => {
    it.each([
        'insertAdjacentHTML',
        'innerHTML',
        'parentElement',
        'srcElement',
        'item',
        'querySelector',
        'stateNode',
        'return',
        'cookie',
        'addEventListener',
    ])('rejects reading .%s', (name) => {
        expect(validateWidget(widget(`const v = data.x.${name};`))).toEqual([
            expect.objectContaining({ code: 'forbidden-property' }),
        ]);
    });

    it('rejects React keys on DOM nodes, dotted, bracketed and through get()', () => {
        for (const setup of [
            'const v = data.__reactProps$abc;',
            "const v = data['__reactFiber$abc'];",
            "const v = get(data, '__reactFiber$abc');",
            'const v = data._reactRootContainer;',
        ]) {
            expect(
                validateWidget(widget(setup)).map((error) => error.code),
            ).toEqual(['forbidden-property']);
        }
    });

    it('keeps return statements and the names data uses', () => {
        expect(
            validateWidget(
                widget(
                    'const top = data.top; const parent = data.parent; const v = data.value; const c = data.children;',
                    '<div style={{ top: 1 }}>{String(top)}{String(parent)}{String(v)}{String(c)}</div>',
                ),
            ),
        ).toEqual([]);
    });

    it('keeps prototypes out of reach of dots and get()', () => {
        for (const name of ['prototype', 'constructor', '__proto__']) {
            expect(FORBIDDEN_PROPERTY_NAMES.has(name)).toBe(true);
            expect(GET_FORBIDDEN_KEYS.has(name)).toBe(true);
        }
    });
});

describe('validateWidget: legitimate idioms stay valid', () => {
    it.each([
        ['map(Number)', widget('const n = [data.a].map(Number);')],
        ['filter(Boolean)', widget('const n = [data.a].filter(Boolean);')],
        [
            'Array.from with Number',
            widget('const n = Array.from([1], Number);'),
        ],
        ['new Map()', widget('const m = new Map(); m.set("a", 1);')],
        ['new Set()', widget('const s = new Set([1]);')],
        [
            'Intl.NumberFormat',
            widget("const s = new Intl.NumberFormat('es-ES').format(1);"),
        ],
        [
            'Intl static method',
            widget("const s = Intl.NumberFormat.supportedLocalesOf(['es']);"),
        ],
        ['Math.max(...xs)', widget('const m = Math.max(...[1, 2]);')],
        ['Math.PI as a value', widget('const r = Math.PI * 2;')],
        ['JSON.stringify', widget('const s = JSON.stringify(data);')],
        ['Date.now()', widget('const t = Date.now();')],
        ['new Date()', widget('const d = new Date(2026, 0, 1);')],
        ['Number(x)', widget('const n = Number(data.a);')],
        ['instanceof Date', widget('const ok = data.a instanceof Date;')],
        ['String.raw', widget('const s = String.raw`a`;')],
        [
            'compound assignment on a local',
            widget(
                'const acc = { total: 0 }; for (const n of [1, 2]) { acc.total += n; }',
            ),
        ],
        [
            'counters and locals',
            widget('let i = 0; i++; --i; const box = { a: 1 }; delete box.a;'),
        ],
        [
            'reduce accumulator',
            widget(
                'const t = [1].reduce((acc, n) => { acc.total += n; return acc; }, { total: 0 });',
            ),
        ],
        ['spread copy', widget('const copy = [...[1, 2]];')],
        ['shadowed global', widget('const Math = { max: 1 }; Math.max = 2;')],
        ['parseFloat as callback', widget('const n = ["1"].map(parseFloat);')],
        ['state setter', widget('const [n, setN] = useState(0); setN(n + 1);')],
    ])('accepts %s', (_name, source) => {
        expect(validateWidget(source)).toEqual([]);
    });
});

/**
 * `RegExp` is constructor-only (CONSTRUCTOR_ONLY_GLOBALS): its legacy statics
 * hold the last string any code on the page matched, so a widget may call it
 * and nothing else. Stricter than Number or Date: no member read, no write,
 * no `instanceof`, no argument, not even to an array callback. `typeof
 * RegExp` would only yield "function", but it is refused too: the rule is
 * the bare name as the callee, with no exception to reason about, and no
 * widget needs it. Regexes the widget builds are its own objects.
 */
const REGEXP_REFUSED: [name: string, source: string, code: string][] = [
    // Prototypes and constructors through an instance
    [
        'constructor of a literal',
        widget('const C = /a/.constructor;'),
        'forbidden-property',
    ],
    [
        'constructor of a new RegExp',
        widget("const C = new RegExp('a').constructor;"),
        'forbidden-property',
    ],
    [
        '__proto__ of a literal',
        widget('const re = /a/; const p = re.__proto__;'),
        'forbidden-property',
    ],
    [
        'bracketed constructor',
        widget("const re = /a/; const C = re['constructor'];"),
        'forbidden-property',
    ],
    [
        'get(re, constructor)',
        widget("const re = /a/; const C = get(re, 'constructor');"),
        'forbidden-property',
    ],
    [
        'get(re, __proto__)',
        widget("const p = get(new RegExp('a'), '__proto__');"),
        'forbidden-property',
    ],
    ['RegExp.prototype', widget('const p = RegExp.prototype;'), 'global'],
    [
        'prototype through an instance constructor',
        topLevel('/a/.constructor.prototype.exec = () => null;'),
        'forbidden-property',
    ],
    [
        'Object.getPrototypeOf',
        widget('const p = Object.getPrototypeOf(/a/);'),
        'global',
    ],
    [
        'Reflect.getPrototypeOf',
        widget('const p = Reflect.getPrototypeOf(/a/);'),
        'global',
    ],
    [
        'Reflect.construct',
        widget("const re = Reflect.construct(RegExp, ['a']);"),
        'global',
    ],
    [
        'Function returning RegExp',
        widget("const R = Function('return RegExp')();"),
        'global',
    ],
    [
        'new Function returning RegExp',
        widget("const R = new Function('return RegExp')();"),
        'global',
    ],
    ['globalThis.RegExp', widget('const R = globalThis.RegExp;'), 'global'],
    ['window.RegExp', widget('const R = window.RegExp;'), 'global'],
    // Writes rooted at RegExp
    [
        'RegExp.prototype.exec',
        topLevel('RegExp.prototype.exec = () => null;'),
        'mutate-global',
    ],
    [
        'RegExp.prototype.test',
        topLevel('RegExp.prototype.test = () => true;'),
        'mutate-global',
    ],
    ['RegExp.lastIndex', topLevel('RegExp.lastIndex = 0;'), 'mutate-global'],
    ['RegExp itself', topLevel('RegExp = () => null;'), 'mutate-global'],
    ['RegExp.$1', topLevel("RegExp.$1 = 'x';"), 'mutate-global'],
    ['RegExp.input +=', topLevel("RegExp.input += 'x';"), 'mutate-global'],
    ['delete RegExp.input', topLevel('delete RegExp.input;'), 'mutate-global'],
    // Legacy statics
    ['RegExp.$1 read', widget('const v = RegExp.$1;'), 'global'],
    ['RegExp.input read', widget('const v = RegExp.input;'), 'global'],
    ['RegExp.lastMatch read', widget('const v = RegExp.lastMatch;'), 'global'],
    [
        'RegExp.leftContext read',
        widget('const v = RegExp.leftContext;'),
        'global',
    ],
    [
        'RegExp.rightContext read',
        widget('const v = RegExp.rightContext;'),
        'global',
    ],
    ["RegExp['$_'] read", widget("const v = RegExp['$_'];"), 'global'],
    ["RegExp['$&'] read", widget("const v = RegExp['$&'];"), 'global'],
    ['optional static read', widget('const v = RegExp?.input;'), 'global'],
    ['destructured static', widget('const { $1 } = RegExp;'), 'global'],
    // Symbol hooks
    ['Symbol.replace', widget('const s = Symbol.replace;'), 'global'],
    ['Symbol.match', widget('const s = Symbol.match;'), 'global'],
    ['Symbol.split', widget('const s = Symbol.split;'), 'global'],
    ['Symbol.species', widget('const s = Symbol.species;'), 'global'],
    [
        'Symbol.replace as a computed method key',
        widget(
            "const hook = { [Symbol.replace]() { return ''; } }; const s = 'a'.replace(hook, 'b');",
        ),
        'global',
    ],
    // RegExp kept as a value
    [
        'instanceof RegExp',
        widget('const ok = data.a instanceof RegExp;'),
        'global',
    ],
    [
        'argument to an own function',
        topLevel('function f(r) { return r; }\nf(RegExp);'),
        'global',
    ],
    ['array callback', widget("const xs = ['a'].map(RegExp);"), 'global'],
    [
        'Array.from callback',
        widget("const xs = Array.from(['a'], RegExp);"),
        'global',
    ],
    ['array literal', widget('const list = [RegExp];'), 'global'],
    ['ternary', widget('const R = data.a ? RegExp : null;'), 'global'],
    [
        'default parameter',
        topLevel('function f(r = RegExp) { return r; }'),
        'global',
    ],
    ['object spread', widget('const o = { ...RegExp };'), 'global'],
    ['returned', topLevel('function f() { return RegExp; }'), 'global'],
    ['typeof', widget('const t = typeof RegExp;'), 'global'],
    ['comma callee', widget("const re = (0, RegExp)('a');"), 'global'],
    ['non-null callee', widget("const re = RegExp!('a');"), 'global'],
    ['RegExp.bind', widget('const R = RegExp.bind(null);'), 'global'],
    ['RegExp.call', widget("const re = RegExp.call(null, 'a');"), 'global'],
    ['RegExp.apply', widget("const re = RegExp.apply(null, ['a']);"), 'global'],
    ['JSX attribute', widget('', '<div title={RegExp} />'), 'global'],
];

describe('validateWidget: RegExp is constructor-only', () => {
    it.each(REGEXP_REFUSED)('rejects %s', (_name, source, code) => {
        expect(validateWidget(source).map((error) => error.code)).toContain(
            code,
        );
    });

    it.each([
        [
            'regex literals with flags',
            widget(
                'const t = String(data.a); const ok = /^a/gi.test(t) && /b/u.test(t) && /c./s.test(t) && /d/y.test(t) && /(?<y>\\d{4})/d.test(t);',
            ),
        ],
        [
            'new RegExp from data with flags',
            widget("const re = new RegExp(String(data.term), 'i');"),
        ],
        ['RegExp called', widget('const re = RegExp(String(data.term));')],
        [
            'escaping data before building a pattern',
            widget(
                "const term = String(data.term).replace(/[.*+?^${}()|[\\]\\\\]/g, '\\\\$&'); const re = new RegExp(term, 'gi');",
            ),
        ],
        [
            'lastIndex on its own regex',
            widget('const re = /a/g; re.lastIndex = 0;'),
        ],
        [
            'exec replaced on its own regex (the widget own object)',
            widget('const re = /a/; re.exec = () => null;'),
        ],
        [
            'replace with a function',
            widget(
                'const re = /\\w+/g; const s = String(data.a).replace(re, (m) => m.toUpperCase());',
            ),
        ],
        [
            'matchAll iterated',
            widget(
                'let n = 0; for (const m of String(data.a).matchAll(/a/g)) { n += m.index ?? 0; }',
            ),
        ],
        [
            'exec reading index, input and groups',
            widget(
                'const m = /(?<year>\\d{4})/.exec(String(data.a)); const y = m?.groups?.year; const i = m?.index; const all = m?.input; const first = m?.[1];',
            ),
        ],
        [
            'split, match and search',
            widget(
                'const t = String(data.a); const parts = t.split(/,\\s*/); const found = t.match(/\\d+/g); const at = t.search(/x/);',
            ),
        ],
        [
            'a local named RegExp',
            widget('const RegExp = { input: 1 }; const v = RegExp.input;'),
        ],
    ])('accepts %s', (_name, source) => {
        expect(validateWidget(source)).toEqual([]);
    });
});

const interactiveImports = `import { useMemo, useState } from 'react';
import { get, Input, Label, Select, SelectItem, Switch, Tabs, TabsContent, useWidgetData, useWidgetState, wm } from '@whisper-money/widget-sdk';
`;

/** A widget with the SDK's interactive primitives, rendering `jsx` after `setup`. */
function interactive(jsx: string, setup = ''): string {
    return `${interactiveImports}
export default function Widget() {
    const data = useWidgetData();
    const [open, setOpen] = useState(false);
    ${setup}
    return (${jsx});
}`;
}

const INTERACTIVE_COMPONENTS = [
    'Input',
    'Label',
    'Switch',
    'Select',
    'SelectItem',
    'Tabs',
    'TabsContent',
];

/**
 * The SDK's interactive primitives (upstream #1483) hand values to a
 * widget's callbacks and draw in portals. A callback takes the one value the
 * SDK passes and nothing it could use to ask for more; the SDK never calls a
 * function the widget did not write; and the components take only the props
 * listed for them.
 */
const INTERACTIVE_REFUSED: [name: string, source: string, code: string][] = [
    // Callbacks that try to capture more than the one value
    [
        'destructured parameter',
        interactive(
            '<Input onValueChange={({ length }) => setOpen(length > 0)} />',
        ),
        'handler',
    ],
    [
        'array pattern parameter',
        interactive(
            '<Select onValueChange={([first]) => setOpen(first === "a")} />',
        ),
        'handler',
    ],
    [
        'rest parameter',
        interactive(
            '<Switch onCheckedChange={(...args) => setOpen(args.length > 1)} />',
        ),
        'handler',
    ],
    [
        'default parameter',
        interactive(
            '<Tabs onValueChange={(value = "x") => setOpen(value === "x")} />',
        ),
        'handler',
    ],
    [
        'second parameter',
        interactive(
            '<Switch checked={open} onCheckedChange={(next, event) => setOpen(next)} />',
        ),
        'handler',
    ],
    [
        'declared function with a rest parameter',
        interactive(
            '<Input onCommit={capture} />',
            'const capture = (...values) => setOpen(values.length > 1);',
        ),
        'handler',
    ],
    [
        'this parameter',
        interactive(
            '<Input onCommit={capture} />',
            'function capture(this: unknown) { setOpen(true); }',
        ),
        'handler',
    ],
    // SDK functions and globals handed over as callbacks
    [
        'wm.open as a callback',
        interactive('<Input onCommit={wm.open} />'),
        'handler',
    ],
    [
        'wm.download as a callback',
        interactive('<Select onValueChange={wm.download} />'),
        'handler',
    ],
    [
        'get as a callback',
        interactive('<Tabs onValueChange={get} />'),
        'handler',
    ],
    [
        'useWidgetData as a callback',
        interactive('<Switch onCheckedChange={useWidgetData} />'),
        'handler',
    ],
    [
        'Function as a callback',
        interactive('<Input onCommit={Function} />'),
        'handler',
    ],
    [
        'Array.from as a callback',
        interactive('<Input onValueChange={Array.from} />'),
        'handler',
    ],
    [
        'parseInt as a callback',
        interactive('<Input onValueChange={parseInt} />'),
        'handler',
    ],
    [
        'RegExp as a callback',
        interactive('<Input onValueChange={RegExp} />'),
        'handler',
    ],
    [
        'String as a callback',
        interactive('<Select onValueChange={String} />'),
        'handler',
    ],
    [
        'a function from data',
        interactive('<Tabs onValueChange={data.onValueChange} />'),
        'handler',
    ],
    // Setters that are not React's or the SDK's
    [
        'a setter from a let',
        interactive(
            '<Input onCommit={setRent} />',
            'let [rent, setRent] = useState("");',
        ),
        'handler',
    ],
    [
        'a setter from useMemo',
        interactive(
            '<Input onCommit={setRent} />',
            'const [rent, setRent] = useMemo(() => [1, (v) => v], []);',
        ),
        'handler',
    ],
    [
        'the state value, not its setter',
        interactive(
            '<Input onCommit={rent} />',
            'const [rent, setRent] = useState("");',
        ),
        'handler',
    ],
    [
        'a setter with a default',
        interactive(
            '<Input onCommit={setRent} />',
            'const [rent, setRent = (v) => v] = useWidgetState("rent");',
        ),
        'handler',
    ],
    // Not a function at all
    [
        'a string callback',
        interactive('<Input onCommit="setOpen" />'),
        'handler',
    ],
    [
        'a number callback',
        interactive('<Switch onCheckedChange={1} />'),
        'handler',
    ],
    [
        'a null callback',
        interactive('<Switch checked={open} onCheckedChange={null} />'),
        'handler',
    ],
    [
        'an object callback',
        interactive('<Select onValueChange={{ x: 1 }} />'),
        'handler',
    ],
    ['a bare callback', interactive('<Tabs onValueChange />'), 'jsx-attribute'],
    // The callback body is widget code like any other
    [
        'a callback reaching a constructor',
        interactive(
            '<Input onCommit={(value) => setOpen(!!value.constructor)} />',
        ),
        'forbidden-property',
    ],
    [
        'a callback writing a global',
        interactive('<Input onCommit={(value) => { Math.max = () => 0; }} />'),
        'mutate-global',
    ],
    // Input types: text-like only, as literals
    [
        'password field',
        interactive('<Input type="password" />'),
        'component-prop',
    ],
    ['file field', interactive('<Input type="file" />'), 'component-prop'],
    ['hidden field', interactive('<Input type="hidden" />'), 'component-prop'],
    ['email field', interactive('<Input type="email" />'), 'component-prop'],
    ['url field', interactive('<Input type="url" />'), 'component-prop'],
    ['tel field', interactive('<Input type="tel" />'), 'component-prop'],
    [
        'computed type',
        interactive('<Input type={kind} />', 'const kind = "text";'),
        'component-prop',
    ],
    [
        'conditional type',
        interactive('<Input type={open ? "text" : "password"} />'),
        'component-prop',
    ],
    ['bare type', interactive('<Input type />'), 'jsx-attribute'],
    // Props the components do not take
    [
        'Select portal container',
        interactive('<Select container={data.node} />'),
        'component-prop',
    ],
    ['Tabs asChild', interactive('<Tabs asChild />'), 'component-prop'],
    ['Input id', interactive('<Input id="email" />'), 'component-prop'],
    ['Input name', interactive('<Input name="password" />'), 'component-prop'],
    ['Input form', interactive('<Input form="login" />'), 'component-prop'],
    [
        'Input autoComplete',
        interactive('<Input autoComplete="current-password" />'),
        'component-prop',
    ],
    [
        'Input onChange',
        interactive('<Input onChange={() => setOpen(true)} />'),
        'component-prop',
    ],
    [
        'Input onKeyDown',
        interactive('<Input onKeyDown={() => setOpen(true)} />'),
        'component-prop',
    ],
    ['Input ref', interactive('<Input ref={data.ref} />'), 'component-prop'],
    [
        'Label htmlFor',
        interactive('<Label htmlFor="email" />'),
        'component-prop',
    ],
    [
        'Switch onClick',
        interactive('<Switch onClick={() => setOpen(true)} />'),
        'component-prop',
    ],
    ['Select name', interactive('<Select name="x" />'), 'component-prop'],
    // Select is the one control with a portaled panel: only the user opens it
    ['Select open', interactive('<Select open />'), 'component-prop'],
    [
        'Select defaultOpen',
        interactive('<Select defaultOpen />'),
        'component-prop',
    ],
    [
        'Select onOpenChange',
        interactive('<Select onOpenChange={setOpen} />'),
        'component-prop',
    ],
    [
        'SelectItem onSelect',
        interactive('<SelectItem value="a" onSelect={() => setOpen(true)} />'),
        'component-prop',
    ],
    // Native form tags stay out
    ['native input', interactive('<input />'), 'jsx-tag'],
    ['native select', interactive('<select />'), 'jsx-tag'],
    ['native textarea', interactive('<textarea />'), 'jsx-tag'],
    ['native dialog', interactive('<dialog open />'), 'jsx-tag'],
    ['native form', interactive('<form />'), 'jsx-tag'],
    ['native label', interactive('<label htmlFor="x" />'), 'jsx-tag'],
    ['native option', interactive('<option />'), 'jsx-tag'],
    // Spread props on every new component
    ...INTERACTIVE_COMPONENTS.map((component): [string, string, string] => [
        `spread on <${component}>`,
        interactive(`<${component} {...data} />`),
        'jsx-spread',
    ]),
];

describe('validateWidget: interactive primitives', () => {
    it.each(INTERACTIVE_REFUSED)('rejects %s', (_name, source, code) => {
        expect(validateWidget(source).map((error) => error.code)).toContain(
            code,
        );
    });

    it.each([
        [
            'useState and useWidgetState setters',
            interactive(
                '<><Switch checked={open} onCheckedChange={setOpen} /><Input onCommit={setRent} /></>',
                'const [rent, setRent] = useWidgetState("rent");',
            ),
        ],
        [
            'a callback with one plain parameter, inline and declared',
            interactive(
                '<><Input type="number" onValueChange={(value) => setOpen(value === "")} onCommit={commit} /><Select onValueChange={pick} /></>',
                'const commit = (value) => setOpen(Number(value) > 0); function pick(value) { setOpen(value === "a"); }',
            ),
        ],
        [
            'a callback without parameters and a text field',
            interactive(
                '<><Switch onCheckedChange={() => setOpen(true)} /><Input type="text" aria-label="Rent" /></>',
            ),
        ],
        [
            'every new component with its listed props',
            interactive(
                '<><Tabs tabs={[{ value: "a", label: "A" }]} defaultValue="a"><TabsContent value="a">A</TabsContent></Tabs><Label>Día<Select value="1" placeholder="Día"><SelectItem value="1">1</SelectItem></Select></Label></>',
            ),
        ],
    ])('accepts %s', (_name, source) => {
        expect(validateWidget(source)).toEqual([]);
    });
});

/**
 * The overlays a widget would control (upstream #1483's Dialog, DropdownMenu,
 * Popover and their parts) stay in the tree but out of the SDK: a widget that
 * imports one is refused like any name the SDK does not export.
 */
const WITHHELD_OVERLAYS = [
    'Dialog',
    'DropdownMenu',
    'DropdownMenuTrigger',
    'DropdownMenuContent',
    'DropdownMenuItem',
    'DropdownMenuLabel',
    'DropdownMenuSeparator',
    'Popover',
    'PopoverTrigger',
    'PopoverContent',
] as const;

/** The refusal of an import of `name` from the SDK, as the validator words it. */
const notExported = (name: string) =>
    `"${name}" is not exported by @whisper-money/widget-sdk.`;

describe('validateWidget: overlays withheld from widgets', () => {
    it.each(WITHHELD_OVERLAYS)('rejects an import of %s', (name) => {
        const errors = validateWidget(
            `import { ${name} } from '@whisper-money/widget-sdk';\nexport default function W() { return <${name} />; }`,
        );

        expect(errors[0].code).toBe('import');
        expect(errors[0].message).toContain(notExported(name));
    });

    it.each(WITHHELD_OVERLAYS)('rejects %s under an alias', (name) => {
        const errors = validateWidget(
            `import { ${name} as Overlay } from '@whisper-money/widget-sdk';\nexport default function W() { return <Overlay />; }`,
        );

        expect(errors[0].code).toBe('import');
        expect(errors[0].message).toContain(notExported(name));
    });

    it('rejects the rent widget as it was written with them, import by import', () => {
        const imports = validateWidget(
            rejectedFixture('rent-detail-overlays.tsx'),
        ).filter((error) => error.code === 'import');

        expect(imports.map((error) => error.message)).toEqual(
            [...WITHHELD_OVERLAYS]
                .sort()
                .map((name) => expect.stringContaining(notExported(name))),
        );
    });

    it('never lists them among the names it offers', () => {
        const [error] = validateWidget(
            `import { Dialog } from '@whisper-money/widget-sdk';\nexport default function W() { return <div />; }`,
        );
        const offered = error.message.split('Available: ')[1];

        for (const name of WITHHELD_OVERLAYS) {
            expect(offered.split(', ')).not.toContain(name);
        }

        expect(offered.split(', ')).toEqual(
            expect.arrayContaining([
                'Tabs',
                'TabsContent',
                'Input',
                'Switch',
                'Select',
                'SelectItem',
                'Label',
            ]),
        );
    });
});

describe('validateWidget: the history and the page stay out of reach', () => {
    it.each([
        'history',
        'location',
        'navigator',
        'self',
        'top',
        'parent',
        'frames',
        'opener',
        'History',
        'PopStateEvent',
        'addEventListener',
        'dispatchEvent',
        'onpopstate',
    ])('refuses %s as a free name', (name) => {
        const errors = validateWidget(widget(`const value = ${name};`));

        expect(errors.map((error) => error.code)).toContain('global');
    });

    it.each([
        '@/hooks/use-back-closes',
        '@/components/shortcuts/shortcut-layer',
        '@/components/ui/dialog',
        '@/components/ui/alert-dialog',
        '@/components/ui/drawer',
        '@/components/ui/sheet',
        '@/components/ui/command',
        'vaul',
        'react-dom',
    ])('refuses an import of %s', (source) => {
        const errors = validateWidget(
            `import * as Module from '${source}';\nexport default function W() { return <div>{String(Module)}</div>; }`,
        );

        expect(errors[0].code).toBe('import');
    });

    it.each([
        'Drawer',
        'Sheet',
        'AlertDialog',
        'CommandDialog',
        'PopoverOrDrawer',
        'ShortcutLayerRoot',
        'useBackCloses',
        'installBackClosesOverlays',
    ])('finds no %s in the SDK', (name) => {
        const errors = validateWidget(
            `import { ${name} } from '@whisper-money/widget-sdk';\nexport default function W() { return <div />; }`,
        );

        expect(errors[0].code).toBe('import');
        expect(errors[0].message).toContain(notExported(name));
    });
});
