<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Id\UuidGeneratorInterface;
use Marko\Queue\JobIdGenerator;
use Marko\Testing\Fake\FakeUuidGenerator;

describe('JobIdGenerator', function (): void {
    it('generates RFC 4122 version 4 UUIDs', function (): void {
        $id = new JobIdGenerator()->generate();

        expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
    });

    it('generates a different id on every call', function (): void {
        $generator = new JobIdGenerator();
        $ids = array_map(fn (): string => $generator->generate(), range(1, 100));

        expect(array_unique($ids))->toHaveCount(100);
    });

    it('takes job ids from the injected UUID generator', function (): void {
        $uuidGenerator = new FakeUuidGenerator(uuids: ['11111111-1111-4111-8111-111111111111']);

        expect(new JobIdGenerator($uuidGenerator)->generate())->toBe('11111111-1111-4111-8111-111111111111');
    });

    it('takes job ids from the generator bound in the container', function (): void {
        $container = new Container();
        $container->instance(
            UuidGeneratorInterface::class,
            new FakeUuidGenerator(uuids: ['22222222-2222-4222-8222-222222222222']),
        );

        expect($container->get(JobIdGenerator::class)->generate())->toBe('22222222-2222-4222-8222-222222222222');
    });

    it('still generates an id for a subclass whose constructor does not call the parent', function (): void {
        /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
        $generator = new class () extends JobIdGenerator
        {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct() {}

            public function generate(): string
            {
                return 'custom-' . parent::generate();
            }
        };

        expect($generator->generate())->toMatch(
            '/^custom-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        );
    });
});
