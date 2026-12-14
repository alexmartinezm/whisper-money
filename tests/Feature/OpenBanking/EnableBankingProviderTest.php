<?php

use App\Enums\BankingProvider;
use App\Exceptions\Banking\BankingRequestException;
use App\Exceptions\Banking\EnableBankingAppAuthenticationException;
use App\Exceptions\Banking\ExpiredBankingSessionException;
use App\Exceptions\Banking\InaccessibleBankAccountException;
use App\Exceptions\Banking\TransientBankingProviderException;
use App\Exceptions\Banking\WrongTransactionsPeriodException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

test('getTransactions wraps EnableBanking ASPSP errors as non-reportable transient errors', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'detail' => 'Unknown error',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', '2026-04-08', '2026-07-07');
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBe(400)
            ->and($e->providerCode)->toBe('ASPSP_ERROR')
            ->and($e->isBankConnectorFailure())->toBeTrue()
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getTransactions wraps connection failures as non-reportable transient errors', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::failedConnection(),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBeNull()
            ->and($e->providerCode)->toBeNull()
            ->and($e->getPrevious())->toBeInstanceOf(ConnectionException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getTransactions wraps an upstream 500 as a non-reportable transient error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 500,
            'message' => 'Internal server error',
        ], 500),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBe(500)
            ->and($e->isBankConnectorFailure())->toBeFalse()
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getBalances wraps an upstream 500 as a non-reportable transient error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances*' => Http::response([
            'code' => 500,
            'message' => 'Internal server error',
        ], 500),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBe(500)
            ->and($e->isBankConnectorFailure())->toBeFalse()
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getTransactions wraps an expired session 401 as a non-reportable expired session error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 401,
            'message' => 'Session is expired',
            'error' => 'EXPIRED_SESSION',
            'detail' => null,
        ], 401),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (ExpiredBankingSessionException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected expired banking session exception.');
});

test('getBalances wraps an expired session 401 as a non-reportable expired session error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 401,
            'message' => 'Session is expired',
            'error' => 'EXPIRED_SESSION',
            'detail' => null,
        ], 401),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (ExpiredBankingSessionException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected expired banking session exception.');
});

test('getTransactions wraps an inaccessible account 400 as a non-reportable error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 400,
            'message' => 'Account not found',
            'detail' => [
                'message' => 'Account not found',
                'error_name' => 'AccountNotAccessibleException',
            ],
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (InaccessibleBankAccountException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected inaccessible bank account exception.');
});

test('getBalances wraps an inaccessible account 400 as a non-reportable error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 400,
            'message' => 'Account not found',
            'detail' => [
                'message' => 'Account not found',
                'error_name' => 'AccountNotAccessibleException',
            ],
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (InaccessibleBankAccountException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected inaccessible bank account exception.');
});

test('getTransactions wraps a 422 wrong-period as a non-reportable error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 422,
            'message' => 'Wrong transactions period requested',
            'detail' => [
                'message' => 'Timestamp no en periodo de tiempo aceptable',
            ],
        ], 422),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', '2026-04-06', '2026-07-07');
    } catch (WrongTransactionsPeriodException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected wrong transactions period exception.');
});

test('getTransactions keeps unrelated 422 validation errors reportable', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 422,
            'message' => 'Invalid account identifier',
        ], 422),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getTransactions('ext-123', '2026-04-06', '2026-07-07'))
        ->toThrow(RequestException::class);
});

test('getTransactions reads an opaque bank connector failure on a year-wide window as a period refusal', function () {
    // Exactly what production answers for Renta 4, which sits behind Redsys:
    // the EXECUTION_DATE_INVALID that Redsys actually raised never reaches us,
    // so the width of the window we asked for is the only signal there is.
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'detail' => 'Unknown error',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getTransactions('ext-123', '2025-07-07', '2026-07-07', strategy: 'longest'))
        ->toThrow(WrongTransactionsPeriodException::class);
});

test('getTransactions keeps a bank connector failure on a 90-day window transient', function () {
    // The first rung of the narrowing ladder, and the bound on the retry above:
    // a 90-day window is not wider than 90 days, so the same body classifies as
    // an ordinary connector failure and the ladder stops after one extra call.
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'detail' => 'Unknown error',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getTransactions('ext-123', '2026-04-08', '2026-07-07'))
        ->toThrow(TransientBankingProviderException::class);
});

