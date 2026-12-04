<?php

use App\Features\CustomDashboards;
use App\Features\Forecast;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\ListSpaces;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

use function Pest\Laravel\postJson;
use function Pest\Laravel\withHeaders;

$rpc = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

it('rejects the MCP endpoint without a token', function () use ($rpc) {
    postJson('/mcp', $rpc)->assertUnauthorized();
});

it('rejects a token without the mcp:read ability', function () use ($rpc) {
    $user = User::factory()->create();
    $plain = $user->createToken('not-mcp', ['other'])->plainTextToken;

    withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', $rpc)
        ->assertForbidden();
});

it('rejects an API token, whatever its abilities', function (array $abilities) use ($rpc) {
    $user = User::factory()->create();
    $plain = $user->createToken('api', $abilities)->plainTextToken;

    withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', $rpc)
        ->assertForbidden();
})->with([
    'read' => [['api:read']],
    'read & write' => [['api:read', 'api:write']],
]);

it('keeps accepting a legacy id|secret MCP token', function () use ($rpc) {
    $secret = Str::random(40);
    $legacy = User::factory()->create()->tokens()->create([
        'name' => 'Legacy',
        'token' => hash('sha256', $secret),
        'abilities' => ['mcp:read'],
    ]);

    withHeaders(['Authorization' => "Bearer {$legacy->id}|{$secret}"])
        ->postJson('/mcp', $rpc)
        ->assertOk();
});

it('accepts a token carrying the mcp:read ability', function () use ($rpc) {
    $user = User::factory()->create();
    $plain = $user->createToken('mcp', ['mcp:read'])->plainTextToken;

    // Auth + ability middleware pass, so the request reaches the MCP transport
    // (which answers the JSON-RPC envelope) rather than being rejected.
    withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', $rpc)
        ->assertOk();
});

it('serves the whole tool catalogue on one page', function () use ($rpc) {
    // A client that does not follow nextCursor must still see every tool, so
    // the page size has to stay ahead of the catalogue as it grows. The flags
    // add the custom dashboard tools and get_forecast, so with them on every
    // tool is served.
    $user = User::factory()->create();
    Feature::for($user)->activate(CustomDashboards::class);
    Feature::for($user)->activate(Forecast::class);
    $plain = $user->createToken('mcp', ['mcp:read'])->plainTextToken;

    $result = withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', $rpc)
        ->assertOk()
        ->json('result');

    $registered = (new ReflectionClass(WhisperMoneyServer::class))
        ->getDefaultProperties()['tools'];

    expect($result['nextCursor'] ?? null)->toBeNull()
        ->and($result['tools'])->toHaveCount(count($registered));
});

/**
 * Every tool the server publishes over the wire, as the client sees it.
 *
 * tools/list is paginated, so walk the cursor rather than assuming the tool
 * under test happens to land on the first page — adding any tool ahead of it
 * used to break this.
 *
 * @return array<int, array<string, mixed>>
 */
function publishedMcpToolCatalogue(User $user): array
{
    $plain = $user->createToken('mcp', ['mcp:read'])->plainTextToken;
    $tools = [];
    $cursor = null;

    do {
        $result = withHeaders(['Authorization' => "Bearer {$plain}"])
            ->postJson('/mcp', array_filter([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => $cursor === null ? null : ['cursor' => $cursor],
            ]))
            ->assertOk()
            ->json('result');

        $tools = array_merge($tools, $result['tools'] ?? []);
        $cursor = $result['nextCursor'] ?? null;
    } while ($cursor !== null);

    return $tools;
}

it('lists the transaction split write tool with its required schema', function () {
    $tools = publishedMcpToolCatalogue(User::factory()->create());

    $splitTool = collect($tools)->firstWhere('name', 'split_transaction');

    expect($splitTool)->not->toBeNull()
        ->and($splitTool['inputSchema']['required'])->toContain('transaction_id', 'splits')
        ->and($splitTool['inputSchema']['properties']['splits']['type'])->toBe('array')
        ->and($splitTool['annotations']['destructiveHint'] ?? null)->toBeTrue();
});

it('publishes the clearable arguments as nullable in the schema', function (string $tool, string $argument) {
    // Saying "or null to clear" in a description is not enough: a client that
    // validates against the published schema refuses to send the documented
    // call unless the type itself admits null.
    $tools = publishedMcpToolCatalogue(User::factory()->create());

    $property = collect($tools)->firstWhere('name', $tool)['inputSchema']['properties'][$argument] ?? null;

    expect($property)->not->toBeNull()
        ->and($property['type'])->toBe(['string', 'null']);
})->with([
    ['categorize_transaction', 'category_id'],
    ['update_transaction', 'category_id'],
    ['update_transaction', 'notes'],
    ['update_transaction', 'creditor_name'],
    ['update_transaction', 'debtor_name'],
    ['update_category', 'parent_id'],
    ['update_automation_rule', 'action_category_id'],
    ['update_automation_rule', 'action_note'],
    ['update_savings_goal', 'target_date'],
]);

