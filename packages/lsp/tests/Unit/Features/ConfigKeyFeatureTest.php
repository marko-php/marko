<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\Lsp\Features\ConfigKeyFeature;

/**
 * @param list<ConfigKeyEntry> $entries
 * @param list<ConfigFileEntry> $files
 */
function makeIndex(
    array $entries,
    array $files = [],
): IndexCache {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($entries, $files) extends IndexCache
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly array $entries,
            private readonly array $files,
        ) {
            // Skip parent constructor
        }

        public function getConfigKeys(): array
        {
            return $this->entries;
        }

        public function getConfigFiles(): array
        {
            return $this->files;
        }
    };
}

/**
 * @param list<string> $openPrefixes
 */
function makeConfigFile(
    string $name,
    array $openPrefixes = [],
): ConfigFileEntry {
    return new ConfigFileEntry($name, 'TestModule', "/config/$name.php", $openPrefixes);
}

/**
 * The keys that a config diagnostic names, for a document with one config getter call per line.
 *
 * @param list<string> $calls the PHP of the calls, for example `$config->getArray('session')`
 * @return list<string>
 */
function reportedConfigKeys(
    ConfigKeyFeature $feature,
    array $calls,
): array {
    $document = "<?php\n" . implode(";\n", $calls) . ";\n";

    return array_map(
        fn (array $diagnostic): string => substr($diagnostic['message'], strlen('Unknown config key: ')),
        $feature->diagnostics($document),
    );
}

function makeEntry(
    string $key,
    string $type = 'string',
    mixed $default = null,
    string $module = 'TestModule',
    string $file = '/config/test.php',
    int $line = 10,
): ConfigKeyEntry {
    return new ConfigKeyEntry($key, $type, $default, $module, $file, $line);
}

it('offers completion for config keys inside getString string literal', function () {
    $index = makeIndex([
        makeEntry('mail.driver'),
        makeEntry('cache.ttl', 'int', 3600),
    ]);
    $feature = new ConfigKeyFeature($index);

    $items = $feature->complete('');

    expect($items)->toHaveCount(2)
        ->and($items[0]['label'])->toBe('mail.driver')
        ->and($items[1]['label'])->toBe('cache.ttl');
});

it('includes documentation and default value in completion item', function () {
    $index = makeIndex([
        makeEntry('mail.driver', 'string', 'smtp', 'Mailer', '/app/config/mail.php', 5),
    ]);
    $feature = new ConfigKeyFeature($index);

    $items = $feature->complete('');

    expect($items)->toHaveCount(1)
        ->and($items[0]['kind'])->toBe(14)
        ->and($items[0]['detail'])->toBe("string = 'smtp'")
        ->and($items[0]['documentation'])->toContain('Mailer')
        ->and($items[0]['documentation'])->toContain('/app/config/mail.php:5')
        ->and($items[0]['insertText'])->toBe('mail.driver');
});

it('resolves goto-definition to the config file and line', function () {
    $index = makeIndex([
        makeEntry('mail.driver', 'string', 'smtp', 'Mailer', '/app/config/mail.php', 7),
    ]);
    $feature = new ConfigKeyFeature($index);

    $result = $feature->gotoDefinition('mail.driver');

    expect($result)->not->toBeNull()
        ->and($result['uri'])->toBe('file:///app/config/mail.php')
        ->and($result['range']['start']['line'])->toBe(6)
        ->and($result['range']['end']['line'])->toBe(6);
});

it('publishes a diagnostic when a config key literal does not exist in the index', function () {
    $index = makeIndex([
        makeEntry('mail.driver'),
    ]);
    $feature = new ConfigKeyFeature($index);

    $doc = '<?php $config->getString(\'unknown.key\');';
    $diagnostics = $feature->diagnostics($doc);

    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]['severity'])->toBe(1)
        ->and($diagnostics[0]['message'])->toBe('Unknown config key: unknown.key')
        ->and($diagnostics[0]['code'])->toBe('marko.config.unknown_key');
});

it('suggests closest-match keys in the diagnostic code action', function () {
    $index = makeIndex([
        makeEntry('mail.driver'),
        makeEntry('mail.host'),
        makeEntry('mail.port'),
        makeEntry('cache.ttl'),
    ]);
    $feature = new ConfigKeyFeature($index);

    $suggestions = $feature->suggestSimilar('mail.drivr');

    expect($suggestions)->toHaveCount(3)
        ->and($suggestions[0])->toBe('mail.driver');
});

it('handles scoped config cascade for multi-tenant keys', function () {
    $index = makeIndex([
        makeEntry('default.mail.driver'),
        makeEntry('default.mail.host'),
    ]);
    $feature = new ConfigKeyFeature($index);

    // scopes.tenant1.mail.driver cascades to default.mail.driver — should NOT produce diagnostic
    $doc = '<?php $config->getString(\'scopes.tenant1.mail.driver\');';
    $diagnostics = $feature->diagnostics($doc);

    expect($diagnostics)->toHaveCount(0);
});

it('filters completion items by dot-prefix typed so far', function () {
    $index = makeIndex([
        makeEntry('mail.driver'),
        makeEntry('mail.host'),
        makeEntry('cache.ttl', 'int', 3600),
    ]);
    $feature = new ConfigKeyFeature($index);

    $items = $feature->complete('mail.');

    expect($items)->toHaveCount(2)
        ->and($items[0]['label'])->toBe('mail.driver')
        ->and($items[1]['label'])->toBe('mail.host');
});

