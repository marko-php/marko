<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced;

use Marko\Core\Environment\AppEnvironment;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;
use Throwable;

class PrettyHtmlFormatter implements FormatterInterface
{
    /**
     * The environment defaults to one that reads the real MARKO_ENV/APP_ENV, so
     * an unset or non-development environment renders the safe generic page.
     */
    public function __construct(
        private ?SyntaxHighlighter $highlighter = null,
        private readonly AppEnvironment $environment = new AppEnvironment(),
        private ?RequestDataCollector $requestCollector = null,
        private readonly int $contextLines = 3,
    ) {
        $this->highlighter ??= new SyntaxHighlighter();
        $this->requestCollector ??= new RequestDataCollector();
    }

    public function format(
        ErrorReport $report,
    ): string {
        if ($this->isProduction()) {
            return $this->formatProduction();
        }

        return $this->formatDevelopment($report);
    }

    /**
     * Matches marko/errors-simple: anything that is not a development
     * environment (development, dev, local) hides error details.
     */
    private function isProduction(): bool
    {
        return !$this->environment->isDevelopment();
    }

    private function formatProduction(): string
    {
        $css = $this->getEmbeddedCss();

        return <<<HTML
<!DOCTYPE html>
<html lang="">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Error</title>
<style>$css</style>
</head>
<body>
<p class="message">An error occurred. Please try again later.</p>
</body>
</html>
HTML;
    }

    private function formatDevelopment(
        ErrorReport $report,
    ): string {
        $message = $this->escapeAndLinkifyUrls($report->message);
        $file = $this->escape($report->file);
        $line = $report->line;
        $codeSnippet = $this->formatCodeSnippet($report->file, $report->line);
        $css = $this->getEmbeddedCss();
        $stackTrace = $this->formatStackTrace($report->trace);
        $requestData = $this->formatRequestData();
        $previousException = $this->formatPreviousException($report->previous);
        $contextBlock = $report->context !== ''
            ? '<p class="context">' . $this->escapeAndLinkifyUrls($report->context) . '</p>'
            : '';
        $suggestionBlock = $report->suggestion !== ''
            ? '<p class="suggestion">' . $this->escapeAndLinkifyUrls($report->suggestion) . '</p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Error</title>
<style>$css</style>
</head>
<body>
<p class="message">$message</p>
$contextBlock
$suggestionBlock
<p class="location">$file:$line</p>
<pre class="code-snippet"><code>$codeSnippet</code></pre>
<div class="stack-trace">$stackTrace</div>
$previousException
<div class="request-data">$requestData</div>
</body>
</html>
HTML;
    }

