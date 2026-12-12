<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['view-twig'],
    files: [
        ...packageAppModule('PackageApps\\ViewTwig\\'),
        'app/package-app/resources/views/layout.twig' => <<<'TWIG'
            <html><head><title>{% block title %}Shop{% endblock %}</title></head><body><main>{% block content %}{% endblock %}</main></body></html>
            TWIG,
        'app/package-app/resources/views/greeting.twig' => <<<'TWIG'
            {% extends 'package-app::layout' %}
            {% block title %}Greeting | {{ parent() }}{% endblock %}
            {% block content %}<p>Hello, {{ name }}</p>{% endblock %}
            TWIG,
        'app/package-app/src/GreetingController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\ViewTwig;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\View\ViewInterface;

            readonly class GreetingController
            {
                public function __construct(
                    private ViewInterface $view,
                ) {}

                #[Get('/hello')]
                public function hello(): Response
                {
                    return $this->view->render('package-app::greeting', ['name' => '<b>Ada</b>']);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $response = $app->router->handle(integrationRequest('GET', '/hello'));

        expect($response->statusCode())->toBe(200)
            ->and($response->headers()['Content-Type'])->toContain('text/html')
            ->and($response->body())->toContain('<title>Greeting | Shop</title>')
            ->toContain('<main><p>Hello, &lt;b&gt;Ada&lt;/b&gt;</p></main>')
            ->not->toContain('<b>Ada</b>');
    },
);
