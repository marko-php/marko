# marko/sse

Server-Sent Events for Marko — push real-time updates to browsers without WebSockets.

Each open stream holds a PHP worker, so this suits low-concurrency streams (dashboards, job progress). For large audiences use [marko/broadcasting](https://marko.build/docs/packages/broadcasting/); cap concurrent streams with the optional `sse.max_connections` guard.

## Installation

```bash
composer require marko/sse
```

## Quick Example

```php
use Marko\Sse\SseEvent;
use Marko\Sse\SseStream;
use Marko\Sse\StreamingResponse;
use Time\Duration;

$stream = new SseStream(
    dataProvider: function () use (&$lastEventId): array {
        $events = [];

        foreach ($this->messages->findSince($lastEventId) as $message) {
            $lastEventId = (string) $message->id;
            $events[] = new SseEvent(
                data: ['id' => $message->id, 'text' => $message->body],
                event: 'message',
                id: $message->id,
            );
        }

        return $events;
    },
    pollInterval: Duration::fromSeconds(1),
    timeout: Duration::fromMinutes(5),
);

return new StreamingResponse($stream);
```

## Documentation

Full usage, API reference, and examples: [marko/sse](https://marko.build/docs/packages/sse/)
