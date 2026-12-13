<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Lsp\Protocol\LspProtocol;
use Marko\Lsp\Server\LspServer;

const TEMPLATE_NAMES_DOC_URI = 'file:///project/Page.php';

/** One app module, app/web, with the template page.latte. */
const TEMPLATE_NAMES_DEFAULT_MODULES = ['app/web' => ['name' => 'app/web', 'templates' => ['page.latte' => '<p>page</p>']]];

/** @var list<string> $templateNamesFolders */
$templateNamesFolders = [];

/**
 * A project with the given modules, by default one app module, app/web, with the template page.latte.
 *
 * @param array<string, array{name: string, templates: array<string, string>, view_config?: string}> $modules
 *        Keyed by the folder under the project; templates are file names under resources/views, with their contents
 */
function templateNamesProject(
    array $modules = TEMPLATE_NAMES_DEFAULT_MODULES,
): string {
    global $templateNamesFolders;

    $root = sys_get_temp_dir() . '/lsp-template-names-' . bin2hex(random_bytes(8));
    $templateNamesFolders[] = $root;

    foreach ($modules as $folder => $module) {
        mkdir($root . '/' . $folder . '/resources/views', 0755, true);
        file_put_contents(
            $root . '/' . $folder . '/composer.json',
            json_encode(['name' => $module['name'], 'extra' => ['marko' => ['module' => true]]]),
        );

        foreach ($module['templates'] as $file => $contents) {
            file_put_contents($root . '/' . $folder . '/resources/views/' . $file, $contents);
        }

        if (isset($module['view_config'])) {
            mkdir($root . '/' . $folder . '/config', 0755, true);
            file_put_contents($root . '/' . $folder . '/config/view.php', $module['view_config']);
        }
    }

    return $root;
}

/**
 * The weak-module layout: the file of the wanted engine is only in the weak vendor module,
 * the file of the other engine only in the strong app module. The view driver sets the wanted engine.
 *
 * @return array<string, array{name: string, templates: array<string, string>, view_config?: string}>
 */
function templateNamesWeakLayout(): array
{
    return [
        'vendor/marko/view-latte' => [
            'name' => 'marko/view-latte',
            'templates' => [],
            'view_config' => "<?php return ['extension' => '.latte'];",
        ],
        'vendor/acme/web' => ['name' => 'acme/web', 'templates' => ['page.latte' => '<p>latte</p>']],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.twig' => '<p>twig</p>']],
    ];
}

function templateNamesRemove(
    string $folder,
): void {
    if (!is_dir($folder)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        ($item->isDir() && !$item->isLink())
            ? rmdir($item->getPathname())
            : unlink($item->getPathname());
    }

    rmdir($folder);
}

/**
 * @return array{protocol: LspProtocol, output: resource}
 */
function templateNamesServer(
    string $root,
): array {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($root));

    $input = fopen('php://memory', 'r+');
    $output = fopen('php://memory', 'r+');
    $protocol = new LspProtocol($input, $output);
    $container->instance(LspProtocol::class, $protocol);

    $parser = new ManifestParser();
    $registry = new BindingRegistry($container);
    $registry->registerModule($parser->parse(dirname(__DIR__, 3) . '/codeindexer'));
    $registry->registerModule($parser->parse(dirname(__DIR__, 2)));

    $container->get(LspServer::class);

    return ['protocol' => $protocol, 'output' => $output];
}

/**
 * Sends didOpen, then one request, and returns the response frame that has the request's id.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function templateNamesRequest(
    array $server,
    string $documentText,
    string $method,
    array $params = [],
): array {
    $protocol = $server['protocol'];
    $output = $server['output'];

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => ['textDocument' => ['uri' => TEMPLATE_NAMES_DOC_URI, 'text' => $documentText]],
    ]));

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => $method,
        'params' => array_merge(['textDocument' => ['uri' => TEMPLATE_NAMES_DOC_URI]], $params),
    ]));

    rewind($output);
    $raw = stream_get_contents($output);

    return array_find(templateNamesFrames($raw), fn (array $frame): bool => ($frame['id'] ?? null) === 7)
        ?? throw new RuntimeException('No response with id 7 in: ' . $raw);
}

/**
 * @return list<array<string, mixed>>
 */
