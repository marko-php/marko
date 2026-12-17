<?php

declare(strict_types=1);

use Marko\Testing\BootedApplications;
use Marko\Testing\Exceptions\TestClientException;
use Marko\Testing\Http\TestClient;

use function Marko\Testing\Tests\newTemporaryDirectory;
use function Marko\Testing\Tests\removeTemporaryDirectories;

/**
 * A temporary project with the real session, session-file and security modules and one
 * app module: a page that issues a CSRF token and a POST route behind the real CsrfMiddleware.
 */
function csrfProject(): string
{
    $root = dirname(__DIR__, 5);
    $base = newTemporaryDirectory();

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/web/src", 0755, true);

    foreach (['core', 'clock', 'config', 'routing', 'session', 'session-file', 'security'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/vendor/autoload.php", "<?php\n\nrequire '$root/vendor/autoload.php';\n");
    file_put_contents("$base/config/session.php", "<?php\n\nreturn " . var_export([
        'driver' => 'file',
        'lifetime' => 120,
        'expire_on_close' => false,
        'path' => "$base/sessions",
        'cookie' => [
            'name' => 'marko_session',
            'path' => '/',
            'domain' => '',
            'secure' => false,
            'httponly' => true,
            'samesite' => 'lax',
        ],
        'gc_probability' => 0,
        'gc_divisor' => 100,
    ], true) . ";\n");
    file_put_contents("$base/app/web/composer.json", json_encode([
        'name' => 'fixture/csrf-web',
        'type' => 'marko-module',
        'autoload' => ['psr-4' => ['CsrfApp\\' => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));
    file_put_contents("$base/app/web/module.php", "<?php\n\nreturn [];\n");
    file_put_contents("$base/app/web/src/PageController.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CsrfApp;

        use Marko\Routing\Attributes\Get;
        use Marko\Routing\Attributes\Post;
        use Marko\Routing\Attributes\WithoutMiddleware;
        use Marko\Routing\Http\Request;
        use Marko\Routing\Http\Response;
        use Marko\Security\Contracts\CsrfTokenManagerInterface;
        use Marko\Security\Middleware\CsrfMiddleware;

        readonly class PageController
        {
            public function __construct(
                private CsrfTokenManagerInterface $csrfTokenManager,
            ) {}

            #[Get('/form')]
            public function form(): Response
            {
                return new Response($this->csrfTokenManager->get());
            }

            #[Get('/rotate')]
            public function rotate(): Response
            {
                return new Response($this->csrfTokenManager->regenerate());
            }

            #[Post('/submit')]
            public function submit(): Response
            {
                return new Response('saved');
            }

            #[Post('/echo-token')]
            #[WithoutMiddleware(CsrfMiddleware::class)]
            public function echoToken(
                Request $request,
            ): Response {
                return new Response(implode('|', [
                    $request->header('X-XSRF-TOKEN') ?? 'none',
                    $request->header('X-CSRF-TOKEN') ?? 'none',
                    $request->post('_token') ?? 'none',
                ]));
            }

            #[Get('/sent-headers')]
            public function sentHeaders(
                Request $request,
            ): Response {
                return new Response(implode('|', [
                    $request->header('X-XSRF-TOKEN') ?? 'none',
                    $request->header('X-CSRF-TOKEN') ?? 'none',
                ]));
            }
        }
        PHP);

    return $base;
}

describe('TestClient withCsrfToken', function (): void {
    afterEach(function (): void {
        BootedApplications::shutdownAll();
        removeTemporaryDirectories();
    });

    it('passes csrf protection on a post after a page was requested', function (): void {
        $client = TestClient::boot(csrfProject())->withCsrfToken();

        $client->get('/form');

        $client->post('/submit')
            ->assertOk()
            ->assertSee('saved');
    });

    it('is refused by csrf protection without withCsrfToken', function (): void {
        $client = TestClient::boot(csrfProject());

        $client->get('/form');

        $client->post('/submit')->assertStatus(419);
    });

    it('throws when the jar has no csrf cookie', function (): void {
        $client = TestClient::boot(csrfProject())->withCsrfToken();

        expect(fn () => $client->post('/submit'))
            ->toThrow(TestClientException::class, 'POST /submit');
    });

    it('sends no csrf header on a get request', function (): void {
        $client = TestClient::boot(csrfProject())->withCsrfToken();

        $client->get('/form');

        $client->get('/sent-headers')->assertSee('none|none');
    });

    it('follows a token that changed', function (): void {
        $client = TestClient::boot(csrfProject())->withCsrfToken();

        $first = $client->get('/form')->body();
        $client->post('/submit')->assertOk();

        $second = $client->get('/rotate')->body();
        $client->post('/submit')->assertOk();

        expect($second)->not->toBe($first)
            ->and($client->lastRequestCookie('XSRF-TOKEN'))->toBe($second);
    });

    it('keeps a token the test sends itself', function (): void {
        $client = fn (): TestClient => TestClient::boot(csrfProject())->withCsrfToken();

        $client()->post('/echo-token', headers: ['X-CSRF-TOKEN' => 'mine'])->assertSee('none|mine|none');
        $client()->post('/echo-token', headers: ['X-XSRF-TOKEN' => 'mine'])->assertSee('mine|none|none');
        $client()->withHeaders(['X-CSRF-TOKEN' => 'mine'])->post('/echo-token')->assertSee('none|mine|none');
        $client()->withServerVariables(['HTTP_X_XSRF_TOKEN' => 'mine'])->post('/echo-token')
            ->assertSee('mine|none|none');
        $client()->post('/echo-token', ['_token' => 'mine'])->assertSee('none|none|mine');
    });
});
