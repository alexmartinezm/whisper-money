import { saveBlob } from '@/lib/save-blob';
import { currentWidgetGesture } from './gesture';
import {
    isPlainObject,
    MAX_WIDGET_LIST_ITEMS,
    readEntries,
    readList,
    REFUSED,
} from './widget-input';

const isArray = Array.isArray;
const stringifyJson = JSON.stringify;
const dateToIsoString = Date.prototype.toISOString;
const applyFunction = Reflect.apply;

/** The most rows and columns a download holds; more is refused. */
const MAX_DOWNLOAD_ROWS = 100_000;
const MAX_DOWNLOAD_COLUMNS = 1_000;

/** How deep a cell holding an object or a list is written as JSON. */
const MAX_CELL_DEPTH = 3;

type Cell = string | number | boolean | null | undefined;

type Row = { cells: Cell[] } | { record: [string, Cell][] };

/**
 * `wm.download(filename, content)`: the only way a widget hands data to the
 * user. Widgets cannot create links or blobs themselves, so this is also the
 * only way out of the page for their data, and it keeps two promises:
 *
 * - It only works inside a user action on the widget, while the browser
 *   dispatches the user's event (see gesture.ts): a download a widget
 *   starts outside one (on mount, from a timer, after an await, in another
 *   widget's action) is refused.
 * - The file is always a CSV, and every cell that a spreadsheet would read
 *   as a formula (`=`, `+`, `-`, `@`, a tab or a carriage return first) is
 *   defused with a leading `'`. A bank description is written by a third
 *   party, and `=HYPERLINK(...)` in one must not run when the user opens it.
 *
 * `content` is CSV text, rows of cells, or rows of objects (their keys make
 * the header). It returns whether the download started. The content is the
 * widget's: it is read into the host's own rows and cells (see
 * widget-input.ts) before anything formats it, so none of the widget's
 * methods (`toString`, `toJSON`, a getter…) runs on the way.
 */
export type DownloadContent =
    | string
    | ReadonlyArray<ReadonlyArray<unknown>>
    | ReadonlyArray<Readonly<Record<string, unknown>>>;

export function download(filename: unknown, content: unknown): boolean {
    if (currentWidgetGesture() === null) {
        console.warn(
            'wm.download() only works inside a user action on the widget; the download was blocked.',
        );

        return false;
    }

    const rows = toRows(content);

    if (rows === null) {
        console.warn(
            `wm.download() takes CSV text, or up to ${MAX_DOWNLOAD_ROWS} rows of cells or of plain objects (no getters); nothing was downloaded.`,
        );

        return false;
    }

    saveBlob(
        new Blob(['\uFEFF', toCsv(rows)], { type: 'text/csv;charset=utf-8' }),
        csvFilename(filename),
    );

    return true;
}

