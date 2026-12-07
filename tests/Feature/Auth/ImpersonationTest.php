<?php

use App\Http\Middleware\CanImpersonate;
use App\Models\Group;
use App\Models\User;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Ndeblauw\BlueAdmin\Http\Controllers\UserLoginAsController;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// ── Effective routes and controller ──

it('registers only the package impersonation routes', function () {
    expect(Route::has('loginas'))->toBeTrue()
        ->and(Route::has('stoploginas'))->toBeTrue()
        ->and(Route::has('admin.impersonate.start'))->toBeFalse()
        ->and(Route::has('admin.impersonate.stop'))->toBeFalse();
});

it('routes the impersonation routes through the package controller', function () {
    expect(Route::getRoutes()->getByName('loginas')->getActionName())
        ->toBe(UserLoginAsController::class.'@loginAs')
        ->and(Route::getRoutes()->getByName('stoploginas')->getActionName())
        ->toBe(UserLoginAsController::class.'@stopLoginAs');
});

it('guards starting with the superadmin middleware and stopping with auth only', function () {
    expect(Route::getRoutes()->getByName('loginas')->gatherMiddleware())
        ->toContain('web')
        ->toContain('auth')
        ->toContain(CanImpersonate::class);

    expect(Route::getRoutes()->getByName('stoploginas')->gatherMiddleware())
        ->toContain('web')
        ->toContain('auth')
        ->not->toContain(CanImpersonate::class);
});

// ── Starting impersonation ──

it('lets a superadmin start impersonating another user', function () {
    $admin = User::factory()->create(['superadmin' => true]);
    $target = User::factory()->create(['superadmin' => false]);

    actingAs($admin)
        ->from('/admin/users')
        ->get(route('loginas', ['user' => $target]))
        ->assertRedirect('/admin/users');

    $this->assertAuthenticatedAs($target);
});

it('stores the original user id in the loginas session key', function () {
    $admin = User::factory()->create(['superadmin' => true]);
    $target = User::factory()->create(['superadmin' => false]);

    actingAs($admin)
        ->from('/admin/users')
        ->get(route('loginas', ['user' => $target]))
        ->assertSessionHas('loginas', $admin->id)
        ->assertSessionMissing('impersonate_from');
});

// ── Stopping impersonation ──

it('lets the impersonated user stop and restores the original account', function () {
    $admin = User::factory()->create(['superadmin' => true]);
    $target = User::factory()->create(['superadmin' => false]);

    actingAs($admin)->get(route('loginas', ['user' => $target]));
    $this->assertAuthenticatedAs($target);

    get(route('stoploginas'))
        ->assertRedirect(route('admin.users.index'))
        ->assertSessionMissing('loginas');

    $this->assertAuthenticatedAs($admin);
});

it('returns 404 when stopping without an impersonation session', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->get(route('stoploginas'))
        ->assertNotFound();

    $this->assertAuthenticatedAs($user);
});

// ── Unauthorized users ──

it('refuses every non-superadmin user, including backend captains', function () {
    $target = User::factory()->create();

    $group = Group::create([
        'shortname' => 'test',
        'name_nl' => 'Test',
        'started_at' => now(),
    ]);

    $regular = User::factory()->create(['superadmin' => false]);

    $captain = User::factory()->create(['superadmin' => false]);
    $captain->groups()->attach($group, ['role' => 'captain']);

    $pinkvest = User::factory()->create(['superadmin' => false]);
    $pinkvest->groups()->attach($group, ['role' => 'pinkvest']);

    expect($captain->canAccessFilament())->toBeTrue();

    foreach ([$regular, $captain, $pinkvest] as $user) {
        actingAs($user)
            ->get(route('loginas', ['user' => $target]))
            ->assertForbidden()
            ->assertSessionMissing('loginas');

        $this->assertAuthenticatedAs($user);
    }
});

it('refuses self-impersonation', function () {
    $admin = User::factory()->create(['superadmin' => true]);

    actingAs($admin)
        ->get(route('loginas', ['user' => $admin]))
        ->assertForbidden();

    $this->assertAuthenticatedAs($admin);
});

it('refuses nested impersonation', function () {
    $admin = User::factory()->create(['superadmin' => true]);
    $otherAdmin = User::factory()->create(['superadmin' => true]);
    $thirdUser = User::factory()->create(['superadmin' => false]);

    actingAs($admin)->get(route('loginas', ['user' => $otherAdmin]));
    $this->assertAuthenticatedAs($otherAdmin);

    get(route('loginas', ['user' => $thirdUser]))
        ->assertForbidden();

    $this->assertAuthenticatedAs($otherAdmin);
});

// ── Guests and binding ──

it('redirects guests to login', function () {
    $target = User::factory()->create();

    get(route('loginas', ['user' => $target]))
        ->assertRedirect(route('login'));
});

it('returns 404 for an unknown target user', function () {
    $admin = User::factory()->create(['superadmin' => true]);

    actingAs($admin)
        ->get(route('loginas', ['user' => 999999]))
        ->assertNotFound();
});

// ── Production registration ──

it('keeps login-as disabled in production by configuration', function () {
    expect(config('blue-admin.login_as_enabled_in_production'))->toBeFalse();
});

it('registers login-as in production only when enabled', function () {
    $originalRouter = app('router');
    $originalEnvironment = app()->environment();

    $registerInProduction = function (bool $enabled) use ($originalRouter, $originalEnvironment): array {
        $router = new Router($this->app['events'], $this->app);

        Route::swap($router);
        $this->app->instance('router', $router);
        $this->app->detectEnvironment(fn () => 'production');
        config()->set('blue-admin.login_as_enabled_in_production', $enabled);

        require base_path('vendor/ndeblauw/blue-admin/src/routes.php');
        $router->getRoutes()->refreshNameLookups();

        $registered = [$router->has('loginas'), $router->has('stoploginas')];

        Route::swap($originalRouter);
        $this->app->instance('router', $originalRouter);
        $this->app->detectEnvironment(fn () => $originalEnvironment);

        return $registered;
    };

    expect($registerInProduction(false))->toBe([false, false])
        ->and($registerInProduction(true))->toBe([true, true]);
});