test('getBalances is unaffected by the wide-window rule', function () {
    // Only the transactions call carries a window, and Renta 4's balances have
    // been the one thing that works all along. Keep it that way.
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'detail' => 'Unknown error',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getBalances('ext-123'))
        ->toThrow(TransientBankingProviderException::class);
});

test('getTransactions keeps non-ASPSP client errors reportable', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 400,
            'message' => 'Invalid date range',
            'error' => 'VALIDATION_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getTransactions('ext-123', 'bad-date', now()->toDateString()))
        ->toThrow(RequestException::class);
});

test('getBalances wraps connection failures as non-reportable transient errors', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::failedConnection(),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBeNull()
            ->and($e->providerCode)->toBeNull()
            ->and($e->getPrevious())->toBeInstanceOf(ConnectionException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getBalances wraps EnableBanking ASPSP errors as non-reportable transient errors', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->statusCode)->toBe(400)
            ->and($e->providerCode)->toBe('ASPSP_ERROR')
            ->and($e->isBankConnectorFailure())->toBeTrue()
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getBalances keeps non-ASPSP client errors reportable', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 400,
            'message' => 'Invalid account',
            'error' => 'VALIDATION_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    expect(fn () => $provider->getBalances('ext-123'))
        ->toThrow(RequestException::class);
});

test('getTransactions treats a PSU-action-required 403 as transient rather than expiring the connection', function () {
    // Payload shape from PHP-LARAVEL-3J. Expiring a connection is a one-way
    // door, so a single one of these must leave it schedulable and self-healing.
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 403,
            'message' => 'Internal error.',
            'detail' => [
                'message' => 'Internal error.',
                'error_name' => 'PsuActionRequiredException',
            ],
        ], 403),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->statusCode)->toBe(403)
            ->and($e->providerCode)->toBe('PsuActionRequiredException')
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

test('getTransactions treats a closed session 401 as needing a reconnect', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 401,
            'message' => 'Session is closed',
            'error' => 'CLOSED_SESSION',
            'detail' => null,
        ], 401),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (ExpiredBankingSessionException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected expired banking session exception.');
});

test('getBalances treats a PSU-action-required 403 as transient rather than expiring the connection', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances' => Http::response([
            'code' => 403,
            'message' => 'Internal error.',
            'detail' => [
                'message' => 'Internal error.',
                'error_name' => 'PsuActionRequiredException',
            ],
        ], 403),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $provider->getBalances('ext-123');
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected transient banking provider exception.');
});

/**
 * Every Enable Banking call a sync makes, each answered by the faked endpoint
 * it hits. A refusal of our credentials must leave every one of them the same
 * way, or the one that leaks is the one the job blames on the user.
 */
dataset('enable banking sync calls', [
    'getTransactions' => ['accounts/ext-123/transactions*', 'transactions', fn ($provider) => $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString())],
    'getBalances' => ['accounts/ext-123/balances*', 'balances', fn ($provider) => $provider->getBalances('ext-123')],
    'getSession' => ['sessions/session-123', 'sessions', fn ($provider) => $provider->getSession('session-123')],
    'getAccount' => ['accounts/ext-123/details', 'details', fn ($provider) => $provider->getAccount('ext-123')],
]);

test('a 401 or 403 that names no session or bank reason is our credentials being rejected', function (string $path, string $operation, Closure $call, Closure $response, int $status) {
    // Only the documented session codes mean "reconnect", and only the PSU code
    // means the bank wants the user. Anything else is our app JWT or key: not
    // the user's to fix, and not a RequestException the job would blame on them.
    Http::fake(["api.enablebanking.com/{$path}" => $response()]);

    try {
        $call(enableBankingProviderForTest());
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf(EnableBankingAppAuthenticationException::class)
            ->not->toBeInstanceOf(RequestException::class)
            ->not->toBeInstanceOf(ShouldntReport::class)
            ->and($e->statusCode)->toBe($status)
            ->and($e->operation)->toBe($operation)
            ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);

        return;
    }

    test()->fail('Expected EnableBankingAppAuthenticationException.');
})->with('enable banking sync calls')->with([
    'a 401 with an unrecognised code' => [fn () => Http::response(['code' => 401, 'message' => 'Invalid token', 'error' => 'INVALID_TOKEN', 'detail' => null], 401), 401],
    'a 401 with a bare UNAUTHORIZED' => [fn () => Http::response(['error' => 'UNAUTHORIZED'], 401), 401],
    'a 401 with no body' => [fn () => Http::response('', 401), 401],
    'a 403 with no detail' => [fn () => Http::response(['code' => 403, 'message' => 'Forbidden', 'detail' => null], 403), 403],
    'a 403 whose detail is not an object' => [fn () => Http::response(['code' => 403, 'message' => 'Forbidden', 'detail' => 'Forbidden'], 403), 403],
]);

