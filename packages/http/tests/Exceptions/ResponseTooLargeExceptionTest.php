<?php

declare(strict_types=1);

use Marko\Http\Exceptions\HttpException;
use Marko\Http\Exceptions\ResponseTooLargeException;

describe('exceeded', function (): void {
    it('names the limit and status code in the response too large message without a url', function (): void {
        $exception = ResponseTooLargeException::exceeded(65536, 200);

        expect($exception)
            ->toBeInstanceOf(HttpException::class)
            ->and($exception->getMessage())->toContain('65536')
            ->toContain('200')
            ->toContain('max_response_bytes')
            ->not->toContain('http')
            ->and($exception->maxBytes)->toBe(65536)
            ->and($exception->statusCode)->toBe(200)
            ->and($exception->getResponse())->toBeNull();
    });
});
