<?php

declare(strict_types=1);

use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Core\Support\JsonEncoder;

describe('RememberTokenRecord', function (): void {
    it('leaves the validator hash of a remember token record out of json', function (): void {
        $record = new RememberTokenRecord(
            guard: 'web',
            userId: 7,
            selector: 'abc123',
            validatorHash: 'secret-validator-hash',
            expiresAt: new DateTimeImmutable('2026-12-18T09:30:00+00:00'),
            userAgent: 'Firefox',
        );

        $plain = '{"guard":"web","userId":7,"selector":"abc123",'
            . '"expiresAt":{"date":"2026-12-18 09:30:00.000000","timezone_type":1,"timezone":"+00:00"},"userAgent":"Firefox"}';
        $encoded = '{"guard":"web","userId":7,"selector":"abc123",'
            . '"expiresAt":"2026-12-18T09:30:00+00:00","userAgent":"Firefox"}';

        expect(json_encode($record, JSON_THROW_ON_ERROR))->toBe($plain)
            ->and(JsonEncoder::encode($record))->toBe($encoded)
            ->and($record->validatorHash)->toBe('secret-validator-hash');
    });
});