test('our credentials being rejected is logged as an error with the endpoint it came from', function () {
    Http::fake(['api.enablebanking.com/*' => Http::response(['error' => 'UNAUTHORIZED'], 401)]);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = [$event->level, $event->message, $event->context['path'] ?? null];
    });

    try {
        enableBankingProviderForTest()->getSession('session-secret');
    } catch (EnableBankingAppAuthenticationException) {
        // Expected
    }

    expect($logged)->toContain(['error', 'EnableBanking API error', '/sessions/{id}']);
});

test('the session refusals that are the user\'s stay request exceptions outside the account endpoints', function () {
    // getSession has no classification of its own: an expired session there is
    // read by the syncer as "the session is gone", so it must not be mistaken
    // for our credentials.
    Http::fake([
        'api.enablebanking.com/sessions/*' => Http::response(['code' => 401, 'error' => 'EXPIRED_SESSION'], 401),
    ]);

    expect(fn () => enableBankingProviderForTest()->getSession('session-123'))
        ->toThrow(RequestException::class);
});

test('a rate limit names the endpoint it came from', function (string $operation, string $path) {
    Http::fake([
        "api.enablebanking.com/accounts/ext-123/{$path}*" => Http::response([
            'code' => 429,
            'message' => 'Too many requests',
        ], 429),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $operation === 'balances'
            ? $provider->getBalances('ext-123')
            : $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (BankingRequestException $e) {
        // Still a RequestException, so the job's rate-limit handling is untouched.
        expect($e)->toBeInstanceOf(RequestException::class)
            ->and($e->operation)->toBe($operation)
            ->and($e->response->status())->toBe(429);

        return;
    }

    test()->fail('Expected a banking request exception naming the operation.');
})->with([
    ['balances', 'balances'],
    ['transactions', 'transactions'],
]);

test('a wrapped failure names the endpoint it came from', function (string $operation, string $path) {
    Http::fake([
        "api.enablebanking.com/accounts/ext-123/{$path}*" => Http::response([
            'code' => 400,
            'message' => 'Error interacting with ASPSP',
            'error' => 'ASPSP_ERROR',
        ], 400),
    ]);

    $provider = enableBankingProviderForTest();

    try {
        $operation === 'balances'
            ? $provider->getBalances('ext-123')
            : $provider->getTransactions('ext-123', now()->toDateString(), now()->toDateString());
    } catch (TransientBankingProviderException $e) {
        expect($e->operation)->toBe($operation);

        return;
    }

    test()->fail('Expected a transient banking provider exception naming the operation.');
})->with([
    ['balances', 'balances'],
    ['transactions', 'transactions'],
]);

test('the API error log keeps the endpoint shape but not the bank identifiers', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-secret-123/balances*' => Http::response([
            'code' => 429,
            'message' => 'Too many requests',
        ], 429),
    ]);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->context;
    });

    try {
        enableBankingProviderForTest()->getBalances('ext-secret-123');
    } catch (RequestException) {
        // Expected
    }

    $paths = array_column($logged, 'path');

    expect($paths)->toContain('/accounts/{id}/balances')
        ->and(json_encode($logged))->not->toContain('ext-secret-123');
});

test('a metered quota logs as a warning, an unexpected status as an error', function (int $status, string $level, string $notLevel) {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/balances*' => Http::response([
            'code' => $status,
            'message' => 'Nope',
        ], $status),
    ]);

    Log::spy();

    try {
        enableBankingProviderForTest()->getBalances('ext-123');
    } catch (Throwable) {
        // What it throws is the caller's business; this is about what it logs.
    }

    // Asserting the absence too, because the point of the change is that the
    // error-level entry stops being written - collecting levels and looking for
    // the one you want passes just as well when both are there.
    Log::shouldHaveReceived('log')->with($level, 'EnableBanking API error', Mockery::any())->once();
    Log::shouldNotHaveReceived('log', [$notLevel, 'EnableBanking API error', Mockery::any()]);
})->with([
    // A quota the bank meters, which the app answers with a backoff.
    [429, 'warning', 'error'],
    // Nothing recognises this one, so it stays an application error. Deliberately
    // not a 5xx: `isTransientServerError` and `WiseClient` both read a 5xx as
    // "not an app error", so pinning a level for it here would be taking a side
    // in a disagreement this change has no business settling.
    [404, 'error', 'warning'],
]);

