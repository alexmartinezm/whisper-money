import { describe, expect, it, vi } from 'vitest';
import {
    NOT_AN_ERROR_MESSAGE,
    toWidgetRuntimeError,
} from './widget-error-boundary';

describe('toWidgetRuntimeError', () => {
    it('reports an error with its message and stack', () => {
        for (const error of [
            new TypeError('x is not a function'),
            new Error('x is not a function'),
            new RangeError('x is not a function'),
        ]) {
            const report = toWidgetRuntimeError('render', error, 'at W');

            expect(report).toMatchObject({
                phase: 'render',
                message: 'x is not a function',
                componentStack: 'at W',
            });
            expect(report.stack).toContain('x is not a function');
        }
    });

    it('reports the message of an error of a class of its own, and its stack only as data', () => {
        class WidgetFailure extends TypeError {}

        const error = new WidgetFailure('x is not a function');

        expect(toWidgetRuntimeError('render', error)).toMatchObject({
            message: 'x is not a function',
            stack: null,
        });

        Object.defineProperty(error, 'stack', { value: 'at W' });

        expect(toWidgetRuntimeError('render', error).stack).toBe('at W');
    });

    it('reads the stack only when nothing of the widget can run while it is written', () => {
        const called = vi.fn(() => 'text');
        const text = { toString: called, valueOf: called };

        class WidgetFailure extends Error {
            override get message(): string {
                return called();
            }
        }

        const errors: [string, Error][] = [
            [
                'a message getter',
                Object.defineProperty(new Error('a'), 'message', {
                    get: called,
                }),
            ],
            [
                'a name getter',
                Object.defineProperty(new TypeError('b'), 'name', {
                    get: called,
                }),
            ],
            [
                'a message of its own kind',
                Object.assign(new Error('c'), { message: text }),
            ],
            [
                'a name of its own kind',
                Object.assign(new Error('d'), { name: text }),
            ],
            ['a message getter of its class', new WidgetFailure()],
            [
                'a name of its own kind on an error of its class',
                Object.assign(new WidgetFailure(), { name: text }),
            ],
        ];

        for (const [label, error] of errors) {
            expect(toWidgetRuntimeError('render', error).stack, label).toBe(
                null,
            );
        }

        expect(called).not.toHaveBeenCalled();

        const named = Object.assign(new TypeError('e'), { name: 'Broken' });

        expect(toWidgetRuntimeError('render', named).stack).toContain(
            'Broken: e',
        );
    });

    it('reports a thrown primitive as its text', () => {
        expect(toWidgetRuntimeError('render', 'broken').message).toBe('broken');
        expect(toWidgetRuntimeError('render', 42).message).toBe('42');
        expect(toWidgetRuntimeError('render', undefined).message).toBe(
            NOT_AN_ERROR_MESSAGE,
        );
    });

    it('reads what was thrown without calling anything on it', () => {
        const called = vi.fn(() => 'text');
        const thrown = Object.defineProperty(
            { toString: called, valueOf: called, stack: 'x' },
            'message',
            { get: called },
        );
        const error = Object.defineProperty(new Error('kept'), 'stack', {
            get: called,
        });

        Object.defineProperty(error, 'message', { get: called });

        expect(toWidgetRuntimeError('render', thrown)).toEqual({
            phase: 'render',
            message: NOT_AN_ERROR_MESSAGE,
            stack: null,
            componentStack: null,
        });
        expect(toWidgetRuntimeError('render', error)).toMatchObject({
            message: '',
            stack: null,
        });
        expect(toWidgetRuntimeError('render', called).message).toBe(
            NOT_AN_ERROR_MESSAGE,
        );
        expect(called).not.toHaveBeenCalled();
    });

    it('cuts long text', () => {
        const report = toWidgetRuntimeError(
            'load',
            'x'.repeat(5000),
            'y'.repeat(9000),
        );

        expect(report.message).toHaveLength(2000);
        expect(report.componentStack).toHaveLength(8000);
    });
});
