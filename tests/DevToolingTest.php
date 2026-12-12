<?php

declare(strict_types=1);

it('lets php-cs-fixer run on PHP versions newer than the syntax it supports', function (): void {
    $config = require dirname(__DIR__) . '/.php-cs-fixer.php';

    expect($config->getUnsupportedPhpVersionAllowed())->toBeTrue();
});

it('requires a phpstan release whose turbo extension loads on PHP 8.6', function (): void {
    $composer = json_decode(
        (string) file_get_contents(dirname(__DIR__) . '/composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($composer['require-dev']['phpstan/phpstan'])->toBe('^2.3.7');
});

it('starts phpstan without a PHP startup warning', function (): void {
    $root = dirname(__DIR__);
    $process = proc_open(
        [PHP_BINARY, 'vendor/bin/phpstan', '--version'],
        [
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ],
        $pipes,
        $root,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start phpstan');
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    expect(str_contains($output, 'PHPStan'))->toBeTrue($output)
        ->and(str_contains($output, 'PHP Startup'))->toBeFalse($output);
});

/**
 * @return array<string, string>
 */
function composerScripts(): array
{
    $composer = json_decode(
        (string) file_get_contents(dirname(__DIR__) . '/composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    return $composer['scripts'];
}

it('leaves the package-apps group out of composer test', function (): void {
    $script = composerScripts()['test'];

    expect(str_contains($script, '--exclude-group=integration-destructive'))->toBeTrue($script)
        ->and(str_contains($script, '--exclude-group=package-apps'))->toBeTrue($script);
});

it('runs only the package-apps group with composer test:packages', function (): void {
    $script = composerScripts()['test:packages'];

    expect(str_contains($script, '--group=package-apps'))->toBeTrue($script)
        ->and(str_contains($script, '--parallel'))->toBeTrue($script)
        ->and(str_contains($script, '--passthru-php="-d memory_limit=2G"'))->toBeTrue($script);
});

it('keeps the package-apps group in composer test:all', function (): void {
    expect(str_contains(composerScripts()['test:all'], '--exclude-group'))->toBeFalse();
});