it('reports nothing for a get call on a container or session', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')]));

    $doc = "<?php\n\$container->get('some.service');\n\$this->session->get('cart');\n";

    expect($feature->diagnostics($doc))->toBeEmpty();
});

it('does not check a translator get call against config keys', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')]));

    $doc = <<<'PHP'
        <?php
        use Marko\Translation\Contracts\TranslatorInterface;

        function demo(
            TranslatorInterface $translator,
        ): void {
            $translator->get('messages.welcome');
        }
        PHP;

    expect($feature->diagnostics($doc))->toBeEmpty();
});

it('still reports an unknown key on a property typed ConfigRepositoryInterface', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')]));

    $doc = <<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface;

        class Demo
        {
            private ConfigRepositoryInterface $config;

            public function run(): void
            {
                $this->config->get('unknown.key');
            }
        }
        PHP;
    $diagnostics = $feature->diagnostics($doc);

    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]['message'])->toBe('Unknown config key: unknown.key')
        ->and($diagnostics[0]['range'])->toBe([
            'start' => ['line' => 9, 'character' => 28],
            'end' => ['line' => 9, 'character' => 39],
        ]);
});

it('reports nothing for has calls', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')]));

    $doc = <<<'PHP'
        <?php
        function demo(
            Marko\Config\ConfigRepositoryInterface $config,
        ): void {
            $config->has('feature.optional');
        }
        PHP;

    expect($feature->diagnostics($doc))->toBeEmpty();
});

it('does not report a read of a whole config file or of a section', function () {
    $feature = new ConfigKeyFeature(
        makeIndex(
            [makeEntry('session.lifetime'), makeEntry('mail.from.address')],
            [makeConfigFile('session'), makeConfigFile('mail'), makeConfigFile('vite')],
        ),
    );

    $reported = reportedConfigKeys($feature, [
        '$config->getArray(\'session\')',
        '$config->getArray(\'vite\')',
        '$config->getArray(\'mail.from\')',
        '$config->getArray(\'mail\')',
        '$config->getString(\'mail.cc\')',
        '$config->getString(\'cache\')',
        '$config->getString(\'session.lifetim\')',
    ]);

    expect($reported)->toBe(['mail.cc', 'cache', 'session.lifetim']);
});

it('does not report a scoped read of a key under default or scopes', function () {
    $feature = new ConfigKeyFeature(
        makeIndex([
            makeEntry('store.default.currency'),
            makeEntry('store.default.tax.rate'),
            makeEntry('store.scopes.eu.locale'),
            makeEntry('store.name'),
        ]),
    );

    $reported = reportedConfigKeys($feature, [
        '$config->getString(\'store.currency\')',
        '$config->getString(\'store.tax.rate\')',
        '$config->getString(\'store.locale\')',
        '$config->getString(\'store.name\')',
        '$config->getString(\'store.missing\')',
        '$config->getString(\'other.currency\')',
        '$config->getString(\'store.scopes.currency\')',
    ]);

    expect($reported)->toBe(['store.missing', 'other.currency', 'store.scopes.currency']);
});

it('does not report a key under an open prefix or a dynamic value', function () {
    $feature = new ConfigKeyFeature(
        makeIndex(
            [
                makeEntry('mail.from'),
                makeEntry('mail.from.name'),
                makeEntry('mail.driver', 'dynamic'),
                makeEntry('cache.ttl'),
                makeEntry('store.default.tax', 'array'),
                makeEntry('store.default.mode', 'dynamic'),
            ],
            [
                makeConfigFile('mail', ['mail.from']),
                makeConfigFile('cache'),
                makeConfigFile('queue', ['queue']),
                makeConfigFile('store', ['store.default.tax']),
            ],
        ),
    );

    $reported = reportedConfigKeys($feature, [
        '$config->getString(\'mail.from.address\')',
        '$config->getString(\'mail.from.a.b\')',
        '$config->getString(\'mail.driver.host\')',
        '$config->getString(\'queue.anything.at.all\')',
        '$config->getString(\'store.tax.rate\')',
        '$config->getString(\'store.mode.level\')',
        '$config->getString(\'mail.fromage\')',
        '$config->getString(\'mail.other\')',
        '$config->getString(\'mail.drivers\')',
        '$config->getString(\'cache.tt\')',
        '$config->getString(\'cache.ttl.more\')',
        '$config->getString(\'store.other\')',
    ]);

    expect($reported)->toBe([
        'mail.fromage',
        'mail.other',
        'mail.drivers',
        'cache.tt',
        'cache.ttl.more',
        'store.other',
    ]);
});

it('does not report a key that the document checks with has', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')], [makeConfigFile('mail')]));

    $reported = reportedConfigKeys($feature, [
        '$config->has(\'database.timezone\')',
        '$other->get(\'database.timezone\')',
        '$config->getString(\'database.timezone\')',
        '$config->getString(\'database\')',
        '$config->getString(\'database.timezone.extra\')',
        '$config->getString(\'database.timezones\')',
        '$config->has(\'only.checked\')',
    ]);

    expect($reported)->toBe(['database', 'database.timezone.extra', 'database.timezones']);
});

it('keeps offering completion inside a get call on an untyped receiver', function () {
    $feature = new ConfigKeyFeature(makeIndex([makeEntry('mail.driver')]));

    $lineText = '$session->get(\'ma';

    expect($feature->detectContext($lineText, strlen($lineText)))->toBe('ma');
});
