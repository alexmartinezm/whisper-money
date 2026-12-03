import {
    type BrokerAccountRole,
    type BrokerFileKind,
} from '@/lib/broker-imports/types';
import { shouldReportImportError } from '@/lib/full-import-telemetry';
import { isLeavingPage } from '@/lib/leave-page';
import * as Sentry from '@sentry/react';

/**
 * What a broker import tells Sentry when it fails: the error, tags, the HTTP
 * status and a few counts, booleans and the account's type. Never a cell of
 * the file, its name, an account's name or any amount (no balance, no
 * invested sum, no value). Nothing goes to PostHog.
 */

/** Where a broker import that threw was: reading the file, making an account, or the rest. */
export type BrokerImportStage = 'read' | 'accounts' | 'run';

/** The stage an error was thrown at, when the code that threw said so. */
const stages = new WeakMap<object, BrokerImportStage>();

/** Marks an error as thrown at `stage`, for {@link brokerErrorStage}. */
export function atBrokerStage<T>(error: T, stage: BrokerImportStage): T {
    if (typeof error === 'object' && error !== null) {
        stages.set(error, stage);
    }

    return error;
}

/** The stage an error was marked with, else `fallback`. */
export function brokerErrorStage(
    error: unknown,
    fallback: BrokerImportStage,
): BrokerImportStage {
    return (
        (typeof error === 'object' && error !== null && stages.get(error)) ||
        fallback
    );
}

/** The HTTP status a failed request carries, 0 when it never got an answer. */
function responseStatus(error: unknown): number {
    const status = (error as { response?: { status?: unknown } } | null)
        ?.response?.status;

    return typeof status === 'number' ? status : 0;
}

/**
 * The error as Sentry gets it. A failed request's error holds the request
 * it sent (`config.data`: the balances, or a row's description and amount)
 * and the response: only its name, message and stack go, so no Sentry
 * setting that serialises an error's fields can ever send them.
 */
function withoutRequest(error: unknown): unknown {
    const carriesRequest =
        error instanceof Error &&
        ('config' in error || 'request' in error || 'response' in error);

    if (!carriesRequest) {
        return error;
    }

    const reported = new Error(error.message);
    reported.name = error.name;
    reported.stack = error.stack;

    return reported;
}

/** An error to Sentry, tagged as the broker import's, with its HTTP status. */
function captureBrokerError(
    error: unknown,
    tags: { kind: BrokerFileKind; stage: string; role?: BrokerAccountRole },
    extra: Record<string, unknown> = {},
): void {
    Sentry.captureException(withoutRequest(error), {
        tags: { feature: 'broker_import', ...tags },
        extra: { status: responseStatus(error), ...extra },
    });
}

/**
 * An import that threw, to Sentry when somebody should look at it: a
 * refusal (4xx) the user is told about is not. At the `read` stage it failed
 * reading a file it had recognised.
 */
export function reportBrokerImportFailed(
    error: unknown,
    kind: BrokerFileKind,
    stage: BrokerImportStage,
): void {
    if (shouldReportImportError(error)) {
        captureBrokerError(error, { kind, stage });
    }
}

/**
 * A daily balance series the server did not take. Reported even when it was
 * refused (4xx): the import planned it, so a refusal is a bug of ours, and
 * the user is only told that some balances are missing.
 */
export function reportBrokerBalancesFailed(
    error: unknown,
    kind: BrokerFileKind,
    details: {
        role: BrokerAccountRole;
        accountType: string;
        connected: boolean;
        balances: number;
    },
): void {
    if (isLeavingPage()) {
        return;
    }

    captureBrokerError(
        error,
        { kind, stage: 'balances', role: details.role },
        {
            account_type: details.accountType,
            connected: details.connected,
            balances: details.balances,
        },
    );
}