    /** @noinspection CssUnusedSymbol - selectors used in HTML heredocs */
    private function getEmbeddedCss(): string
    {
        $syntaxCss = $this->highlighter->getCss();

        return <<<CSS
body { font-family: sans-serif; padding: 20px; background: #f5f5f5; }
.message { font-size: 1.2em; color: #333; }
.context { color: #555; white-space: pre-wrap; }
.suggestion { color: #555; white-space: pre-wrap; }
.location { color: #666; }
.code-snippet { background: #fff; padding: 10px; border: 1px solid #ddd; overflow-x: auto; }
$syntaxCss
@media (prefers-color-scheme: dark) {
body { background: #1e1e1e; color: #d4d4d4; }
.message { color: #d4d4d4; }
.context { color: #b0b0b0; }
.suggestion { color: #b0b0b0; }
.location { color: #9cdcfe; }
.code-snippet { background: #252526; border-color: #3c3c3c; }
}
@media (max-width: 768px) {
body { padding: 10px; }
.message { font-size: 1em; }
.location { word-break: break-all; }
.code-snippet { font-size: 0.85em; }
}
CSS;
    }

    private function formatCodeSnippet(
        string $file,
        int $errorLine,
    ): string {
        if (!is_readable($file)) {
            return '';
        }

        $code = file_get_contents($file);

        if ($code === false) {
            return '';
        }

        return $this->highlighter->highlightWithContext($code, $errorLine, $this->contextLines);
    }

    private function escape(
        string $value,
    ): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function escapeAndLinkifyUrls(
        string $value,
    ): string {
        $pattern = '/(https?:\/\/[^\s<>"\']+)/';
        $parts = preg_split($pattern, $value, -1, PREG_SPLIT_DELIM_CAPTURE);

        $output = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $output .= htmlspecialchars($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } else {
                $trailing = '';
                while (
                    (string) $part !== ''
                    && in_array($part[-1], ['.', ',', ';', ':', '!', '?', ')', ']'], true)
                ) {
                    $trailing = $part[-1] . $trailing;
                    $part = substr($part, 0, -1);
                }
                $escapedUrl = htmlspecialchars($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $output .= "<a href=\"$escapedUrl\" target=\"_blank\" rel=\"noopener noreferrer\">$escapedUrl</a>";
                $output .= htmlspecialchars($trailing, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $output;
    }

    /**
     * @param array<int, array<string, mixed>> $trace
     */
    private function formatStackTrace(
        array $trace,
    ): string {
        $frames = [];

        foreach ($trace as $frame) {
            $frames[] = $this->formatStackFrame($frame);
        }

        return implode("\n", $frames);
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function formatStackFrame(
        array $frame,
    ): string {
        $file = $frame['file'] ?? '';
        $line = $frame['line'] ?? 0;
        $function = $this->formatFunctionName($frame);
        $escapedFile = $this->escape($file ?: '[internal function]');
        $codeSnippet = $this->formatCodeSnippet($file, $line);

        return <<<HTML
<div class="stack-frame">
<span class="frame-function">$function</span>
<span class="frame-location">$escapedFile:$line</span>
<pre class="frame-code"><code>$codeSnippet</code></pre>
</div>
HTML;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function formatFunctionName(
        array $frame,
    ): string {
        $function = $frame['function'] ?? '';
        $class = $frame['class'] ?? '';
        $type = $frame['type'] ?? '';

        if ($class !== '') {
            return $this->escape($class . $type . $function . '()');
        }

        if ($function !== '') {
            return $this->escape($function . '()');
        }

        return '{main}';
    }

    private function formatRequestData(): string
    {
        $data = $this->requestCollector->collect();
        $method = $this->escape($data['method']);
        $uri = $this->escape($data['uri']);
        $headers = $this->formatKeyValueTable($data['headers'], 'Headers');
        $query = $this->formatKeyValueTable($data['query'], 'Query Parameters');
        $post = $this->formatKeyValueTable($data['post'], 'POST Data');
        $server = $this->formatServerInfo($data['server']);

        return <<<HTML
<div class="request-info">
<h3>Request</h3>
<p><strong>$method</strong> $uri</p>
$headers
$query
$post
</div>
$server
HTML;
    }

    /**
     * @param array<string, string> $server
     */
    private function formatServerInfo(
        array $server,
    ): string {
        $phpVersion = $this->escape($server['php_version'] ?? '');
        $software = $this->escape($server['software'] ?? '');
        $name = $this->escape($server['name'] ?? '');

        $softwareHtml = $software !== '' ? "<p><strong>Server Software:</strong> $software</p>" : '';
        $nameHtml = $name !== '' ? "<p><strong>Server Name:</strong> $name</p>" : '';

        return <<<HTML
<div class="environment-info">
<h3>Environment</h3>
<p><strong>PHP Version:</strong> $phpVersion</p>
$softwareHtml
$nameHtml
</div>
HTML;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function formatKeyValueTable(
        array $data,
        string $title,
    ): string {
        if (empty($data)) {
            return '';
        }

        $rows = [];
        foreach ($data as $key => $value) {
            $escapedKey = $this->escape((string) $key);
            $escapedValue = $this->escape($this->stringifyValue($value));
            $rows[] = "<tr><td>$escapedKey</td><td>$escapedValue</td></tr>";
        }

        $tableRows = implode("\n", $rows);

        return <<<HTML
<div class="data-section">
<h4>$title</h4>
<table class="data-table">
$tableRows
</table>
</div>
HTML;
    }

    /**
     * Request data can be nested (?filter[status]=x), so non-scalar values
     * are rendered as JSON rather than cast to string.
     */
    private function stringifyValue(
        mixed $value,
    ): string {
        if (
            is_scalar($value)
            || $value === null
        ) {
            return (string) $value;
        }

        $json = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        return $json === false ? get_debug_type($value) : $json;
    }

    private function formatPreviousException(
        ?Throwable $previous,
    ): string {
        if (!$previous instanceof Throwable) {
            return '';
        }

        $message = $this->escape($previous->getMessage());
        $file = $this->escape($previous->getFile());
        $line = $previous->getLine();
        $codeSnippet = $this->formatCodeSnippet($previous->getFile(), $line);

        return <<<HTML
<div class="previous-exception">
<h3>Previous Exception</h3>
<p class="message">$message</p>
<p class="location">$file:$line</p>
<pre class="code-snippet"><code>$codeSnippet</code></pre>
</div>
HTML;
    }
}
