<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/app-project.php';

/**
 * A small app whose module has a middleware no route uses, one that extends it,
 * a controller with two routes and an observer.
 */
function lspAttrProject(): string
{
    $project = createIntegrationProject(['core', 'cli', 'codeindexer', 'lsp', 'routing']);
    $files = [
        'app/posts/composer.json' => json_encode(
            [
                'name' => 'app/posts',
                'autoload' => ['psr-4' => ['App\\Posts\\' => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ),
        'app/posts/src/Middleware/AuditMiddleware.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Posts\Middleware;

            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;
            use Marko\Routing\Middleware\MiddlewareInterface;

            class AuditMiddleware implements MiddlewareInterface
            {
                public function handle(
                    Request $request,
                    callable $next,
                ): Response {
                    return $next($request);
                }
            }
            PHP,
        'app/posts/src/Middleware/StrictAuditMiddleware.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Posts\Middleware;

            class StrictAuditMiddleware extends AuditMiddleware {}
            PHP,
        'app/posts/src/Controller/PostController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Posts\Controller;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class PostController
            {
                #[Get('/posts')]
                public function index(): Response
                {
                    return new Response('posts');
                }

                #[Get('/posts/{id}')]
                public function show(): Response
                {
                    return new Response('post');
                }
            }
            PHP,
        'app/posts/src/Events/PostSaved.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Posts\Events;

            class PostSaved {}
            PHP,
        'app/posts/src/Observers/PostObserver.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Posts\Observers;

            use App\Posts\Events\PostSaved;
            use Marko\Core\Attributes\Observer;

            #[Observer(event: PostSaved::class)]
            class PostObserver
            {
                public function handle(
                    PostSaved $event,
                ): void {}
            }
            PHP,
    ];

    foreach ($files as $path => $contents) {
        makeIntegrationDirectory(dirname("$project/$path"));
        file_put_contents("$project/$path", $contents);
    }

    return $project;
}

/**
 * Starts `marko lsp:serve` in the project. The pipes and the process end with lspAttrStop().
 *
 * @return array{process: resource, stdin: resource, stdout: resource, errors: string, buffer: string}
 */
function lspAttrStart(
    string $project,
): array {
    $errors = "$project/storage/lsp-errors.log";
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/packages/cli/bin/marko', 'lsp:serve'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
        $pipes,
        $project,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start marko lsp:serve.');
    }

    return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'errors' => $errors, 'buffer' => ''];
}

/**
 * @param array<string, mixed> $server
 * @param array<string, mixed> $message
 */
function lspAttrSend(
    array $server,
    array $message,
): void {
    $json = json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR);

    fwrite($server['stdin'], 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush($server['stdin']);
}

/**
 * Waits for the answer with this id and skips what the server sends on its own (diagnostics).
 *
 * @param array<string, mixed> $server
 * @return array<string, mixed>
 */
function lspAttrAnswer(
    array &$server,
    int $id,
    int $seconds = 60,
): array {
    $deadline = microtime(true) + $seconds;

    while (true) {
        while (($frame = lspAttrFrame($server['buffer'])) !== null) {
            if (($frame['id'] ?? null) !== $id) {
                continue;
            }

            if (isset($frame['error'])) {
                throw new RuntimeException('The server answered with an error: ' . json_encode($frame['error']));
            }

            return $frame;
        }

        $left = $deadline - microtime(true);
        $read = [$server['stdout']];
        $write = $except = null;

        if (
            $left <= 0
            || stream_select($read, $write, $except, 0, 500_000) === false
        ) {
            throw new RuntimeException(
                "No answer to request $id in $seconds seconds. The server said: " . file_get_contents(
                    $server['errors'],
                ),
            );
        }

        if ($read !== []) {
            $chunk = fread($server['stdout'], 65536);

            if (
                $chunk === ''
                || $chunk === false
            ) {
                if (feof($server['stdout'])) {
                    throw new RuntimeException(
                        'The server ended before it answered request ' . $id . '. It said: ' . file_get_contents(
                            $server['errors'],
                        ),
                    );
                }

                continue;
            }

            $server['buffer'] .= $chunk;
        }
    }
}

/**
 * @return ?array<string, mixed>
 */
function lspAttrFrame(
    string &$buffer,
): ?array {
    $headerEnd = strpos($buffer, "\r\n\r\n");

    if ($headerEnd === false) {
        return null;
    }

    preg_match('/Content-Length: (\d+)/i', substr($buffer, 0, $headerEnd), $match);
    $length = (int) ($match[1] ?? 0);

    if (strlen($buffer) < $headerEnd + 4 + $length) {
        return null;
    }

    $json = substr($buffer, $headerEnd + 4, $length);
    $buffer = substr($buffer, $headerEnd + 4 + $length);

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Ends the server whatever happened before: shutdown, exit, closed pipes, and a kill if it does not leave.
 *
 * @param array<string, mixed> $server
 */
function lspAttrStop(
    array $server,
): void {
    if (proc_get_status($server['process'])['running']) {
        lspAttrSend($server, ['id' => 9000, 'method' => 'shutdown']);
        lspAttrSend($server, ['method' => 'exit']);
    }

    fclose($server['stdin']);

    $deadline = microtime(true) + 10;

    while (
        proc_get_status($server['process'])['running']
        && microtime(true) < $deadline
    ) {
        usleep(50_000);
    }

    if (proc_get_status($server['process'])['running']) {
        proc_terminate($server['process'], 9);
    }

    fclose($server['stdout']);
    proc_close($server['process']);
}

/**
 * Runs one request sequence on a fresh server and gives back the answer to the last completion.
 *
 * @param array<string, mixed> $server
 * @return list<array<string, mixed>>
 */
function lspAttrComplete(
    array &$server,
    int $id,
    string $text,
    string $marker,
): array {
    $uri = 'file:///project/app/posts/src/Controller/Doc' . $id . '.php';
    $offset = strpos($text, $marker) + strlen($marker);
    $before = substr($text, 0, $offset);
    $line = substr_count($before, "\n");
    $character = $offset - (int) strrpos($before, "\n") - ($line > 0 ? 1 : 0);

    lspAttrSend($server, [
        'method' => 'textDocument/didOpen',
        'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text]],
    ]);
    lspAttrSend($server, [
        'id' => $id,
        'method' => 'textDocument/completion',
        'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => $line, 'character' => $character]],
    ]);

    return lspAttrAnswer($server, $id)['result']['items'];
}

/**
 * Applies the edits of one completion item the way an editor does (ASCII text only).
 *
 * @param array<string, mixed> $item
 */
function lspAttrApply(
    string $text,
    array $item,
): string {
    $offsets = fn (array $position): int => array_sum(array_map(
        'strlen',
        array_slice(preg_split('/(?<=\n)/', $text), 0, $position['line']),
    )) + $position['character'];
    $edits = [...($item['additionalTextEdits'] ?? []), $item['textEdit']];
    usort($edits, fn (array $a, array $b): int => $offsets($b['range']['start']) <=> $offsets($a['range']['start']));

    foreach ($edits as $edit) {
        $start = $offsets($edit['range']['start']);
        $text = substr($text, 0, $start) . $edit['newText'] . substr($text, $offsets($edit['range']['end']));
    }

    return $text;
}

function lspAttrInitialize(
    array &$server,
): void {
    lspAttrSend(
        $server,
        ['id' => 1, 'method' => 'initialize', 'params' => ['capabilities' => [], 'processId' => null]],
    );
    lspAttrAnswer($server, 1);
    lspAttrSend($server, ['method' => 'initialized', 'params' => []]);
}

const LSP_ATTR_MIDDLEWARE_DOCUMENT = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace App\Posts\Controller;

    use Marko\Routing\Attributes\Get;
    use Marko\Routing\Attributes\Middleware;

    #[Middleware(Audit)]
    class DraftController
    {
        #[Get('/posts/')]
        public function index(): void {}
    }
    PHP;

afterEach(function (): void {
    if (isset($this->lspServer)) {
        lspAttrStop($this->lspServer);
    }

    if (isset($this->lspProject)) {
        removeIntegrationProject($this->lspProject);
    }
});

it('offers middleware classes and route paths through the running language server', function (): void {
    $this->lspProject = lspAttrProject();
    $this->lspServer = lspAttrStart($this->lspProject);
    lspAttrInitialize($this->lspServer);

    $text = LSP_ATTR_MIDDLEWARE_DOCUMENT;
    $items = lspAttrComplete($this->lspServer, 2, $text, 'Middleware(Audit');
    $labels = array_column($items, 'label');

    expect($labels)
        ->toContain('AuditMiddleware', 'StrictAuditMiddleware')
        ->not->toContain('ValidSignatureMiddleware');

    $applied = lspAttrApply($text, $items[array_search('AuditMiddleware', $labels, true)]);

    expect($applied)
        ->toContain("use App\\Posts\\Middleware\\AuditMiddleware;\n")
        ->toContain('#[Middleware(AuditMiddleware::class)]')
        ->and(fn () => token_get_all($applied, TOKEN_PARSE))->not->toThrow(ParseError::class);

    $linked = lspAttrComplete($this->lspServer, 3, str_replace('Audit)]', 'Valid)]', $text), 'Middleware(Valid');

    expect(array_column($linked, 'label'))->toContain('ValidSignatureMiddleware');

    $paths = lspAttrComplete($this->lspServer, 4, str_replace("'/posts/'", "'/po'", $text), "Get('/po");
    $nested = lspAttrComplete($this->lspServer, 5, $text, "Get('/posts/");

    expect(array_column($paths, 'label'))->toBe(['/posts'])
        ->and(array_column($nested, 'label'))->toBe(['/posts/{id}']);
});

it('offers nothing in a comment through the running language server', function (): void {
    $this->lspProject = lspAttrProject();
    $this->lspServer = lspAttrStart($this->lspProject);
    lspAttrInitialize($this->lspServer);

    $code = LSP_ATTR_MIDDLEWARE_DOCUMENT;
    $line = str_replace('#[Middleware(Audit)]', '// #[Middleware(Audit)]', $code);
    $block = str_replace('#[Middleware(Audit)]', "/*\n * #[Middleware(Audit)]\n */", $code);

    $inCode = lspAttrComplete($this->lspServer, 2, $code, 'Middleware(Audit');
    $inLineComment = lspAttrComplete($this->lspServer, 3, $line, 'Middleware(Audit');
    $inBlockComment = lspAttrComplete($this->lspServer, 4, $block, 'Middleware(Audit');

    expect(array_column($inCode, 'label'))->toContain('AuditMiddleware')
        ->and($inLineComment)->toBeEmpty()
        ->and($inBlockComment)->toBeEmpty();
});

/**
 * Runs `marko <command>` in the project and gives back its exit code and output.
 *
 * @return array{exitCode: int, output: string}
 */
function lspAttrRunCommand(
    string $project,
    string $command,
): array {
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/packages/cli/bin/marko', $command, '--no-interaction'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $project,
    );

    if (!is_resource($process)) {
        throw new RuntimeException("Could not start marko $command.");
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exitCode' => proc_close($process), 'output' => $output];
}

/**
 * @return array<string, mixed>
 */
function lspAttrReadIndex(
    string $project,
): array {
    return unserialize((string) file_get_contents("$project/.marko/index.cache"), ['allowed_classes' => true]);
}

it('rebuilds an index file in an older format before it answers', function (): void {
    $this->lspProject = lspAttrProject();
    $built = lspAttrRunCommand($this->lspProject, 'indexer:rebuild');
    $index = lspAttrReadIndex($this->lspProject);

    expect($built['exitCode'])->toBe(0)
        ->and($index['format'])->toBe(7)
        ->and($index['middleware'])->not->toBeEmpty();

    $index['format'] = 5;
    unset($index['middleware']);
    file_put_contents("$this->lspProject/.marko/index.cache", serialize($index));

    expect(lspAttrReadIndex($this->lspProject))->not->toHaveKey('middleware');

    $this->lspServer = lspAttrStart($this->lspProject);
    lspAttrInitialize($this->lspServer);
    $items = lspAttrComplete($this->lspServer, 2, LSP_ATTR_MIDDLEWARE_DOCUMENT, 'Middleware(Audit');

    expect(array_column($items, 'label'))->toContain('AuditMiddleware', 'StrictAuditMiddleware')
        ->and(lspAttrReadIndex($this->lspProject)['format'])->toBe(7);
});
