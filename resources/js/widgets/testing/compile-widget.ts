import { execFile } from 'node:child_process';
import path from 'node:path';
import { promisify } from 'node:util';

/** Test-only: the repository root, where the compiler script runs. */
export const REPOSITORY_ROOT = path.resolve(__dirname, '../../../..');

interface CompileResult {
    ok: boolean;
    js: string | null;
    errors: { message: string }[];
}

/**
 * Test-only: validate and compile a widget through the real script, the way
 * the PHP service does. Throws with the validator's messages when it refuses.
 */
export async function compileWidget(source: string): Promise<string> {
    const child = promisify(execFile)(
        'bun',
        ['scripts/widgets/compile-widget.ts'],
        { cwd: REPOSITORY_ROOT },
    );

    child.child.stdin?.end(JSON.stringify({ source }));

    const result = JSON.parse((await child).stdout) as CompileResult;

    if (!result.ok || result.js === null) {
        throw new Error(result.errors.map((error) => error.message).join('\n'));
    }

    return result.js;
}