/** A plain file name ending in `.csv`: no path, no control characters. */
export function csvFilename(filename: unknown): string {
    const name =
        typeof filename === 'string' || typeof filename === 'number'
            ? `${filename}`
            : '';
    const base = name
        .replace(/\.csv$/i, '')
        // eslint-disable-next-line no-control-regex
        .replace(/[\u0000-\u001f\u007f/\\:*?"<>|]+/g, '-')
        .replace(/^[.\s-]+|[.\s-]+$/g, '')
        .slice(0, 100);

    return `${base || 'widget'}.csv`;
}

/** A cell as text, with what a spreadsheet would run as a formula defused. */
export function sanitizeCsvCell(value: unknown): string {
    if (value === null || value === undefined) {
        return '';
    }

    if (typeof value === 'number' || typeof value === 'boolean') {
        return String(value);
    }

    // Objects were written as JSON by readCell; anything else left is empty.
    const text = typeof value === 'string' ? value : '';

    // A plain number written as text (`-42.10`) is data, not a formula.
    if (/^-?\d+(?:[.,]\d+)*$/.test(text)) {
        return text;
    }

    return /^[=+\-@\t\r]/.test(text) ? `'${text}` : text;
}

/** A host copy as JSON; one JSON cannot write is left empty. */
function stringify(value: unknown): string {
    try {
        return stringifyJson(value) ?? '';
    } catch {
        return '';
    }
}

/** Rows of cells, or null for content that is not one of the three shapes. */
function toRows(content: unknown): Cell[][] | null {
    if (typeof content === 'string') {
        return parseCsv(content);
    }

    const rows = readList(content, readRow, MAX_DOWNLOAD_ROWS);

    if (rows === null || rows.length === 0) {
        return null;
    }

    const cells = rows.flatMap((row) => ('cells' in row ? [row.cells] : []));

    if (cells.length === rows.length) {
        return cells;
    }

    const records = rows.flatMap((row) =>
        'record' in row ? [new Map(row.record)] : [],
    );

    if (records.length !== rows.length) {
        return null;
    }

    const header = [
        ...new Set(records.flatMap((record) => [...record.keys()])),
    ];

    return [
        header,
        ...records.map((record) => header.map((key) => record.get(key))),
    ];
}

/** One row: a list of cells or a plain object of them, as the host's copy. */
function readRow(row: unknown): Row | typeof REFUSED {
    if (isArray(row)) {
        const cells = readList(row, readCell, MAX_DOWNLOAD_COLUMNS);

        return cells === null ? REFUSED : { cells };
    }

    const entries = readEntries(row, MAX_DOWNLOAD_COLUMNS);

    if (entries === null) {
        return REFUSED;
    }

    const record: [string, Cell][] = [];

    for (const [key, value] of entries) {
        const cell = readCell(value);

        if (cell === REFUSED) {
            return REFUSED;
        }

        record.push([key, cell]);
    }

    return { record };
}

/**
 * A cell as a primitive the host formats: a primitive stays, and an object
 * or a list becomes the JSON of the host's plain copy of it (empty when it is
 * not plain data, e.g. a getter, a class instance, too deep).
 */
function readCell(value: unknown): Cell | typeof REFUSED {
    if (typeof value === 'object' && value !== null) {
        const copy = plainCopy(value, 0);

        return copy === REFUSED ? '' : stringify(copy);
    }

    return typeof value === 'function' || typeof value === 'symbol'
        ? ''
        : (value as Cell);
}

/** Plain data copied into host values, or REFUSED for anything else. */
function plainCopy(value: unknown, depth: number): unknown {
    if (typeof value !== 'object' || value === null) {
        return typeof value === 'function' || typeof value === 'symbol'
            ? REFUSED
            : value;
    }

    if (value instanceof Date) {
        return isoDate(value);
    }

    if (depth >= MAX_CELL_DEPTH) {
        return REFUSED;
    }

    const nested = (item: unknown) => plainCopy(item, depth + 1);

    if (isArray(value)) {
        return readList(value, nested) ?? REFUSED;
    }

    return isPlainObject(value) ? plainObjectCopy(value, nested) : REFUSED;
}

function plainObjectCopy(
    value: Record<string, unknown>,
    nested: (item: unknown) => unknown,
): Record<string, unknown> | typeof REFUSED {
    const entries = readEntries(value, MAX_WIDGET_LIST_ITEMS);

    if (entries === null) {
        return REFUSED;
    }

    const copy: Record<string, unknown> = Object.create(null);

    for (const [key, item] of entries) {
        const read = nested(item);

        if (read === REFUSED) {
            return REFUSED;
        }

        copy[key] = read;
    }

    return copy;
}

/** A date as JSON writes it (its ISO time), through the host's own method. */
function isoDate(value: Date): string | null {
    try {
        return applyFunction(dateToIsoString, value, []) as string;
    } catch {
        return null;
    }
}

function toCsv(rows: Cell[][]): string {
    return rows
        .map((row) =>
            row
                .map((cell) => {
                    const text = sanitizeCsvCell(cell);

                    return /[",\n\r;]/.test(text)
                        ? `"${text.replace(/"/g, '""')}"`
                        : text;
                })
                .join(','),
        )
        .join('\r\n');
}

/**
 * CSV text back into cells (RFC 4180: quoted fields, doubled quotes, line
 * breaks inside quotes), so a widget that writes its own CSV still gets every
 * cell defused.
 */
export function parseCsv(text: string): string[][] {
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;

    for (let index = 0; index < text.length; index++) {
        const char = text[index];

        if (quoted) {
            if (char === '"' && text[index + 1] === '"') {
                cell += '"';
                index++;
            } else if (char === '"') {
                quoted = false;
            } else {
                cell += char;
            }
        } else if (char === '"' && cell === '') {
            quoted = true;
        } else if (char === ',') {
            row.push(cell);
            cell = '';
        } else if (char === '\n' || char === '\r') {
            if (char === '\r' && text[index + 1] === '\n') {
                index++;
            }
            row.push(cell);
            rows.push(row);
            row = [];
            cell = '';
        } else {
            cell += char;
        }
    }

    if (cell !== '' || row.length > 0) {
        row.push(cell);
        rows.push(row);
    }

    return rows;
}
