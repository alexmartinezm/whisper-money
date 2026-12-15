<?php

use App\Http\Requests\Settings\Concerns\ConfirmsCurrentPassword;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

/**
 * The web routes that change the login e-mail or issue a long-lived access
 * token, each with a change it can make. All of them require password
 * confirmation, and the list must stay exact: a route that joins or leaves
 * the password throttle, or the current password rule, joins or leaves it.
 *
 * Each change creates its user and answers whether the change happened.
 *
 * @var array<string, Closure(): array{user: User, method: string, url: string, payload: array<string, string>, happened: Closure(): bool}>
 */
$passwordConfirmedChanges = [
    'profile.update' => function (): array {
        $user = User::factory()->create();

        return [
            'user' => $user,
            'method' => 'patch',
            'url' => route('profile.update'),
            'payload' => ['name' => $user->name, 'email' => 'new-login@example.com', 'currency_code' => 'EUR'],
            'happened' => fn (): bool => $user->refresh()->email === 'new-login@example.com',
        ];
    },
    'api-tokens.store' => fn (): array => newTokenChange('api-tokens.store'),
    'api-tokens.rotate' => fn (): array => rotatedTokenChange('api-tokens.rotate', ['api:read']),
    'mcp.tokens.store' => fn (): array => newTokenChange('mcp.tokens.store'),
    'mcp.tokens.rotate' => fn (): array => rotatedTokenChange('mcp.tokens.rotate', ['mcp:read']),
];

/**
 * @return array{user: User, method: string, url: string, payload: array<string, string>, happened: Closure(): bool}
 */
function newTokenChange(string $routeName): array
{
    $user = User::factory()->create();

    return [
        'user' => $user,
        'method' => 'post',
        'url' => route($routeName),
        'payload' => ['name' => 'Script', 'scope' => 'read'],
        'happened' => fn (): bool => $user->tokens()->exists(),
    ];
}

/**
 * @param  list<string>  $abilities
 * @return array{user: User, method: string, url: string, payload: array<string, string>, happened: Closure(): bool}
 */
function rotatedTokenChange(string $routeName, array $abilities): array
{
    $user = User::factory()->create();
    $token = $user->createToken('Script', $abilities)->accessToken;

    return [
        'user' => $user,
        'method' => 'post',
        'url' => route($routeName, $token->id),
        'payload' => [],
        'happened' => fn (): bool => ! $user->tokens()->whereKey($token->id)->exists(),
    ];
}

/**
 * The names of the routes whose action validates its request with the
 * current password rule.
 *
 * @return list<string>
 */
function routesValidatingTheCurrentPassword(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(function (RegisteredRoute $route): bool {
            $controller = $route->getControllerClass();

            if ($controller === null || ! method_exists($controller, $route->getActionMethod())) {
                return false;
            }

            return collect((new ReflectionMethod($controller, $route->getActionMethod()))->getParameters())
                ->map(fn (ReflectionParameter $parameter): ?string => ($parameter->getType() instanceof ReflectionNamedType) ? $parameter->getType()->getName() : null)
                ->contains(fn (?string $class): bool => $class !== null
                    && is_subclass_of($class, FormRequest::class)
                    && in_array(ConfirmsCurrentPassword::class, class_uses_recursive($class), true));
        })
        ->map(fn (RegisteredRoute $route): ?string => $route->getName())
        ->sort()
        ->values()
        ->all();
}

dataset('password confirmed changes', array_map(fn (Closure $change): array => [$change], $passwordConfirmedChanges));

dataset('refused current passwords', [
    'missing' => [[]],
    'empty' => [['password' => '']],
    'wrong' => [['password' => 'wrong-password']],
]);

it('throttles password attempts on exactly the listed routes', function () use ($passwordConfirmedChanges) {
    $throttled = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => in_array('throttle:password-confirmation', $route->gatherMiddleware(), true))
        ->map(fn (RegisteredRoute $route): ?string => $route->getName())
        ->sort()
        ->values()
        ->all();

    expect($throttled)->toBe(collect(array_keys($passwordConfirmedChanges))->sort()->values()->all());
});

it('validates the current password on exactly the listed routes', function () use ($passwordConfirmedChanges) {
    expect(routesValidatingTheCurrentPassword())
        ->toBe(collect(array_keys($passwordConfirmedChanges))->sort()->values()->all());
});

it('refuses the change without the current password and changes nothing', function (array $change, array $password) {
    actingAs($change['user'])
        ->{$change['method']}($change['url'], [...$change['payload'], ...$password])
        ->assertSessionHasErrors('password');

    expect(($change['happened'])())->toBeFalse();
})->with('password confirmed changes')->with('refused current passwords');

it('makes the change with the current password', function (array $change) {
    actingAs($change['user'])
        ->{$change['method']}($change['url'], [...$change['payload'], 'password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(($change['happened'])())->toBeTrue();
})->with('password confirmed changes');

it('saves the profile with the same e-mail without the password', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Renamed', 'email' => $user->email, 'currency_code' => 'EUR'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->name)->toBe('Renamed');
});
