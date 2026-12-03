import { describe, expect, it, vi } from 'vitest';
import {
    NOT_AN_ERROR_MESSAGE,
    toWidgetRuntimeError,
} from './widget-error-boundary';

describe('toWidgetRuntimeError', () => {
    it('reports an error with its message and stack', () => {
        class WidgetFailure extends TypeError {}

        const error = new WidgetFailure('x is not a function');
        const report = toWidgetRuntimeError('render', error, 'at W');

        expect(report).toMatchObject({
            phase: 'render',
            message: 'x is not a function',
            componentStack: 'at W',
        });
        expect(report.stack).toContain('x is not a function');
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
