<?php

declare(strict_types=1);

use Marko\Sse\Exceptions\SseException;
use Marko\Sse\SseEvent;

it('formats event with all fields (event, id, retry, data)', function (): void {
    $event = new SseEvent(
        data: '{"user":"mark","text":"Hello"}',
        event: 'message',
        id: 42,
        retry: 3000,
    );

    expect($event->format())->toBe(
        "event: message\nid: 42\nretry: 3000\ndata: {\"user\":\"mark\",\"text\":\"Hello\"}\n\n",
    );
});

it('formats event with only string data', function (): void {
    $event = new SseEvent(data: 'hello world');

    expect($event->format())->toBe("data: hello world\n\n");
});

it('JSON-encodes array data', function (): void {
    $event = new SseEvent(data: ['user' => 'mark', 'text' => 'Hello']);

    expect($event->format())->toBe("data: {\"user\":\"mark\",\"text\":\"Hello\"}\n\n");
});

it('splits multi-line data into multiple data lines', function (): void {
    $event = new SseEvent(data: "line one\nline two");

    expect($event->format())->toBe("data: line one\ndata: line two\n\n");
});

it('includes retry field in milliseconds', function (): void {
    $event = new SseEvent(data: 'ping', retry: 5000);

    expect($event->format())->toBe("retry: 5000\ndata: ping\n\n");
});

it('omits null fields from output', function (): void {
    $event = new SseEvent(data: 'only data');

    expect($event->format())
        ->not->toContain('event:')
        ->not->toContain('id:')
        ->not->toContain('retry:')
        ->toBe("data: only data\n\n");
});

it('terminates frame with double newline', function (): void {
    $event = new SseEvent(data: 'test');

    expect($event->format())->toEndWith("\n\n");
});

it('throws SseException when event contains a line feed', function (): void {
    expect(fn () => new SseEvent(data: 'hello', event: "bad\nevent"))
        ->toThrow(SseException::class);
});

it('throws SseException when event contains a carriage return', function (): void {
    expect(fn () => new SseEvent(data: 'hello', event: "bad\revent"))
        ->toThrow(SseException::class);
});

it('throws SseException when a string id contains a line feed', function (): void {
    expect(fn () => new SseEvent(data: 'hello', id: "bad\nid"))
        ->toThrow(SseException::class);
});

it('allows a normal event and id without CRLF', function (): void {
    $event = new SseEvent(data: 'hello', event: 'message', id: 'abc-123');

    expect($event->format())->toBe("event: message\nid: abc-123\ndata: hello\n\n");
});

it('still splits multi-line data into multiple data fields', function (): void {
    $event = new SseEvent(data: "line one\nline two");

    expect($event->format())->toBe("data: line one\ndata: line two\n\n");
});

it('allows an integer id unchanged', function (): void {
    $event = new SseEvent(data: 'hello', id: 42);

    expect($event->format())->toBe("id: 42\ndata: hello\n\n");
});

it('renders lone-CR injected fields as data lines of a single event', function (): void {
    $event = new SseEvent(data: "hi\r\revent: admin\rid: 999\rdata: forged");

    $output = $event->format();

    expect($output)->toBe(
        "data: hi\ndata: \ndata: event: admin\ndata: id: 999\ndata: data: forged\n\n",
    )
        ->and($output)->not->toContain("\r")
        ->and(substr_count($output, "\n\n"))->toBe(1);

    foreach (explode("\n", rtrim($output, "\n")) as $line) {
        expect($line)->toStartWith('data: ');
    }
});

it('splits CRLF data into separate data lines', function (): void {
    $event = new SseEvent(data: "line one\r\nline two");

    expect($event->format())->toBe("data: line one\ndata: line two\n\n");
});

it('splits lone-CR data into separate data lines', function (): void {
    $event = new SseEvent(data: "line one\rline two");

    expect($event->format())->toBe("data: line one\ndata: line two\n\n");
});

it('throws SseException when a string id contains a carriage return', function (): void {
    expect(fn () => new SseEvent(data: 'hello', id: "bad\rid"))
        ->toThrow(SseException::class);
});

it('throws SseException when a string id contains a NUL character', function (): void {
    expect(fn () => new SseEvent(data: 'hello', id: "bad\0id"))
        ->toThrow(SseException::class, "SSE field 'id' must not contain CR, LF or NUL characters.");
});

it('throws SseException when event contains a NUL character', function (): void {
    expect(fn () => new SseEvent(data: 'hello', event: "bad\0event"))
        ->toThrow(SseException::class, "SSE field 'event' must not contain CR, LF or NUL characters.");
});

it('writes dates in array data as RFC 3339 strings', function (): void {
    $event = new SseEvent(
        data: ['at' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York'))],
    );

    expect($event->format())->toBe("data: {\"at\":\"2026-12-18T09:30:00-05:00\"}\n\n");
});