test('a 422 the bank did not raise about the period stays an application error', function () {
    Http::fake([
        'api.enablebanking.com/accounts/ext-123/transactions*' => Http::response([
            'code' => 422,
            'message' => 'Validation error',
            'detail' => ['error_name' => 'ValidationError'],
        ], 422),
    ]);

    Log::spy();

    try {
        enableBankingProviderForTest()->getTransactions('ext-123', 'not-a-date', 'not-a-date');
    } catch (Throwable) {
        // What it throws is the caller's business; this is about the level.
    }

    // `isWrongPeriod` narrows 422 to the window the bank refused, so that a
    // genuine validation error still surfaces. Downgrading every 422 in the
    // logging closure was quietly defeating that.
    Log::shouldHaveReceived('log')->with('error', 'EnableBanking API error', Mockery::any())->once();
});

test('getInstitutions marks only the curated banks as beta, ignoring the provider flag', function () {
    Http::fake([
        'api.enablebanking.com/aspsps*' => Http::response([
            'aspsps' => [
                ['name' => 'MyInvestor Banco', 'country' => 'ES', 'beta' => false],
                ['name' => 'Openbank', 'country' => 'ES', 'beta' => true],
                ['name' => 'Trade Republic', 'country' => 'ES'],
                // Curated for FR only, so ES stays stable despite the provider flag.
                ['name' => 'American Express', 'country' => 'ES', 'beta' => true],
            ],
        ]),
    ]);

    $institutions = collect(enableBankingProviderForTest()->getInstitutions('ES'))
        ->keyBy('name');

    expect($institutions['MyInvestor Banco']['beta'])->toBeTrue()
        ->and($institutions['Trade Republic']['beta'])->toBeTrue()
        ->and($institutions['Openbank']['beta'])->toBeFalse()
        ->and($institutions['American Express']['beta'])->toBeFalse();
});

test('an empty session exchange describes both stages without writing an identifier down', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match ([$request->method(), parse_url($request->url(), PHP_URL_PATH)]) {
            ['POST', '/sessions'] => Http::response([
                'session_id' => 'session-secret-123',
                'accounts' => [],
                'aspsp' => ['name' => 'Trade Republic', 'country' => 'ES'],
                'access' => ['valid_until' => '2026-11-24T13:19:41Z'],
            ]),
            ['GET', '/sessions/session-secret-123'] => Http::response([
                'status' => 'AUTHORIZED',
                'accounts' => ['uid-secret-456'],
                'accounts_data' => [['uid' => 'uid-secret-456', 'identification_hash' => 'hash-secret-789']],
            ]),
            ['GET', '/accounts/uid-secret-456/details'] => Http::response([
                'uid' => 'uid-secret-456',
                'currency' => 'EUR',
                'account_id' => ['iban' => 'ES1234567890'],
            ]),
            default => Http::response([], 404),
        };
    });

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->context;
    });

    enableBankingProviderForTest()->createSession('authorization-code');

    $stages = array_column($logged, 'stage');

    expect($stages)->toBe(['exchange', 'lookup']);

    // The exchange saw a session with no accounts at all; the lookup saw the
    // uid it was hiding. Told apart, those are two different bugs.
    [$exchange, $lookup] = $logged;

    expect($exchange)->toMatchArray([
        'accounts_count' => 0,
        'accounts_data_count' => 0,
        'has_session_id' => true,
        'access_valid_until' => '2026-11-24T13:19:41Z',
        'aspsp_name' => 'Trade Republic',
    ]);

    expect($lookup)->toMatchArray([
        'session_status' => 'AUTHORIZED',
        'accounts_count' => 1,
        'accounts_entry_type' => 'string',
        'accounts_data_count' => 1,
        'accounts_data_keys' => ['uid', 'identification_hash'],
    ]);

    // These logs leave the building, so this is the assertion that matters.
    expect(json_encode($logged))
        ->not->toContain('session-secret-123')
        ->not->toContain('uid-secret-456')
        ->not->toContain('hash-secret-789')
        ->not->toContain('ES1234567890');
});

test('a session that hands back its own accounts is not described at all', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.enablebanking.com/sessions' => Http::response([
            'session_id' => 'session-123',
            'accounts' => [['uid' => 'account-123', 'currency' => 'EUR']],
        ]),
    ]);

    Log::spy();

    enableBankingProviderForTest()->createSession('authorization-code');

    // The happy path stays as quiet as it was before the diagnostic existed.
    Log::shouldNotHaveReceived('warning');
});

