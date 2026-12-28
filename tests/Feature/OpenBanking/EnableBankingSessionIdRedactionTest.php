<?php

use App\Contracts\BankingProviderInterface;
use App\Exceptions\Banking\EnableBankingAppAuthenticationException;
use App\Models\BankingConnection;
use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * An Enable Banking session id is a credential. It travels in the URL, which
 * cURL's error messages name, and the provider may echo it in an error body.
 */

const SECRET_SESSION_ID = '5f0c1a52-7c1e-4b57-9d0a-3a9e64d1c0de';

beforeEach(function () {
    config([
        'services.enablebanking.app_id' => 'test-app-id',
        'services.enablebanking.private_key_path' => '/tmp/fake-key.pem',
        'services.enablebanking.redirect_url' => 'https://example.com/callback',
    ]);

    app()->instance(BankingProviderInterface::class, enableBankingProviderForTest());
});

afterEach(fn () => ini_restore('zend.exception_ignore_args'));

function connectionWithSecretSession(): BankingConnection
{
    return BankingConnection::factory()->create([
        'user_id' => User::factory()->onboarded()->create()->id,
        'session_id' => SECRET_SESSION_ID,
    ]);
}

/**
 * @return ArrayObject<int, MessageLogged>
 */
function captureLogs(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $event) => $logged->append($event));

    return $logged;
}

/**
 * @param  ArrayObject<int, MessageLogged>  $logged
 */
function assertLoggedWithoutSessionId(ArrayObject $logged, BankingConnection $connection, string $message): void
{
    $lines = collect($logged->getArrayCopy());

    expect($lines->contains(fn (MessageLogged $line): bool => $line->message === $message
        && ($line->context['connection_id'] ?? null) === $connection->id))->toBeTrue();

    $lines->each(fn (MessageLogged $line) => expect($line->message.' '.print_r($line->context, true))
        ->not->toContain(SECRET_SESSION_ID));
}

/**
 * @return array<string, string>
 */
function headersNamingTheSession(): array
{
    return [
        'Location' => 'https://api.enablebanking.com/sessions/'.SECRET_SESSION_ID,
        'Set-Cookie' => 'session='.SECRET_SESSION_ID.'; Path=/',
        'X-Session-'.SECRET_SESSION_ID => 'closed',
        'X-Request-Id' => 'request-1',
    ];
}

/**
 * @param  array<string, mixed>  $body
 */
function responseNamingTheSession(array $body, int $status): PromiseInterface
{
    return Create::promiseFor(new PsrResponse(
        $status,
        headersNamingTheSession(),
        json_encode($body),
        reason: 'Session '.SECRET_SESSION_ID.' failed',
    ));
}

/**
 * A faked response has no handler stats; cURL's name the URL.
 */
function simulateCurlTransferStats(): void
{
    Http::globalOptions(['on_stats' => fn (TransferStats $stats): TransferStats => new TransferStats(
        $stats->getRequest(),
        $stats->getResponse(),
        0.1,
        null,
        ['url' => (string) $stats->getEffectiveUri()],
    )]);
}

dataset('failures that name the session', [
    'a connection failure' => [
        fn () => fn (Request $request) => throw new ConnectException(
            "cURL error 28: Operation timed out after 20001 milliseconds for {$request->url()}",
            new PsrRequest($request->method(), $request->url()),
        ),
        ConnectionException::class,
    ],
    'a 500' => [
        fn () => responseNamingTheSession(['code' => 500, 'message' => 'Session '.SECRET_SESSION_ID.' failed'], 500),
        RequestException::class,
    ],
    'an expired session' => [
        fn () => responseNamingTheSession(['error' => 'EXPIRED_SESSION', 'message' => 'Session '.SECRET_SESSION_ID.' expired'], 401),
        RequestException::class,
    ],
    'our credentials refused' => [
        fn () => responseNamingTheSession(['error' => 'UNAUTHORIZED', 'message' => 'No access to '.SECRET_SESSION_ID], 401),
        EnableBankingAppAuthenticationException::class,
    ],
]);

