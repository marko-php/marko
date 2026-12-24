<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsAdvanced\Tests\Fixtures\OutputSafeAdvancedErrorHandler;
use Marko\ErrorsSimple\CodeSnippetExtractor;
use Marko\ErrorsSimple\Environment;
use Marko\ErrorsSimple\Formatters\BasicHtmlFormatter;
use Marko\ErrorsSimple\Formatters\TextFormatter;
use Marko\ErrorsSimple\SimpleErrorHandler;
use Marko\ErrorsSimple\Tests\Fixtures\RecordingDeprecationLog;
use Marko\Testing\Fake\FakeClock;

describe('Integration with marko/errors-simple', function () {
    it('can use BasicHtmlFormatter as fallback', function () {
        // Create a formatter that throws to trigger fallback
        $failingFormatter = new class () implements FormatterInterface
        {
            public function format(
                ErrorReport $report,
            ): string {
                throw new RuntimeException('Formatter failed');
            }
        };

        $environment = new Environment(
            'apache',
            ['MARKO_ENV' => 'development'],
        );

        $handler = new OutputSafeAdvancedErrorHandler(
            new FakeClock(),
            new RecordingDeprecationLog(),
            $environment,
            $failingFormatter,
        );

        $report = ErrorReport::fromThrowable(
            new Exception('Test error'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // BasicHtmlFormatter from errors-simple provides the fallback
        // It outputs simpler HTML without dark mode CSS
        expect($output)->toContain('<!DOCTYPE html>')
            ->and($output)->toContain('Test error')
            ->and($output)->not->toContain('prefers-color-scheme: dark');
    });

    it('can use TextFormatter from errors-simple', function () {
        $environment = new Environment(
            'cli',
            ['MARKO_ENV' => 'development'],
        );

        $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog(), $environment);

        $report = ErrorReport::fromThrowable(
            new Exception('CLI test error'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // TextFormatter from errors-simple is used in CLI mode
        expect($output)->toContain('CLI test error')
            ->and($output)->toContain('Stack Trace:')
            ->and($output)->not->toContain('<html');
    });

    it('packages can coexist', function () {
        // errors-advanced depends on errors-simple and uses its classes
        $composerJsonPath = dirname(__DIR__, 2) . '/composer.json';
        $composerJson = json_decode(file_get_contents($composerJsonPath), true);

        // Verify dependency on errors-simple
        expect($composerJson['require'])->toHaveKey('marko/errors-simple');

        // Can instantiate classes from both packages
        $environment = new Environment();
        $simpleHandler = new SimpleErrorHandler($environment, new FakeClock(), new RecordingDeprecationLog());
        $advancedHandler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog());

        expect($simpleHandler)->toBeInstanceOf(ErrorHandlerInterface::class)
            ->and($advancedHandler)->toBeInstanceOf(ErrorHandlerInterface::class);

        // AdvancedErrorHandler internally uses errors-simple classes
        $cliEnvironment = new Environment(
            'cli',
            ['MARKO_ENV' => 'development'],
        );
        $codeExtractor = new CodeSnippetExtractor();
        $textFormatter = new TextFormatter(
            $cliEnvironment,
            $codeExtractor,
        );
        $basicHtmlFormatter = new BasicHtmlFormatter($cliEnvironment, $codeExtractor);

        // All classes can be instantiated and work together
        expect($textFormatter)->toBeInstanceOf(TextFormatter::class)
            ->and($basicHtmlFormatter)->toBeInstanceOf(BasicHtmlFormatter::class);

        // Can format the same error with different formatters
        $report = ErrorReport::fromThrowable(
            new Exception('Coexistence test'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        $textOutput = $textFormatter->format($report);
        $htmlOutput = $basicHtmlFormatter->format($report);

        expect($textOutput)->toContain('Coexistence test')
            ->and($htmlOutput)->toContain('Coexistence test');
    });
});
