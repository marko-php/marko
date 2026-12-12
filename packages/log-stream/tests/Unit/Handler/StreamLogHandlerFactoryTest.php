<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Log\Exceptions\InvalidLogConfigException;
use Marko\Log\Stream\Handler\StreamLogHandlerFactory;
use Marko\Testing\Fake\FakeConfigRepository;

function streamFactoryFor(
    string $target,
): StreamLogHandlerFactory {
    return new StreamLogHandlerFactory(
        config: new FakeConfigRepository(['log.stream.target' => $target]),
    );
}

beforeEach(function (): void {
    $this->rrMode = getenv('RR_MODE');
    putenv('RR_MODE');
});

afterEach(function (): void {
    putenv($this->rrMode === false ? 'RR_MODE' : 'RR_MODE=' . $this->rrMode);
});

it('opens php://stderr and php://stdout', function (string $target): void {
    $stream = streamFactoryFor($target)->open();

    expect(is_resource($stream))->toBeTrue()
        ->and(stream_get_meta_data($stream)['uri'])->toBe($target);
})->with(['php://stderr', 'php://stdout']);

it('throws for any other target, listing the supported ones', function (string $target): void {
    expect(fn () => streamFactoryFor($target)->open())
        ->toThrow(InvalidLogConfigException::class, "Unsupported log stream target '$target'");

    try {
        streamFactoryFor($target)->open();
    } catch (InvalidLogConfigException $exception) {
        expect($exception->getSuggestion())->toContain('php://stderr')
            ->and($exception->getSuggestion())->toContain('php://stdout');
    }
})->with(['php://memory', '/var/log/app.log', 'php://output', '']);

it('throws when the target is php://stdout under RoadRunner', function (): void {
    putenv('RR_MODE=http');

    expect(fn () => streamFactoryFor('php://stdout')->open())
        ->toThrow(InvalidLogConfigException::class, 'php://stdout is not allowed under RoadRunner');
});

it('allows php://stderr under RoadRunner', function (): void {
    putenv('RR_MODE=http');

    $stream = streamFactoryFor('php://stderr')->open();

    expect(is_resource($stream))->toBeTrue()
        ->and(stream_get_meta_data($stream)['uri'])->toBe('php://stderr');
});

it('throws when the target is not configured', function (): void {
    $factory = new StreamLogHandlerFactory(
        config: new FakeConfigRepository(),
    );

    expect(fn () => $factory->open())->toThrow(ConfigNotFoundException::class);
});