function templateNamesFrames(
    string $raw,
): array {
    $frames = [];

    while (preg_match('/^Content-Length: (\d+)\r\n\r\n/', $raw, $m)) {
        $body = substr($raw, strlen($m[0]), (int) $m[1]);
        $frames[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $raw = substr($raw, strlen($m[0]) + (int) $m[1]);
    }

    return $frames;
}

/**
 * @return list<string>
 */
function templateNamesDiagnosticMessages(
    string $documentText,
    array $modules = TEMPLATE_NAMES_DEFAULT_MODULES,
): array {
    $server = templateNamesServer(templateNamesProject($modules));
    $frame = templateNamesRequest($server, $documentText, 'textDocument/diagnostic');

    return array_column($frame['result']['items'], 'message');
}

/**
 * @return list<array<string, mixed>>
 */
function templateNamesCompletionItems(
    string $lineText,
    array $modules = TEMPLATE_NAMES_DEFAULT_MODULES,
): array {
    $server = templateNamesServer(templateNamesProject($modules));
    $frame = templateNamesRequest(
        $server,
        $lineText,
        'textDocument/completion',
        ['position' => ['line' => 0, 'character' => strlen($lineText)]],
    );

    return $frame['result']['items'];
}

afterEach(function (): void {
    global $templateNamesFolders;

    foreach ($templateNamesFolders as $folder) {
        templateNamesRemove($folder);
    }

    $templateNamesFolders = [];
});

it('reports no diagnostic for a short module::template name', function (): void {
    $messages = templateNamesDiagnosticMessages('<?php $view->render(\'web::page\');');

    expect($messages)->toBeEmpty();
});

it('reports no diagnostic for a full module name', function (): void {
    $messages = templateNamesDiagnosticMessages('<?php $view->render(\'app/web::page\');');

    expect($messages)->toBeEmpty();
});

it('still reports a template that does not exist', function (): void {
    $messages = templateNamesDiagnosticMessages('<?php $view->render(\'web::missing\');');

    expect($messages)->toBe(['Template not found: web::missing']);
});

it('checks names passed to renderToString', function (): void {
    $messages = templateNamesDiagnosticMessages(
        '<?php $view->renderToString(\'web::page\'); $view->renderToString (\'nope::x\');',
    );

    expect($messages)->toBe(['Template not found: nope::x']);
});

it('completes template names inside render through LspServer', function (): void {
    $items = templateNamesCompletionItems('<?php $view->render(\'web::');

    expect(array_column($items, 'label'))->toBe(['web::page']);
});

it('completes template names inside renderToString through LspServer', function (): void {
    $items = templateNamesCompletionItems('<?php $html = $view->renderToString("web::');

    expect(array_column($items, 'label'))->toBe(['web::page']);
});

it('goes to the template of the installed view engine', function (): void {
    $root = templateNamesProject(templateNamesWeakLayout());
    $server = templateNamesServer($root);
    $documentText = '<?php $view->render(\'web::page\');';

    $frame = templateNamesRequest(
        $server,
        $documentText,
        'textDocument/definition',
        ['position' => ['line' => 0, 'character' => strpos($documentText, 'web::') + 2]],
    );

    expect($frame['result']['uri'])->toBe('file://' . $root . '/vendor/acme/web/resources/views/page.latte');
});

it('completes a template name once when it exists for two engines', function (): void {
    $items = templateNamesCompletionItems('<?php $view->render(\'web::', templateNamesWeakLayout());

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->toBe('web::page')
        ->and($items[0]['detail'])->toEndWith('/vendor/acme/web/resources/views/page.latte');
});

it('reports no diagnostic for a template that exists only for the other engine', function (): void {
    $modules = [
        'vendor/marko/view-latte' => [
            'name' => 'marko/view-latte',
            'templates' => [],
            'view_config' => "<?php return ['extension' => '.latte'];",
        ],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.twig' => '<p>twig</p>']],
    ];

    $messages = templateNamesDiagnosticMessages('<?php $view->render(\'web::page\');', $modules);

    expect($messages)->toBeEmpty();
});
