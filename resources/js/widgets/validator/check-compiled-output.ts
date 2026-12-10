import ts from 'typescript';
import { parseImportPrelude } from '../import-prelude';
import {
    isForbiddenObjectKey,
    isForbiddenPropertyName,
    WIDGET_EXTERNALS,
} from './allowlist';

export interface CompiledOutputProblem {
    code: string;
    message: string;
}

const EXTERNALS: ReadonlySet<string> = new Set(WIDGET_EXTERNALS);

/**
 * Check the JavaScript `Bun.build` produced, so what was validated is what
 * runs: it may only import the allowed externals, by name, in static imports at
 * the top of the module (the loader rewrites exactly those), and it must have a
 * default export. Returns the problems found; an empty list means it is fine.
 */
export function checkCompiledOutput(js: string): CompiledOutputProblem[] {
    const sourceFile = ts.createSourceFile(
        '/widget.js',
        js,
        ts.ScriptTarget.ESNext,
        true,
        ts.ScriptKind.JS,
    );
    const problems: CompiledOutputProblem[] = [];

    if (!parsesCleanly(sourceFile)) {
        return [
            {
                code: 'output-syntax',
                message:
                    'The compiled widget is not JavaScript the checker can read.',
            },
        ];
    }

    let seenCode = false;
    let hasDefaultExport = false;

    for (const statement of sourceFile.statements) {
        if (ts.isImportDeclaration(statement)) {
            problems.push(...checkImport(statement, seenCode));

            continue;
        }

        seenCode = true;

        if (ts.isExportDeclaration(statement)) {
            if (statement.moduleSpecifier) {
                problems.push({
                    code: 'output-import',
                    message:
                        'The compiled widget re-exports from another module.',
                });
            }

            hasDefaultExport ||= exportsDefault(statement);
        } else if (
            ts.isExportAssignment(statement) &&
            !statement.isExportEquals
        ) {
            hasDefaultExport = true;
        }
    }

    problems.push(...findRuntimeImports(sourceFile));
    problems.push(...findForbiddenNames(sourceFile));
    problems.push(...checkLinkable(js, sourceFile));

    if (!hasDefaultExport) {
        problems.push({
            code: 'output-export',
            message: 'The compiled widget has no default export.',
        });
    }

    return problems;
}

/**
 * Whether the parser read the module without an error: only a module read
 * whole is checked. `parseDiagnostics` is the parser's own list; when a
 * TypeScript version no longer has it, nothing is taken as readable.
 */
function parsesCleanly(sourceFile: ts.SourceFile): boolean {
    const diagnostics = (
        sourceFile as { parseDiagnostics?: readonly ts.Diagnostic[] }
    ).parseDiagnostics;

    return Array.isArray(diagnostics) && diagnostics.length === 0;
}

function checkImport(
    statement: ts.ImportDeclaration,
    seenCode: boolean,
): CompiledOutputProblem[] {
    const specifier = (statement.moduleSpecifier as ts.StringLiteral).text;
    const bindings = statement.importClause?.namedBindings;

    if (!EXTERNALS.has(specifier)) {
        return [
            {
                code: 'output-import',
                message: `The compiled widget imports "${specifier}", which is not an allowed external.`,
            },
        ];
    }

    if (
        seenCode ||
        statement.attributes ||
        statement.importClause?.name ||
        !bindings ||
        !ts.isNamedImports(bindings)
    ) {
        return [
            {
                code: 'output-import',
                message: `The compiled widget imports "${specifier}" in a form the loader does not support (only named imports at the top).`,
            },
        ];
    }

    return [];
}

/**
 * The loader reads imports with parseImportPrelude, not a parser: every import
 * the AST sees must be one it reads too, or the loader would leave it bare.
 */
function checkLinkable(
    js: string,
    sourceFile: ts.SourceFile,
): CompiledOutputProblem[] {
    const parsed = sourceFile.statements
        .filter(ts.isImportDeclaration)
        .map(
            (statement) => (statement.moduleSpecifier as ts.StringLiteral).text,
        );
    const linked = parseImportPrelude(js).imports.map(
        (prelude) => prelude.specifier,
    );

    return parsed.join('\n') === linked.join('\n')
        ? []
        : [
              {
                  code: 'output-import',
                  message:
                      'The compiled widget imports in a form the loader cannot link.',
              },
          ];
}

function exportsDefault(statement: ts.ExportDeclaration): boolean {
    const clause = statement.exportClause;

    return (
        clause !== undefined &&
        ts.isNamedExports(clause) &&
        clause.elements.some((element) => element.name.text === 'default')
    );
}