it('keeps a nullable argument required when the call must carry it', function () {
    // category_id is both: the key has to be present (absent means "no change
    // requested"), and null is the documented way to remove the category.
    $tools = publishedMcpToolCatalogue(User::factory()->create());

    $schema = collect($tools)->firstWhere('name', 'categorize_transaction')['inputSchema'];

    expect($schema['required'])->toContain('transaction_id', 'category_id');
});

it('restricts the automation rule origin filter to the origins that exist', function () {
    $tools = publishedMcpToolCatalogue(User::factory()->create());

    $origin = collect($tools)->firstWhere('name', 'list_automation_rules')['inputSchema']['properties']['origin'];

    expect($origin['enum'])->toBe(['user', 'ai', 'correction']);
});

it('rejects the demo account, whose credentials are public and data is shared', function () {
    config(['app.demo.email' => 'demo@example.test']);
    $user = User::factory()->create(['email' => 'demo@example.test']);
    $user->withAccessToken($user->createToken('mcp', ['mcp:read'])->accessToken);

    WhisperMoneyServer::actingAs($user)
        ->tool(ListSpaces::class)
        ->assertHasErrors();
});

/*
| laravel/mcp 1.x changed three things a connected client would notice. These
| pin what the endpoints keep doing for it (see config/mcp.php, McpTool and
| AnswerLegacyMcpErrorsWithOk).
*/

it('lists every tool without a copy of its title under annotations', function () {
    $user = User::factory()->create();
    Feature::for($user)->activate(CustomDashboards::class);
    Feature::for($user)->activate(Forecast::class);

    $tools = collect(publishedMcpToolCatalogue($user));

    expect($tools)->not->toBeEmpty()
        ->and($tools->filter(fn (array $tool): bool => ! is_string($tool['title'] ?? null))->pluck('name')->all())->toBe([])
        ->and($tools->filter(fn (array $tool): bool => array_key_exists('title', $tool['annotations']))->pluck('name')->all())->toBe([])
        ->and($tools->filter(fn (array $tool): bool => array_diff(['readOnlyHint', 'destructiveHint', 'openWorldHint'], array_keys($tool['annotations'])) !== [])->pluck('name')->all())->toBe([]);
});

it('answers a request that names its origin, whichever it is', function (string $endpoint, string $origin) use ($rpc) {
    $user = User::factory()->create();
    $token = $endpoint === '/mcp' ? $user->createToken('mcp', ['mcp:read'])->plainTextToken : issueOAuthToken($user);
    forgetSignedInUser();

    withHeaders(['Authorization' => "Bearer {$token}", 'Origin' => $origin])
        ->postJson($endpoint, $rpc)
        ->assertOk()
        ->assertJsonPath('result.tools.0.name', 'search_transactions');
})->with(['/mcp', '/mcp/oauth'])->with([
    'https://claude.ai',
    'https://chatgpt.com',
    'https://elsewhere.example',
]);

/**
 * The header of a new user's read-only token for `/mcp`.
 *
 * @return array<string, string>
 */
function mcpReadBearer(): array
{
    return ['Authorization' => 'Bearer '.User::factory()->create()->createToken('mcp', ['mcp:read'])->plainTextToken];
}

describe('a JSON-RPC error', function () {
    it('reaches a client that opened with initialize as HTTP 200', function (array $request, int $code) {
        withHeaders(mcpReadBearer())
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, ...$request])
            ->assertOk()
            ->assertJsonPath('error.code', $code)
            ->assertJsonMissingPath('result');
    })->with([
        'a method that does not exist' => [['method' => 'nope/nope'], -32601],
        'a tool that does not exist' => [['method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => (object) []]], -32602],
        'a call without the tool name' => [['method' => 'tools/call', 'params' => ['arguments' => (object) []]], -32602],
    ]);

    it('reaches an OAuth connector as HTTP 200 too', function () {
        $token = issueOAuthToken(User::factory()->create());
        forgetSignedInUser();

        withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/mcp/oauth', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => (object) []]])
            ->assertOk()
            ->assertJsonPath('error.message', 'Tool [nope] not found.');
    });

    it('answers a body that is not JSON with HTTP 200', function () {
        test()->call('POST', '/mcp', server: [
            'HTTP_AUTHORIZATION' => mcpReadBearer()['Authorization'],
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: '{"jsonrpc": "2.0", "id": 1, "method": ')
            ->assertOk()
            ->assertJsonPath('error.code', -32700);
    });

    it('keeps the status of its code for a request on the 2026-07-28 revision', function () {
        $protocol = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];

        withHeaders([...mcpReadBearer(), 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'nope'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => (object) [], '_meta' => $protocol]])
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [nope] not found.');
    });

    it('leaves alone what the middleware around the transport refuse', function () {
        // Not the transport's answer: the package refuses the header before
        // the request reaches it, and that keeps its status.
        withHeaders([...mcpReadBearer(), 'MCP-Protocol-Version' => 'not-a-version'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32022);
    });
});
