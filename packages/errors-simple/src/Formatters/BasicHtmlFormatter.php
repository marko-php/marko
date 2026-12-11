<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple\Formatters;

use Marko\Errors\ErrorReport;
use Marko\ErrorsSimple\CodeSnippetExtractor;
use Marko\ErrorsSimple\Environment;
use Throwable;

class BasicHtmlFormatter
{
    public const string CONTENT_TYPE = 'text/html; charset=UTF-8';

    public function __construct(
        private Environment $environment,
        private CodeSnippetExtractor $extractor,
    ) {}

    public function format(
        ErrorReport $report,
    ): string {
        if ($this->environment->isProduction()) {
            return $this->formatProduction();
        }

        return $this->formatDevelopment($report);
    }

    private function formatProduction(): string
    {
        return <<<'HTML'
<!DOCTYPE html>
<html>
<head>
</head>
<body>
<h1>Error</h1>
<p>An error occurred</p>
</body>
</html>
HTML;
    }

    private function formatDevelopment(
        ErrorReport $report,
    ): string {
        $exceptionClass = $this->escape($report->throwable::class);
        $message = $this->formatInlineCode($this->escape($report->message));
        $file = $this->escape($report->file);
        $line = $report->line;
        $stackTraceHtml = $this->formatStackTrace($report->trace);
        $codeSnippetHtml = $this->formatCodeSnippet($report->file, $line);
        $contextHtml = $this->formatContext($report->context);
        $suggestionHtml = $this->formatSuggestion($report->suggestion);
        $previousHtml = $this->formatPrevious($report->previous);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<style>
    * { box-sizing: border-box; }
    body {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        padding: 20px;
        background: #f5f5f5;
        margin: 0;
        line-height: 1.5;
    }
    h1 { color: #c00; margin: 0 0 12px 0; font-size: 1.4em; word-break: break-word; }
    .message { font-size: 1.2em; margin: 0; color: #333; }
    .section { margin-bottom: 28px; }
    .callout {
        border-left: 4px solid #1a73e8;
        padding: 16px;
        margin-bottom: 28px;
        background: #e8f4fd;
    }
    .callout-neutral {
        background: #f8f8f8;
        border-left-color: #888;
    }
    .callout-neutral .callout-label { color: #555; }
    .callout-label {
        font-weight: 700;
        font-size: 1.1em;
        color: #1a73e8;
        margin-bottom: 6px;
    }
    .callout-text { color: #333; font-size: 1em; margin: 0; }
    .callout-text code {
        font-family: "SF Mono", Monaco, "Cascadia Code", monospace;
        font-size: 0.9em;
        background: #f0f0f0;
        padding: 2px 6px;
        border-radius: 3px;
    }
    .callout-text ul { margin: 8px 0; padding-left: 24px; }
    .callout-text li { margin: 4px 0; }
    .code-wrapper {
        border: 1px solid #ddd;
        border-radius: 4px;
        overflow: hidden;
        margin-top: 12px;
    }
    .code-header {
        font-family: "SF Mono", Monaco, "Cascadia Code", monospace;
        font-size: 14px;
        font-weight: normal;
        background: #e8e8e8;
        padding: 8px 12px;
        color: #555;
        border-bottom: 1px solid #ddd;
    }
    .code-block {
        font-family: "SF Mono", Monaco, "Cascadia Code", monospace;
        font-size: 14px;
        font-weight: normal;
        color: #555;
        background: #fff;
        padding: 12px;
        overflow-x: auto;
        line-height: 2.0;
        border: 1px solid #ddd;
        border-radius: 4px;
        margin-top: 12px;
        white-space: pre;
    }
    .code-wrapper .code-block {
        border: none;
        border-radius: 0;
        margin-top: 0;
    }
    .code-block .line-number {
        display: inline-block;
        width: 36px;
        color: #999;
        text-align: right;
        margin-right: 12px;
        user-select: none;
    }
    .code-block .error-line { background: #fee; font-weight: bold !important; color: #000 !important; }
    .stack-trace { margin: 0; white-space: pre; font-size: 14px; font-weight: normal; line-height: 1.8; }
    .stack-frame { display: block; padding: 3px 0; }
    .stack-frame:hover { background: #f0f0f0; }
    .stack-index { display: inline-block; width: 24px; color: #999; }
    .stack-location { color: #555; }
    .stack-call { color: #555; margin-left: 12px; }
    .previous-exception {
        background: #fff8e6;
        border-left: 4px solid #f59e0b;
        padding: 16px;
    }
    .previous-exception .callout-label { color: #b45309; }
    .debug-details { margin-bottom: 28px; }
    .debug-details summary {
        cursor: pointer;
        font-weight: 600;
        color: #555;
        padding: 8px 0;
        user-select: none;
    }
    .debug-details summary:hover { color: #333; }
    .debug-details[open] summary { margin-bottom: 12px; }
    .copy-btn {
        position: fixed;
        top: 16px;
        right: 16px;
        background: #fff;
        border: 1px solid #ccc;
        border-radius: 6px;
        padding: 8px;
        cursor: pointer;
        z-index: 100;
        line-height: 1;
        transition: background 0.15s;
    }
    .copy-btn:hover { background: #e8e8e8; }
    .copy-btn svg { display: block; width: 20px; height: 20px; fill: none; stroke: #555; stroke-width: 2; }
    .copy-btn.copied { background: #d4edda; border-color: #a3d9b1; }
    .copy-btn.copied .icon-copy { display: none; }
    .copy-btn .icon-check { display: none; }
    .copy-btn.copied .icon-check { display: block; stroke: #28a745; }
</style>
</head>
<body>
<div class="container">
    <div class="section">
        <h1>$exceptionClass</h1>
        <p class="message"><strong>Error:</strong> $message</p>
    </div>
    $contextHtml
    $suggestionHtml
    <details class="debug-details">
        <summary>Details</summary>
        $codeSnippetHtml
        $stackTraceHtml
    </details>
    $previousHtml
</div>
<button class="copy-btn" id="copy-md" title="Copy as Markdown">
<svg class="icon-copy" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
<svg class="icon-check" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
</button>
<script>
(function(){var btns=document.querySelectorAll('#copy-md');var b=btns[btns.length-1];if(!b||b.dataset.bound)return;b.dataset.bound='1';var i=btns.length-1;while(i-->0)btns[i].remove();
b.addEventListener('click',function(){var md=buildMarkdown();if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(md).then(function(){b.classList.add('copied');b.title='Copied!';setTimeout(function(){b.classList.remove('copied');b.title='Copy as Markdown'},1000)})}else{var t=document.createElement('textarea');t.value=md;t.style.position='fixed';t.style.opacity='0';document.body.appendChild(t);t.select();document.execCommand('copy');document.body.removeChild(t);b.classList.add('copied');b.title='Copied!';setTimeout(function(){b.classList.remove('copied');b.title='Copy as Markdown'},1000)}});
function buildMarkdown(){var N='\\n';var H='## ';var s=[];var h1=document.querySelector('h1');if(h1)s.push('# '+h1.textContent);var msg=document.querySelector('.message');if(msg)s.push(H+'Error'+N+msg.textContent.replace(/^Error:\\s*/,''));var cals=document.querySelectorAll('.callout:not(.callout-neutral):not(.previous-exception)');cals.forEach(function(c){var l=c.querySelector('.callout-label');var t=c.querySelector('.callout-text');if(l&&t){s.push(H+l.textContent+N+t.textContent)}});var det=document.querySelector('.debug-details');if(det){var wh=det.querySelector('.callout-neutral .callout-label');if(wh&&wh.textContent==='Where it happens'){var ch=det.querySelector('.code-header');if(ch)s.push(H+'Where it happens'+N+ch.textContent);var cb=det.querySelector('.code-wrapper .code-block');if(cb){var lines=[];cb.querySelectorAll('div').forEach(function(d){var ln=d.querySelector('.line-number');var code=d.textContent;if(ln)code=code.replace(ln.textContent,'').trim();lines.push(code)});if(lines.length)s.push('```'+N+lines.join(N)+N+'```')}}var st=det.querySelector('.stack-trace');if(st){s.push(H+'Stack trace');var frames=[];st.querySelectorAll('.stack-frame').forEach(function(f){var i=f.querySelector('.stack-index');var loc=f.querySelector('.stack-location');var call=f.querySelector('.stack-call');if(i&&loc)frames.push(i.textContent+loc.textContent+(call?call.textContent:''))});if(frames.length)s.push(frames.join(N))}}var prev=document.querySelector('.previous-exception');if(prev){var pl=prev.querySelector('.callout-label');var pt=prev.querySelector('.callout-text');if(pl&&pt)s.push(H+pl.textContent+N+pt.textContent)}return s.join(N+N)}})();
</script>
</body>
</html>
HTML;
    }

    private function escape(
        string $value,
    ): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function formatStackTrace(
        array $trace,
    ): string {
        $frames = '';
        foreach ($trace as $index => $frame) {
            $file = $this->escape($frame['file'] ?? '[internal]');
            $traceLine = $frame['line'] ?? 0;
            $class = $this->escape($frame['class'] ?? '');
            $type = $this->escape($frame['type'] ?? '');
            $function = $this->escape($frame['function'] ?? '');
            $call = $class . $type . $function . '()';

            $frames .= "<span class=\"stack-frame\"><span class=\"stack-index\">$index</span><span class=\"stack-location\">$file:$traceLine</span><span class=\"stack-call\">$call</span></span>";
        }

        return <<<HTML
<div class="callout callout-neutral">
    <div class="callout-label">Stack trace</div>
    <div class="code-block"><div class="stack-trace">$frames</div></div>
</div>
HTML;
    }

    private function formatCodeSnippet(
        string $file,
        int $errorLine,
    ): string {
        $snippet = $this->extractor->extract($file, $errorLine);

        if (empty($snippet['lines'])) {
            return '';
        }

        $escapedFile = $this->escape($file);
        $lines = '';
        foreach ($snippet['lines'] as $lineNumber => $code) {
            $isErrorLine = $lineNumber === $snippet['errorLine'];
            $lineClass = $isErrorLine ? ' class="error-line"' : '';
            $escapedCode = $this->escape($code);
            $lines .= "<div$lineClass><span class=\"line-number\">$lineNumber</span>$escapedCode</div>";
        }

        return <<<HTML
<div class="callout callout-neutral">
    <div class="callout-label">Where it happens</div>
    <div class="code-wrapper"><div class="code-header">$escapedFile:$errorLine</div><div class="code-block">$lines</div></div>
</div>
HTML;
    }

    private function formatContext(
        string $context,
    ): string {
        if ($context === '') {
            return '';
        }

        $formatted = $this->formatInlineCode($this->escape($context));

        return <<<HTML
<div class="callout">
    <div class="callout-label">What is happening</div>
    <p class="callout-text">$formatted</p>
</div>
HTML;
    }

    private function formatSuggestion(
        string $suggestion,
    ): string {
        if ($suggestion === '') {
            return '';
        }

        $formatted = $this->formatSuggestionText($suggestion);

        return <<<HTML
<div class="callout">
    <div class="callout-label">How to fix it</div>
    <div class="callout-text">$formatted</div>
</div>
HTML;
    }

    /**
     * Format suggestion text with simple markdown-like syntax.
     *
     * Supports:
     * - `code` → <code>code</code>
     * - Lines starting with "- " → <ul><li>...</li></ul>
     * - Newlines → <br> (for non-list content)
     */
    private function formatSuggestionText(
        string $text,
    ): string {
        $lines = explode("\n", $text);
        $result = [];
        $inList = false;

        foreach ($lines as $line) {
            $trimmed = $line;

            // Check if line is a list item
            if (str_starts_with($trimmed, '- ')) {
                if (!$inList) {
                    $result[] = '<ul>';
                    $inList = true;
                }
                $itemContent = substr($trimmed, 2);
                $itemContent = $this->formatInlineCode($this->escape($itemContent));
                $result[] = "<li>$itemContent</li>";
            } else {
                if ($inList) {
                    $result[] = '</ul>';
                    $inList = false;
                }

                if ($trimmed === '') {
                    $result[] = '<br>';
                } else {
                    $formatted = $this->formatInlineCode($this->escape($trimmed));
                    $result[] = "<p style=\"margin: 0 0 4px 0;\">$formatted</p>";
                }
            }
        }

        if ($inList) {
            $result[] = '</ul>';
        }

        return implode("\n", $result);
    }

    /**
     * Convert `code` to <code>code</code>.
     */
    private function formatInlineCode(
        string $text,
    ): string {
        return preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
    }

    private function formatPrevious(
        ?Throwable $previous,
    ): string {
        if (!$previous instanceof Throwable) {
            return '';
        }

        $class = $this->escape($previous::class);
        $message = $this->escape($previous->getMessage());

        return <<<HTML
<div class="callout previous-exception">
    <div class="callout-label">Caused by</div>
    <p class="callout-text"><strong>$class</strong><br>$message</p>
</div>
HTML;
    }
}
