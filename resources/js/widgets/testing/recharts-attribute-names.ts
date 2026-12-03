import { readFileSync } from 'node:fs';
import path from 'node:path';

/** Test-only: where Recharts keeps the lists it filters element props by. */
const RECHARTS_UTIL = path.resolve(
    __dirname,
    '../../../../node_modules/recharts/es6/util',
);

/** Test-only: one of Recharts' own source files, as text. */
export function rechartsSource(file: string): string {
    return readFileSync(path.join(RECHARTS_UTIL, file), 'utf8');
}

/** The quoted names of the array literal `var <name> = [...]` in `source`. */
function arrayLiteral(source: string, name: string): string[] {
    const match = new RegExp(`var ${name} = \\[([\\s\\S]*?)\\];`).exec(source);

    if (match === null) {
        throw new Error(`Recharts no longer declares ${name}.`);
    }

    const body = match[1]
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/\/\/.*$/gm, '');

    return [...body.matchAll(/'([^']*)'/g)].map((quoted) => quoted[1]);
}

/**
 * Test-only: the prop names Recharts writes onto the elements it draws
 * (SVGElementPropKeys, read from its source).
 */
export function rechartsAttributeNames(): string[] {
    return arrayLiteral(
        rechartsSource('svgPropertiesNoEvents.js'),
        'SVGElementPropKeys',
    );
}

/** Test-only: the event prop names Recharts passes on (EventKeys). */
export function rechartsEventNames(): string[] {
    return arrayLiteral(rechartsSource('excludeEventProps.js'), 'EventKeys');
}