test('a session that fails to be revoked stays out of the logs', function (Closure $failure) {
    $connection = connectionWithSecretSession();
    Http::fake(['api.enablebanking.com/sessions/*' => $failure()]);
    $logged = captureLogs();

    $this->actingAs($connection->user)
        ->delete("/settings/connections/{$connection->id}", ['delete_accounts' => false, 'confirmation' => null])
        ->assertRedirect(route('settings.connections.index'));

    expect($connection->refresh()->trashed())->toBeTrue();
    assertLoggedWithoutSessionId($logged, $connection, 'Failed to revoke EnableBanking session');
})->with('failures that name the session');

test('a session that fails to be read stays out of the logs', function (Closure $failure) {
    $connection = connectionWithSecretSession();
    Http::fake(['api.enablebanking.com/sessions/*' => $failure()]);
    $logged = captureLogs();

    $this->actingAs($connection->user)
        ->get(route('open-banking.connection-accounts.index', ['connection' => $connection, 'refresh' => 1]))
        ->assertOk();

    assertLoggedWithoutSessionId($logged, $connection, 'Failed to refresh EnableBanking session accounts');
})->with('failures that name the session');

test('the exception of a failed session call keeps its class and never names the session', function (Closure $failure, string $class, string $method) {
    ini_set('zend.exception_ignore_args', '0');
    simulateCurlTransferStats();
    Http::fake(['api.enablebanking.com/sessions/*' => $failure()]);

    try {
        enableBankingProviderForTest()->{$method}(SECRET_SESSION_ID);
    } catch (Throwable $e) {
        expect($e::class)->toBe($class);

        for ($link = $e; $link !== null; $link = $link->getPrevious()) {
            expect($link->getMessage())->not->toContain(SECRET_SESSION_ID);

            if ($link instanceof RequestException) {
                expect($link->response->reason())->not->toContain(SECRET_SESSION_ID)
                    ->and($link->response->body())->not->toContain(SECRET_SESSION_ID)
                    ->and(print_r($link->response->handlerStats(), true))->not->toContain(SECRET_SESSION_ID)
                    ->and((string) $link->response->effectiveUri())->not->toContain(SECRET_SESSION_ID)
                    ->and(print_r($link->response->headers(), true))->not->toContain(SECRET_SESSION_ID)
                    ->and(print_r($link->response, true))->not->toContain(SECRET_SESSION_ID);
            }

            // Sentry sends the arguments of every frame. Above the provider's
            // own call the frames are this test's, which hold the id by design.
            foreach ($link->getTrace() as $frame) {
                expect(print_r(array_filter($frame['args'] ?? [], is_scalar(...)), true))->not->toContain(SECRET_SESSION_ID);

                if (($frame['file'] ?? null) === __FILE__) {
                    break;
                }
            }
        }

        return;
    }

    test()->fail("Expected {$class}.");
})->with('failures that name the session')->with(['getSession', 'revokeSession']);

test('a failed session call keeps the status, the headers and the body without the session', function () {
    simulateCurlTransferStats();
    Http::fake(['api.enablebanking.com/sessions/*' => responseNamingTheSession(
        ['error' => 'EXPIRED_SESSION', 'message' => 'Session '.SECRET_SESSION_ID.' expired'],
        401,
    )]);

    expect(fn () => enableBankingProviderForTest()->getSession(SECRET_SESSION_ID))
        ->toThrow(function (RequestException $e) {
            expect($e->response->status())->toBe(401)
                ->and($e->response->reason())->toBe('Unauthorized')
                ->and($e->response->json())->toBe(['error' => 'EXPIRED_SESSION', 'message' => 'Session {id} expired'])
                ->and($e->response->header('X-Request-Id'))->toBe('request-1')
                ->and($e->response->header('Location'))->toBe('https://api.enablebanking.com/sessions/{id}');
        });
});

test('a session that is read is returned as the provider sent it', function () {
    $session = ['session_id' => SECRET_SESSION_ID, 'status' => 'AUTHORIZED', 'accounts' => ['uid-1']];
    Http::fake(['api.enablebanking.com/sessions/'.SECRET_SESSION_ID => Http::response($session)]);

    expect(enableBankingProviderForTest()->getSession(SECRET_SESSION_ID))->toBe($session);
});
