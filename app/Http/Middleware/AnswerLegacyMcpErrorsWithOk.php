<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\MetaKey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers a JSON-RPC error with HTTP 200 to a client that opened with
 * `initialize`, as the MCP endpoints did until laravel/mcp 1.x.
 *
 * The package's transport now gives an error reply the status of its code
 * (404 for an unknown method, 500 for an internal error, 400 for the rest),
 * which is what the 2026-07-28 revision of the protocol asks for. A client on
 * an earlier revision was always answered 200, and its SDK reads anything
 * else as a failed request rather than the JSON-RPC error in the body: a call
 * to a tool whose flag went off would reach the model as a transport failure
 * instead of "Tool [x] not found". A request on the 2026-07-28 revision, which
 * names its protocol version in `_meta`, keeps the package's statuses.
 *
 * It goes last on the route, so it only ever sees the transport's own answer:
 * what the middleware around it refuse (a header, an origin, a token, the rate
 * limit) keeps its status.
 */
class AnswerLegacyMcpErrorsWithOk
{
    private const array ERROR_STATUSES = [400, 404, 500];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($response->getStatusCode(), self::ERROR_STATUSES, true)
            && $this->isJsonRpcError($response)
            && ! $this->namesItsProtocolVersion($request)) {
            $response->setStatusCode(200);
        }

        return $response;
    }

    private function isJsonRpcError(Response $response): bool
    {
        $reply = json_decode((string) $response->getContent(), true);

        return is_array($reply) && ($reply['jsonrpc'] ?? null) === '2.0' && is_array($reply['error'] ?? null);
    }

    /**
     * The package's own test of a 2026-07-28 request (JsonRpcRequest::isLegacy()).
     */
    private function namesItsProtocolVersion(Request $request): bool
    {
        $meta = data_get(json_decode($request->getContent(), true), 'params._meta');

        return is_array($meta)
            && (array_key_exists(MetaKey::PROTOCOL_VERSION->value, $meta) || array_key_exists(MetaKey::CLIENT_CAPABILITIES->value, $meta));
    }
}
