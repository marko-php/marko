<?php

declare(strict_types=1);

use Marko\Core\Http\JsonNegotiation;

describe('JsonNegotiation', function (): void {
    it('wants JSON when Accept names application/json or a +json type', function (
        string $accept,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBeTrue();
    })->with([
        'application/json' => ['application/json'],
        'problem+json' => ['application/problem+json'],
    ]);

    it('matches media types without regard to case', function (
        string $accept,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBeTrue();
    })->with([
        'mixed case' => ['Application/JSON'],
        'upper case' => ['APPLICATION/PROBLEM+JSON'],
    ]);

    it('does not match a type that only contains application/json', function (
        string $accept,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBeFalse();
    })->with([
        'json-seq' => ['application/json-seq'],
        'json suffix continued' => ['application/x+jsonx'],
    ]);

    it('ignores a type refused with q=0', function (
        string $accept,
        ?string $contentType,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBeFalse();
    })->with([
        'refused' => ['application/json;q=0', 'application/json'],
        'refused before a wildcard' => ['application/json;q=0, */*', 'application/json'],
        'parameter before q, spaces and case' => ['application/json;charset=utf-8; Q = 0', null],
        'refused +json' => ['application/problem+json;q=0.0', null],
    ]);

    it('falls back to the Content-Type when Accept is missing or empty', function (
        ?string $accept,
        ?string $contentType,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBe($expected);
    })->with([
        'missing, json' => [null, 'application/json', true],
        'empty, json' => ['', 'application/json', true],
        'commas and spaces, json' => [' , ', 'application/json', true],
        'missing, mixed case' => [null, 'Application/JSON', true],
        'missing, problem+json with charset' => [null, 'application/problem+json; charset=utf-8', true],
        'missing, html' => [null, 'text/html', false],
        'empty, html' => ['', 'text/html', false],
        'missing, form' => [null, 'application/x-www-form-urlencoded', false],
        'empty, form' => ['', 'application/x-www-form-urlencoded', false],
        'missing, json-seq' => [null, 'application/json-seq', false],
        'missing, nothing' => [null, null, false],
        'empty, empty' => ['', '', false],
    ]);

    it('treats Accept */* as no preference and lets the Content-Type decide', function (
        string $accept,
        ?string $contentType,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBe($expected);
    })->with([
        'any, json' => ['*/*', 'application/json; charset=utf-8', true],
        'any with q, json' => ['*/*;q=0.8', 'application/json; charset=utf-8', true],
        'any, form' => ['*/*', 'application/x-www-form-urlencoded', false],
        'any, nothing' => ['*/*', null, false],
        'any refused, json' => ['*/*;q=0', 'application/json', false],
    ]);

    it('picks the format with the highest q value when Accept names HTML and JSON', function (
        string $accept,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBe($expected);
    })->with([
        'html preferred' => ['text/html, application/json;q=0.9', false],
        'json preferred' => ['text/html;q=0.9, application/json', true],
        'xhtml preferred' => ['application/xhtml+xml, application/json;q=0.5', false],
        'highest q of a repeated type counts' => [
            'application/json;q=0.2, text/html;q=0.5, application/json;q=0.8',
            true,
        ],
    ]);

    it('picks JSON when HTML and JSON have the same q value', function (
        string $accept,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBeTrue();
    })->with([
        'default q' => ['text/html, application/json'],
        'same explicit q' => ['text/html;q=0.7, application/json;q=0.7'],
        'json listed first' => ['application/json, text/html'],
    ]);

    it('never lets a wildcard beat a named type', function (
        string $accept,
        ?string $contentType,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBe($expected);
    })->with([
        'html named, wildcard lower' => ['text/html, */*;q=0.8', 'application/json', false],
        'html named, json body' => ['text/html', 'application/json', false],
        'json named low, wildcard high' => ['application/json;q=0.1, */*', null, true],
        'html refused, wildcard' => ['text/html;q=0, */*', 'application/json', true],
        'html refused, form body' => ['text/html;q=0, */*', 'application/x-www-form-urlencoded', false],
    ]);

    it('does not want JSON when Accept names neither HTML nor JSON', function (
        string $accept,
        ?string $contentType,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBe($expected);
    })->with([
        'plain text' => ['text/plain', 'application/json', false],
        'application wildcard' => ['application/*', 'application/json', false],
        'text wildcard' => ['text/*', 'application/json', false],
        'image and wildcard' => ['image/png, */*', 'application/json', true],
        'image and wildcard, form body' => ['image/png, */*', 'application/x-www-form-urlencoded', false],
        'json-seq' => ['application/json-seq', null, false],
    ]);

    it('does not want JSON and does not throw when no format is given', function (
        ?string $accept,
        ?string $contentType,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, $contentType))->toBeFalse();
    })->with([
        'nothing' => [null, null],
        'empty' => ['', ''],
        'only commas' => [',,,', null],
        'only semicolons' => [';;;', ';'],
        'parameters without a type' => [';q=1, ;q=0.5', null],
        'binary junk' => ["\x00\xB1,\xFF;=;=", "\xB1"],
        'q without a value' => ['text/plain;q', null],
        'only a slash' => ['/', '/'],
    ]);

    it('reads a malformed q value as 1', function (
        string $accept,
        bool $expected,
    ): void {
        expect(JsonNegotiation::wantsJson($accept, null))->toBe($expected);
    })->with([
        'not a number' => ['application/json;q=abc', true],
        'no value' => ['application/json;q=', true],
        'above 1 is clamped' => ['application/json;q=5, text/html', true],
        'both above 1 tie after clamping' => ['application/json;q=2, text/html;q=3', true],
        'html not a number beats lower json' => ['text/html;q=abc, application/json;q=0.9', false],
        'below 0 is clamped to refusal' => ['application/json;q=-1', false],
    ]);

    it('reads the headers from server variables', function (
        array $server,
        bool $expected,
    ): void {
        expect(JsonNegotiation::serverWantsJson($server))->toBe($expected);
    })->with([
        'accept json' => [['HTTP_ACCEPT' => 'application/json'], true],
        'content type json' => [['CONTENT_TYPE' => 'application/json'], true],
        'accept html, content type json' => [
            ['HTTP_ACCEPT' => 'text/html', 'CONTENT_TYPE' => 'application/json'],
            false,
        ],
        'accept any, content type json' => [['HTTP_ACCEPT' => '*/*', 'CONTENT_TYPE' => 'application/json'], true],
        'nothing' => [[], false],
    ]);

    it('prefers HTTP_CONTENT_TYPE over CONTENT_TYPE in server variables', function (
        array $server,
        bool $expected,
    ): void {
        expect(JsonNegotiation::serverWantsJson($server))->toBe($expected);
    })->with([
        'only the prefixed one' => [['HTTP_CONTENT_TYPE' => 'application/json'], true],
        'prefixed json wins' => [['HTTP_CONTENT_TYPE' => 'application/json', 'CONTENT_TYPE' => 'text/plain'], true],
        'prefixed form wins' => [['HTTP_CONTENT_TYPE' => 'text/plain', 'CONTENT_TYPE' => 'application/json'], false],
    ]);

    it('treats a server variable that is not a string as missing', function (
        array $server,
        bool $expected,
    ): void {
        expect(JsonNegotiation::serverWantsJson($server))->toBe($expected);
    })->with([
        'array accept' => [['HTTP_ACCEPT' => ['application/json']], false],
        'array accept falls back to content type' => [
            ['HTTP_ACCEPT' => ['text/html'], 'CONTENT_TYPE' => 'application/json'],
            true,
        ],
        'int accept' => [['HTTP_ACCEPT' => 1], false],
        'array content type' => [['CONTENT_TYPE' => ['application/json']], false],
        'array prefixed content type falls back to the plain one' => [
            ['HTTP_CONTENT_TYPE' => ['text/plain'], 'CONTENT_TYPE' => 'application/json'],
            true,
        ],
        'bool content type' => [['CONTENT_TYPE' => true], false],
    ]);
});
