<?php

declare(strict_types=1);

use Marko\Authentication\PasswordReset\PasswordResetTokenRecord;
use Marko\Core\Support\JsonEncoder;

describe('PasswordResetTokenRecord', function (): void {
    it('leaves the hash of a password reset token record out of json', function (): void {
        $record = new PasswordResetTokenRecord(
            tokenHash: 'secret-token-hash',
            createdAt: new DateTimeImmutable('2026-12-18T09:30:00+00:00'),
        );

        $plain = '{"createdAt":{"date":"2026-12-18 09:30:00.000000","timezone_type":1,"timezone":"+00:00"}}';
        $encoded = '{"createdAt":"2026-12-18T09:30:00+00:00"}';

        expect(json_encode($record, JSON_THROW_ON_ERROR))->toBe($plain)
            ->and(JsonEncoder::encode($record))->toBe($encoded)
            ->and($record->tokenHash)->toBe('secret-token-hash');
    });
});