/** `import()`, `import.<name>()` and `require()` anywhere in the output. */
function findRuntimeImports(
    sourceFile: ts.SourceFile,
): CompiledOutputProblem[] {
    const problems: CompiledOutputProblem[] = [];
    const visit = (node: ts.Node): void => {
        if (
            ts.isCallExpression(node) &&
            (node.expression.kind === ts.SyntaxKind.ImportKeyword ||
                (ts.isMetaProperty(node.expression) &&
                    node.expression.keywordToken ===
                        ts.SyntaxKind.ImportKeyword) ||
                (ts.isIdentifier(node.expression) &&
                    node.expression.text === 'require'))
        ) {
            problems.push({
                code: 'output-import',
                message: 'The compiled widget loads a module at runtime.',
            });
        }

        ts.forEachChild(node, visit);
    };

    visit(sourceFile);

    return problems;
}

/**
 * The property names the validator refuses, read anywhere in the output: a
 * member, a literal bracket key, a destructured key, or a key an object
 * literal sets. The compiler renames variables, never property names, so the
 * names the source used are still there.
 */
function findForbiddenNames(
    sourceFile: ts.SourceFile,
): CompiledOutputProblem[] {
    const found = new Set<string>();
    const visit = (node: ts.Node): void => {
        const read = readNameOf(node);
        const key = objectKeyOf(node);

        if (read !== null && isForbiddenPropertyName(read)) {
            found.add(read);
        }

        if (key !== null && isForbiddenKeyOf(node, key)) {
            found.add(key);
        }

        ts.forEachChild(node, visit);
    };

    visit(sourceFile);

    return [...found].map((name) => ({
        code: 'output-property',
        message: `The compiled widget uses the property name "${name}".`,
    }));
}

/** The property name `node` reads, when it is a literal one. */
function readNameOf(node: ts.Node): string | null {
    if (ts.isPropertyAccessExpression(node)) {
        return node.name.text;
    }

    if (ts.isElementAccessExpression(node)) {
        return literalNameOf(node.argumentExpression);
    }

    if (ts.isBindingElement(node) && ts.isObjectBindingPattern(node.parent)) {
        return nameText(node.propertyName ?? node.name);
    }

    return null;
}

/**
 * A key of an object literal the module writes to is a name it reads, under
 * the read rule; a key of one it builds follows the object-key rule.
 */
function isForbiddenKeyOf(entry: ts.Node, key: string): boolean {
    return isAssignmentPattern(entry.parent)
        ? isForbiddenPropertyName(key)
        : isForbiddenObjectKey(key);
}

/** The key an object literal entry sets, when it is a literal one. */
function objectKeyOf(node: ts.Node): string | null {
    if (
        !ts.isPropertyAssignment(node) &&
        !ts.isShorthandPropertyAssignment(node) &&
        !ts.isMethodDeclaration(node) &&
        !ts.isGetAccessorDeclaration(node) &&
        !ts.isSetAccessorDeclaration(node)
    ) {
        return null;
    }

    if (!ts.isObjectLiteralExpression(node.parent)) {
        return null;
    }

    return nameText(node.name);
}

/**
 * Whether an object literal is written to rather than built: the target of
 * `=` or of a for-in/for-of head, directly or nested in another target. Its
 * keys are then names it reads.
 */
function isAssignmentPattern(node: ts.Node): boolean {
    let current = node;

    if (!ts.isObjectLiteralExpression(current)) {
        return false;
    }

    for (;;) {
        const parent = current.parent;

        if (
            ts.isParenthesizedExpression(parent) ||
            ts.isArrayLiteralExpression(parent) ||
            ts.isSpreadElement(parent)
        ) {
            current = parent;
        } else if (
            (ts.isPropertyAssignment(parent) &&
                parent.initializer === current) ||
            (ts.isSpreadAssignment(parent) && parent.expression === current)
        ) {
            current = parent.parent;
        } else if (
            ts.isBinaryExpression(parent) &&
            parent.operatorToken.kind === ts.SyntaxKind.EqualsToken &&
            parent.left === current
        ) {
            return true;
        } else if (
            ts.isBinaryExpression(parent) &&
            parent.operatorToken.kind === ts.SyntaxKind.EqualsToken &&
            parent.right === current
        ) {
            // A default inside a pattern (`{ a: x = {} } = y`) is built.
            return false;
        } else {
            return (
                (ts.isForOfStatement(parent) || ts.isForInStatement(parent)) &&
                parent.initializer === current
            );
        }
    }
}

/** The text of a literal name or key, computed (`["a"]`) or not. */
function nameText(name: ts.Node): string | null {
    if (ts.isComputedPropertyName(name)) {
        return literalNameOf(name.expression);
    }

    return ts.isIdentifier(name) ||
        ts.isStringLiteralLike(name) ||
        ts.isNumericLiteral(name)
        ? name.text
        : null;
}

function literalNameOf(expression: ts.Expression): string | null {
    return ts.isStringLiteralLike(expression) ? expression.text : null;
}
