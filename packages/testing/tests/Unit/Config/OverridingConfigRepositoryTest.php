<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Testing\Config\OverridingConfigRepository;

describe('OverridingConfigRepository', function (): void {
    it('returns an override for its key and the inner value for every other key', function (): void {
        $repository = new OverridingConfigRepository(
            new ConfigRepository([
                'encryption' => ['key' => '', 'cipher' => 'aes-256-gcm'],
                'app' => ['name' => 'Marko'],
            ]),
            ['encryption.key' => 'override'],
        );

        expect($repository->get('encryption.key'))->toBe('override')
            ->and($repository->getString('encryption.key'))->toBe('override')
            ->and($repository->has('encryption.key'))->toBeTrue()
            ->and($repository->get('encryption.cipher'))->toBe('aes-256-gcm')
            ->and($repository->get('app.name'))->toBe('Marko')
            ->and($repository->has('app.missing'))->toBeFalse();
    });

    it('writes an override into the parent array', function (): void {
        $repository = new OverridingConfigRepository(
            new ConfigRepository([
                'encryption' => ['key' => '', 'cipher' => 'aes-256-gcm'],
                'database' => [
                    'connections' => [
                        'read' => [
                            ['host' => 'a', 'database' => 'app'],
                            ['host' => 'b', 'database' => 'app'],
                        ],
                    ],
                ],
            ]),
            [
                'encryption.key' => 'override',
                'database.connections.read.0.database' => 'app_test_1',
            ],
        );

        expect($repository->get('encryption'))->toBe(['key' => 'override', 'cipher' => 'aes-256-gcm'])
            ->and($repository->getArray('encryption'))->toBe(['key' => 'override', 'cipher' => 'aes-256-gcm'])
            ->and($repository->all()['encryption']['key'])->toBe('override')
            ->and($repository->get('database.connections.read'))->toBe([
                ['host' => 'a', 'database' => 'app_test_1'],
                ['host' => 'b', 'database' => 'app'],
            ])
            ->and($repository->get('database.connections.read.0.database'))->toBe('app_test_1');
    });
});
