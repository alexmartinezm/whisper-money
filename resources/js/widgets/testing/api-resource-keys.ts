import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';

/** Test-only: where the API v1 resources live; widgets get their rows. */
const RESOURCES = path.resolve(__dirname, '../../../../app/Http/Resources/V1');

/** The quoted names of every `const NAME = [...]` list in `source`. */
function constantLists(source: string): string[] {
    return [...source.matchAll(/const \w+ = \[([\s\S]*?)\];/g)].flatMap(
        (list) => [...list[1].matchAll(/'([^']*)'/g)].map((name) => name[1]),
    );
}

/**
 * Test-only: every key an API v1 resource answers with, by resource name,
 * read from its source: the keys of its arrays (`'key' =>`, at any depth) and
 * the names of its constant lists (the keys a bucket can carry).
 */
export function apiResourceKeys(): Map<string, string[]> {
    const keys = new Map<string, string[]>();

    for (const file of readdirSync(RESOURCES)) {
        const source = readFileSync(path.join(RESOURCES, file), 'utf8');

        keys.set(file.replace(/\.php$/, ''), [
            ...new Set([
                ...[...source.matchAll(/'([\w-]+)'\s*=>/g)].map(
                    (key) => key[1],
                ),
                ...constantLists(source),
            ]),
        ]);
    }

    return keys;
}
