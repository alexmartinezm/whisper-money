// @vitest-environment node
import { describe, expect, it } from 'vitest';
import { apiResourceKeys } from '../testing/api-resource-keys';
import { FORBIDDEN_PROPERTY_NAMES } from './allowlist';
import { GET_FORBIDDEN_KEYS } from './sdk-spec';
import { validateWidget } from './validate-widget';

/** A widget whose body runs `setup` before rendering `jsx`. */
function widget(setup: string, jsx = '<div />'): string {
    return `import { Wallet } from 'lucide-react';
import { Bar, BarChart } from 'recharts';
import { Card, CardTitle, get, useWidgetData } from '@whisper-money/widget-sdk';
export default function Widget() {
    const data = useWidgetData();
    ${setup}
    return (${jsx});
}`;
}

const codes = (source: string) =>
    validateWidget(source).map((error) => error.code);

describe('validateWidget: an element is used, never inspected', () => {
    it.each([
        ['a member of an element', widget('const t = (<Wallet />).type;')],
        [
            'a member of a component element',
            widget('const p = (<Card />).props;'),
        ],
        ['a member of a fragment', widget('const p = (<></>).props;')],
        [
            'a member through a const',
            widget('const el = <CardTitle />; const t = el.type;'),
        ],
        [
            'a literal key of an element',
            widget("const el = <Card />; const t = el['type'];"),
        ],
        ['a destructured element', widget('const { type } = <Card />;')],
        [
            'a destructured const element',
            widget('const el = <Wallet />; const { props } = el;'),
        ],
        ['get() on an element', widget("const t = get(<Card />, 'type');")],
        [
            'the keys of an element',
            widget('const el = <Card />; const n = Object.values(el).length;'),
        ],
        [
            'the entries of an element',
            widget('const n = Object.entries(<Card />).length;'),
        ],
        ['a cast element', widget('const t = (<Card /> as any).type;')],
    ])('refuses %s', (_name, source) => {
        expect(codes(source)).toContain('element-member');
    });

    it.each([
        ['a member named render', widget('const r = data.render;')],
        ['get() of render', widget("const r = get(data, 'render');")],
    ])('refuses %s', (_name, source) => {
        expect(codes(source)).toContain('forbidden-property');
    });

    it('keeps render among the names neither dots nor get() read', () => {
        expect(FORBIDDEN_PROPERTY_NAMES.has('render')).toBe(true);
        expect(GET_FORBIDDEN_KEYS.has('render')).toBe(true);
    });

    it('finds no API field named like what an element hides', () => {
        for (const [resource, keys] of apiResourceKeys()) {
            expect(keys, resource).not.toContain('render');
        }
    });

    it.each([
        [
            'an element kept in a const and drawn',
            widget(
                'const icon = <Wallet className="h-4 w-4" />;',
                '<div>{icon}</div>',
            ),
        ],
        [
            'elements in a list',
            widget(
                'const items = [<li key="a">a</li>, <li key="b">b</li>];',
                '<ul>{items}</ul>',
            ),
        ],
        [
            'the length of a list of elements',
            widget(
                'const items = [<li key="a">a</li>];',
                '<div>{items.length}</div>',
            ),
        ],
        [
            'an element passed as a child',
            widget(
                'const title = <CardTitle>a</CardTitle>;',
                '<Card>{title}</Card>',
            ),
        ],
        [
            'a field named type on data',
            widget(
                "const rows = [{ type: 'expense', total: 1 }]; const n = rows.filter((row) => row.type === 'expense').length;",
            ),
        ],
        ['get() on data', widget("const t = get(data, 'type');")],
        ['a key named render', widget('const o = { render: 1 };')],
        [
            'a method named render',
            widget('const o = { render() { return 1; } };'),
        ],
        [
            'a shorthand key named render',
            widget('const render = 1; const o = { render };'),
        ],
        [
            'Object.values on data',
            widget('const n = Object.values(data).length;'),
        ],
        [
            'a chart with an icon',
            widget(
                'const rows = [{ name: "a", total: 1 }];',
                '<div><Wallet size={16} strokeWidth={2} title="t" aria-label="a" /><BarChart data={rows}><Bar dataKey="total" /></BarChart></div>',
            ),
        ],
    ])('keeps %s valid', (_name, source) => {
        expect(validateWidget(source)).toEqual([]);
    });
});