test('Trade Republic is beta in every country', function (string $country) {
    expect(BankingProvider::EnableBanking->isBetaBank('Trade Republic', $country))->toBeTrue();
})->with(['ES', 'LT', 'DE', 'FR', 'BE']);

test('startAuthorization upgrades the authorization url the provider hands back to https', function () {
    Http::fake([
        'api.enablebanking.com/auth' => Http::response([
            'url' => 'http://tilisy.enablebanking.com/ais/start?sessionid=auth-1',
            'authorization_id' => 'auth-1',
        ]),
    ]);

    $result = enableBankingProviderForTest()
        ->startAuthorization('CaixaBank', 'ES', 'https://example.com/callback', 'state-1');

    // Port 80 on that host never answers, so the browser navigation dies where
    // the user cannot see it. The HSTS header that would upgrade the scheme is
    // only served over HTTPS, so a browser reaching the host for the first time
    // has nothing cached to upgrade with.
    expect($result['url'])->toBe('https://tilisy.enablebanking.com/ais/start?sessionid=auth-1')
        ->and($result['authorization_id'])->toBe('auth-1');
});

test('startAuthorization leaves an https authorization url untouched', function () {
    Http::fake([
        'api.enablebanking.com/auth' => Http::response([
            // A query param carrying its own http:// url: a bare str_replace
            // would corrupt it, so the rewrite is anchored to the scheme.
            'url' => 'https://tilisy.enablebanking.com/ais/start?redirect=http://localhost/callback',
            'authorization_id' => 'auth-2',
        ]),
    ]);

    $result = enableBankingProviderForTest()
        ->startAuthorization('CaixaBank', 'ES', 'https://example.com/callback', 'state-2');

    expect($result['url'])->toBe('https://tilisy.enablebanking.com/ais/start?redirect=http://localhost/callback');
});

/**
 * The two calls a user sits and waits on while connecting a bank.
 */
dataset('enable banking interactive endpoints', [
    'getInstitutions' => ['aspsps*', 'institutions', fn ($provider) => $provider->getInstitutions('ES')],
    'startAuthorization' => ['auth', 'authorization', fn ($provider) => $provider->startAuthorization('CaixaBank', 'ES', 'https://example.com/callback', 'state-3')],
]);

test('a provider outage on the connect flow is wrapped as a non-reportable transient error', function (string $path, string $operation, Closure $call, Closure $response, string $previous, ?int $statusCode) {
    Http::fake(["api.enablebanking.com/{$path}" => $response()]);

    try {
        $call(enableBankingProviderForTest());
    } catch (TransientBankingProviderException $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getPrevious())->toBeInstanceOf($previous)
            ->and($e->provider)->toBe('enablebanking')
            ->and($e->operation)->toBe($operation)
            ->and($e->statusCode)->toBe($statusCode)
            ->and($e->isBankConnectorFailure())->toBeFalse();

        return;
    }

    test()->fail('Expected a TransientBankingProviderException.');
})->with('enable banking interactive endpoints')->with([
    'a timeout' => [fn () => Http::failedConnection(), ConnectionException::class, null],
    'a 5xx' => [fn () => Http::response(['message' => 'Internal error'], 502), RequestException::class, 502],
]);

test('a client error on the connect flow is left as a reportable request failure', function (string $path, string $operation, Closure $call) {
    Http::fake(["api.enablebanking.com/{$path}" => Http::response(['message' => 'Bad request'], 400)]);

    expect(fn () => $call(enableBankingProviderForTest()))->toThrow(RequestException::class);
})->with('enable banking interactive endpoints');

test('a refusal of our credentials on the connect flow is reported under the operation the outage carries', function (string $path, string $operation, Closure $call, int $status) {
    Http::fake(["api.enablebanking.com/{$path}" => Http::response(['error' => 'UNAUTHORIZED'], $status)]);

    try {
        $call(enableBankingProviderForTest());
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf(EnableBankingAppAuthenticationException::class)
            ->not->toBeInstanceOf(TransientBankingProviderException::class)
            ->not->toBeInstanceOf(ShouldntReport::class)
            ->and($e->statusCode)->toBe($status)
            ->and($e->operation)->toBe($operation);

        return;
    }

    test()->fail('Expected EnableBankingAppAuthenticationException.');
})->with('enable banking interactive endpoints')->with([
    'a 401' => [401],
    'a 403' => [403],
]);
