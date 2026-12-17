<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Core\Application;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Http\TestClient;

use function Marko\Testing\Tests\httpAppPath;
use function Marko\Testing\Tests\removeHttpAppSessions;

/**
 * One application for the whole file, shared by its tests the way TestDatabase shares its own.
 */
function sharedHttpApplication(): Application
{
    static $application = null;

    return $application ??= Application::boot(httpAppPath());
}

afterAll(function (): void {
    sharedHttpApplication()->shutdown();
    removeHttpAppSessions();
});

describe('TestClient actingAs on a shared application', function (): void {
    it('forgets the actingAs user after the test', function (): void {
        $client = TestClient::forApplication(sharedHttpApplication())->actingAs(new FakeAuthenticatable(id: 7));

        $client->get('/dashboard')->assertOk()->assertSee('Dashboard for user 7');
    });

    it('restores the default guard binding after actingAs', function (): void {
        TestClient::forApplication(sharedHttpApplication())->actingAs(new FakeAuthenticatable(id: 7));

        expect(sharedHttpApplication()->container->get(GuardInterface::class))->toBeInstanceOf(FakeGuard::class);
    });

    it('has the configured default guard binding again in the next test', function (): void {
        $container = sharedHttpApplication()->container;

        expect($container->get(GuardInterface::class))
            ->not->toBeInstanceOf(FakeGuard::class)
            ->toBe($container->get(AuthManager::class)->guard());
    });

    it('forgets a named guard installed by actingAs after the test', function (): void {
        $client = TestClient::forApplication(sharedHttpApplication())->actingAs(new FakeAuthenticatable(id: 9), 'api');

        $client->get('/api/me')->assertOk()->assertExactJson(['id' => 9, 'guard' => 'api']);
    });

    it('has the configured named guard again in the next test', function (): void {
        $authManager = sharedHttpApplication()->container->get(AuthManager::class);

        // The fixture installs no token driver, so only the configuration is left to build it from.
        expect(fn () => $authManager->guard('api'))->toThrow(AuthException::class, 'no token guard driver');
    });

    it('is a guest again in the next test', function (): void {
        $guard = sharedHttpApplication()->container->get(AuthManager::class)->guard();

        expect($guard)->not->toBeInstanceOf(FakeGuard::class);

        TestClient::forApplication(sharedHttpApplication())->get('/dashboard')->assertRedirect('/login');
    });
});
