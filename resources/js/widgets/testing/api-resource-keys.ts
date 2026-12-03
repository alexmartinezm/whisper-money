import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';

/** Test-only: where the API v1 resources live; widgets get their rows. */
const RESOURCES = path.resolve(__dirname, '../../../../app/Http/Resources/V1');

/** The quoted names in `text`, whichever quotes hold them. */
function quotedNames(text: string): string[] {
    return [...text.matchAll(/['"]([^'"]*)['"]/g)].map((name) => name[1]);
}

/** The names of every constant list (`const [type] NAME = [...]`) in `source`. */
function constantLists(source: string): string[] {
    return [
        ...source.matchAll(/const (?:\w+ )?\w+ = \[([\s\S]*?)\];/g),
    ].flatMap((list) => quotedNames(list[1]));
}

/** Every API v1 resource: its name and its source. */
function apiResources(): [string, string][] {
    return readdirSync(RESOURCES).map((file) => [
        file.replace(/\.php$/, ''),
        readFileSync(path.join(RESOURCES, file), 'utf8'),
    ]);
}

/** Test-only: the source of every API v1 resource. */
export function apiResourceSources(): string[] {
    return apiResources().map(([, source]) => source);
}

/**
 * Test-only: every key an API v1 resource answers with, by resource name,
 * read from its source: the keys of its arrays (`'key' =>`, at any depth) and
 * the names of its constant lists (the keys a bucket can carry).
 */
export function apiResourceKeys(): Map<string, string[]> {
    return new Map(
        apiResources().map(([name, source]) => [
            name,
            [
                ...new Set([
                    ...[...source.matchAll(/['"]([\w-]+)['"]\s*=>/g)].map(
                        (key) => key[1],
                    ),
                    ...constantLists(source),
                ]),
            ],
        ]),
    );
}
