import { describe, expect, it } from 'vitest';
import { sanitizeChartData } from '../sanitize-chart-data';
import {
    rechartsAttributeNames,
    rechartsEventNames,
    rechartsSource,
} from '../testing/recharts-attribute-names';
import {
    isChartAttributeName,
    isFieldLeftOutOfCharts,
    ROW_DATA_NAMES,
    ROW_PAINT_NAMES,
} from './chart-attribute-names';

/**
 * The names Recharts writes onto elements, read from its own source: an
 * upgrade that lists a name this module does not cover fails here.
 */
const ATTRIBUTE_NAMES = rechartsAttributeNames();
const EVENT_NAMES = rechartsEventNames();
const PAINT_NAMES = Object.keys(ROW_PAINT_NAMES);

/** The one row a record with `fields` cleans to. */
function cleanRow(fields: Record<string, unknown>): Record<string, unknown> {
    return sanitizeChartData([fields])![0] as Record<string, unknown>;
}

describe('chart attribute names', () => {
    it('reads the lists Recharts filters element props by', () => {
        expect(ATTRIBUTE_NAMES.length).toBeGreaterThan(250);
        expect(ATTRIBUTE_NAMES).toContain('fill');
        expect(EVENT_NAMES).toContain('onClick');
        expect(EVENT_NAMES).toContain('dangerouslySetInnerHTML');
    });

    it('treats every name Recharts writes onto an element as an attribute name', () => {
        expect(
            ATTRIBUTE_NAMES.filter((name) => !isChartAttributeName(name)),
        ).toEqual([]);
    });

    it('treats every event name Recharts passes on as an attribute name, and a row never keeps one', () => {
        expect(
            EVENT_NAMES.filter((name) => !isChartAttributeName(name)),
        ).toEqual([]);
        expect(
            cleanRow(
                Object.fromEntries(EVENT_NAMES.map((name) => [name, 'a'])),
            ),
        ).toEqual({});
    });

    it('mirrors the data- prefix Recharts writes, and the filters it writes by', () => {
        expect(rechartsSource('svgPropertiesNoEvents.js')).toContain(
            "key.startsWith('data-')",
        );
        expect(rechartsSource('svgPropertiesNoEvents.js')).toContain(
            'if (isSvgElementPropKey(key) || isDataAttribute(key)) {',
        );
        expect(rechartsSource('svgPropertiesAndEvents.js')).toContain(
            'if (isSvgElementPropKey(key) || isDataAttribute(key) || isEventKey(key)) {',
        );
        expect(isChartAttributeName('data-')).toBe(true);
        expect(isChartAttributeName('data-anything')).toBe(true);
        expect(isChartAttributeName('aria-anything')).toBe(true);
        expect(isChartAttributeName('dataKey')).toBe(false);
    });

    it('lists as paint and data names only names Recharts writes onto elements', () => {
        expect(
            [...PAINT_NAMES, ...ROW_DATA_NAMES].filter(
                (name) => !ATTRIBUTE_NAMES.includes(name),
            ),
        ).toEqual([]);
    });

    it('leaves out of a row every other name Recharts writes, whatever its value', () => {
        const others = [...ATTRIBUTE_NAMES, 'data-x', 'aria-x'].filter(
            (name) => !PAINT_NAMES.includes(name) && !ROW_DATA_NAMES.has(name),
        );

        for (const value of ['red', 1, ['red', 1]]) {
            const row = cleanRow({
                total: 1,
                ...Object.fromEntries(others.map((name) => [name, value])),
            });

            expect(row).toEqual({ total: 1 });
        }

        expect(others.every(isFieldLeftOutOfCharts)).toBe(true);
    });

    it('leaves out of a record the names Recharts keeps for its own entries', () => {
        const entry = [{ dataKey: 'total', name: 'a', value: 1 }];

        expect(
            cleanRow({
                total: 1,
                tooltipPayload: entry,
                tooltipPosition: { x: 1, y: 2 },
                nested: { tooltipPayload: entry, note: 'a' },
            }),
        ).toEqual({ total: 1, nested: { note: 'a' } });
        expect(isFieldLeftOutOfCharts('tooltipPayload')).toBe(true);
        expect(isFieldLeftOutOfCharts('tooltipPosition')).toBe(true);
    });

    it('keeps paint names with paint values and data names with plain values', () => {
        expect(
            cleanRow({
                fill: 'var(--color-chart-1)',
                stroke: '#fff',
                color: 'red',
                strokeWidth: 2,
                fillOpacity: '0.5',
                strokeOpacity: 0.4,
                opacity: '50%',
                strokeDasharray: '4 2',
                name: 'Casa',
                x: 1,
                y: null,
                key: true,
            }),
        ).toEqual({
            fill: 'var(--color-chart-1)',
            stroke: '#fff',
            color: 'red',
            strokeWidth: 2,
            fillOpacity: '0.5',
            strokeOpacity: 0.4,
            opacity: '50%',
            strokeDasharray: '4 2',
            name: 'Casa',
            x: 1,
            y: null,
            key: true,
        });
        expect(
            [...PAINT_NAMES, ...ROW_DATA_NAMES].some(isFieldLeftOutOfCharts),
        ).toBe(false);
        expect(isFieldLeftOutOfCharts('total')).toBe(false);
    });
});
