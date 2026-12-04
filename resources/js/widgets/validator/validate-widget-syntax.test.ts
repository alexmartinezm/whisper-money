// @vitest-environment node
import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import { ERASABLE_TYPE_KINDS, isTypeOnlyNode } from './ast-helpers';
import { validateWidget } from './validate-widget';

/** A widget whose body runs `setup` before rendering `jsx`. */
function widget(setup: string, jsx = '<div />'): string {
    return `import { useMemo, useState } from 'react';
import { Wallet } from 'lucide-react';
import { Bar, BarChart } from 'recharts';
import { Card, CardTitle } from '@whisper-money/widget-sdk';
type Row = { name: string; total: number };
export default function Widget() {
    ${setup}
    return (${jsx});
}`;
}

/** A widget with `code` at the top level of its module. */
function topLevel(code: string): string {
    return `${code}
export default function Widget() { return <div />; }`;
}

const codes = (source: string) =>
    validateWidget(source).map((error) => error.code);

/**
 * The node kinds `ts.isTypeNode` answers true for that still hold an
 * expression the compiler keeps.
 */
const KINDS_THAT_KEEP_AN_EXPRESSION: ReadonlySet<ts.SyntaxKind> = new Set([
    ts.SyntaxKind.ExpressionWithTypeArguments,
]);

describe('validateWidget: only what is purely a type is skipped', () => {
    it('lists every kind TypeScript calls a type as erased whole or as code', () => {
        const unlisted: string[] = [];

        for (let kind = 0; kind < ts.SyntaxKind.Count; kind++) {
            if (
                ts.isTypeNode({ kind } as ts.Node) &&
                !ERASABLE_TYPE_KINDS.has(kind) &&
                !KINDS_THAT_KEEP_AN_EXPRESSION.has(kind)
            ) {
                unlisted.push(ts.SyntaxKind[kind]);
            }
        }

        expect(unlisted).toEqual([]);
    });

    it.each(
        [...KINDS_THAT_KEEP_AN_EXPRESSION].map((kind) => [
            ts.SyntaxKind[kind],
            kind,
        ]),
    )('walks %s like code', (_name, kind) => {
        expect(isTypeOnlyNode({ kind } as ts.Node)).toBe(false);
    });

    it.each([
        ['a name', widget('const f = fetch<unknown>;')],
        ['another name', widget('const d = document<unknown>;')],
        ['a third name', widget('const g = globalThis<unknown>;')],
        [
            'a member chain',
            widget('const c = ({}).constructor.constructor<unknown>;'),
        ],
        ['a parenthesised name', widget('const f = (fetch)<unknown>;')],
        [
            'a name it then writes to',
            widget('const a = Array<unknown>; a.isArray = Array.isArray;'),
        ],
        [
            'a local name',
            widget('const f = (x: number) => x; const g = f<number>;'),
        ],
    ])(
        'type arguments belong on a call or a JSX tag: refuses them on %s',
        (_name, source) => {
            expect(codes(source)).toContain('syntax');
        },
    );

    it.each([
        [
            'generic hook calls',
            widget(
                'const [n] = useState<number>(0); const rows = useMemo<Row[]>(() => [], []);',
            ),
        ],
        [
            'a generic type',
            widget(
                'const names: Array<string> = []; const m: Map<string, Row> = new Map();',
            ),
        ],
        [
            'as and satisfies',
            widget(
                'const r = { name: "a", total: 1 } satisfies Row; const t = r as Row;',
            ),
        ],
        [
            'a type argument on a JSX tag',
            widget('', '<Wallet<Row> className="h-4 w-4" />'),
        ],
        [
            'an interface that extends a generic one',
            topLevel(
                'interface Base<T> { value: T }\ninterface Total extends Base<number> { label: string }\nconst t: Total = { value: 1, label: "a" };',
            ),
        ],
        [
            'a generic function',
            topLevel(
                'function first<T>(list: T[]): T | undefined { return list[0]; }\nconst a = first<number>([1]);',
            ),
        ],
        [
            'icons and charts',
            widget(
                'const data = [{ name: "a", total: 1 }];',
                '<div><Wallet className="h-4 w-4" size={16} strokeWidth={2} title="t" aria-label="a" /><BarChart data={data}><Bar dataKey="total" /></BarChart></div>',
            ),
        ],
    ])(
        'type arguments belong on a call or a JSX tag: keeps %s valid',
        (_name, source) => {
            expect(validateWidget(source)).toEqual([]);
        },
    );
});

describe('validateWidget: a function declaration lives at the top level or inside braces', () => {
    it.each([
        [
            'the body of an if',
            widget('if (1) function fetch() {} const f = fetch;'),
        ],
        ['the body of an else', widget('if (0) {} else function fetch() {}')],
        [
            'a labelled statement',
            widget('l: function fetch() {} const f = fetch;'),
        ],
        [
            'a top-level if',
            topLevel('if (1) function fetch() {}\nconst f = fetch;'),
        ],
        [
            'a top-level label',
            topLevel('l: function fetch() {}\nconst f = fetch;'),
        ],
        ['a loop body', widget('while (0) function g() {}')],
    ])('refuses one written as %s', (_name, source) => {
        expect(codes(source)).toContain('syntax');
    });

    it.each([
        ['at the top', topLevel('function total(a: number) { return a; }')],
        [
            'exported as the default',
            'export default function Widget() { return <div />; }',
        ],
        [
            'inside the component',
            widget(
                'function total(a: number) { return a; } const t = total(1);',
            ),
        ],
        [
            'inside braces',
            widget('if (1) { function total() { return 1; } total(); }'),
        ],
        [
            'as a function expression',
            widget('const total = function (a: number) { return a; };'),
        ],
        ['as an arrow function', widget('const total = (a: number) => a;')],
        [
            'inside a switch case block',
            widget(
                'switch (1) { case 1: { function g() { return 1; } g(); } }',
            ),
        ],
    ])('keeps a function %s', (_name, source) => {
        expect(validateWidget(source)).toEqual([]);
    });
});
