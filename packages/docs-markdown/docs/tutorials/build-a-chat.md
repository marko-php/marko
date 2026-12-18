---
title: Build a Real-Time Chat
description: Create a real-time chat application with Server-Sent Events, PubSub, and authentication.
---

Build a real-time chat application where messages are delivered instantly to all connected clients using Server-Sent Events and Redis PubSub.

## What You'll Build

- A real-time chat room backed by Redis PubSub
- Server-Sent Events (SSE) for instant message delivery --- no polling
- Persistent message history stored in a database
- Session-based authentication so each message has an author
- Automatic reconnection with `Last-Event-ID` to recover missed messages

## Prerequisites

- PHP 8.6.0+
- Composer 2.x
- Redis server running locally
- PostgreSQL (or MySQL)
- The `marko` command (see [Install the CLI](/docs/getting-started/installation/#install-the-cli))

## Step 1: Create the Project

```bash
composer create-project marko/skeleton my-chat
cd my-chat
composer require marko/core marko/routing marko/config marko/env \
    marko/database marko/database-pgsql \
    marko/authentication marko/session marko/session-database \
    marko/cache-file \
    marko/pubsub marko/pubsub-redis marko/sse \
    marko/view marko/view-latte marko/devserver
cp .env.example .env
```

`marko/cache-file` is here because logins are throttled, and the throttle counts failed attempts in the cache. For MySQL, install `marko/database-mysql` instead of `marko/database-pgsql`.

Create an empty `my_chat` database on your server, then add the connection settings to the end of your `.env`:

```bash title=".env"
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=my_chat
DB_USERNAME=marko
DB_PASSWORD=secret
```

Keep the `APP_ENV=local` line that came from `.env.example`: `marko db:migrate` only generates migrations in a development environment.

Marko reads the connection from `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, min: 1, max: 65535),
    'database' => Env::string('DB_DATABASE', 'my_chat'),
    'username' => Env::string('DB_USERNAME', 'marko'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

For MySQL, set `driver` to `mysql` and `DB_PORT` to `3306`.

The cache signs its files with your application's encryption key. Generate one and write it to `.env`:

```bash
marko encryption:key --write
```

## Step 2: Configure Redis PubSub

```php title="config/pubsub.php"
<?php

declare(strict_types=1);

return [
    'prefix' => 'chat:',
];
```

The prefix ensures all chat channels are namespaced under `chat:` in Redis, keeping them separate from other PubSub traffic in your application.

## Step 3: Define the Message Entity

The chat lives in its own module, `app/chat`. Marko only discovers a module whose `composer.json` sets `extra.marko.module` to `true`:

```json title="app/chat/composer.json"
{
    "name": "app/chat",
    "type": "marko-module",
    "autoload": {
        "psr-4": {
            "App\\Chat\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Marko uses entity-driven schemas --- define your table structure as a PHP class with attributes, then run `marko db:migrate` to auto-generate and apply the migration.

```php title="app/chat/src/Entity/Message.php"
<?php

declare(strict_types=1);

namespace App\Chat\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Entity\Entity;

#[Table('messages')]
#[Index(['room', 'id'])]
#[Timestamps(updatedAt: null)]
class Message extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(length: 100)]
    public string $room;

    #[Column(length: 100)]
    public string $username;

    #[Column(type: 'TEXT')]
    public string $body;

    #[Column]
    public ?DateTimeImmutable $createdAt = null;
}
```

`#[Timestamps]` fills `createdAt` when a message is saved. Messages never change, so `updatedAt: null` turns the other timestamp off.

Then generate and run the migration:

```bash
marko db:migrate
```

The composite index on `(room, id)` ensures efficient lookups when fetching message history and recovering missed messages after reconnection.

## Step 4: Build the Message Repository

```php title="app/chat/src/Repository/MessageRepository.php"
<?php

declare(strict_types=1);

namespace App\Chat\Repository;

use App\Chat\Entity\Message;
use Marko\Database\Repository\Repository;
use SortDirection;

class MessageRepository extends Repository
{
    protected const string ENTITY_CLASS = Message::class;

    public function create(
        string $room,
        string $username,
        string $body,
    ): Message {
        $message = new Message();
        $message->room = $room;
        $message->username = $username;
        $message->body = $body;

        $this->save($message);

        return $message;
    }

    /**
     * @return array<Message>
     */
    public function forRoom(
        string $room,
        int $limit = 50,
    ): array {
        $latestFirst = $this->query()
            ->where('room', '=', $room)
            ->orderBy('id', SortDirection::Descending)
            ->limit($limit)
            ->getEntities()
            ->toArray();

        return array_reverse($latestFirst);
    }

    /**
     * @return array<Message>
     */
    public function sinceId(
        string $room,
        int $lastId,
    ): array {
        return $this->query()
            ->where('room', '=', $room)
            ->where('id', '>', $lastId)
            ->orderBy('id', SortDirection::Ascending)
            ->getEntities()
            ->toArray();
    }
}
```

`forRoom` selects the newest messages, then reverses them so the page lists them oldest first.

The `sinceId` method is key for reconnection --- it fetches only messages the client missed while disconnected.

## Step 5: Build the Send Message Endpoint

When a user sends a message, the controller persists it to the database and publishes it to Redis PubSub for instant delivery to all connected SSE clients.

```php title="app/chat/src/Controller/ChatController.php"
<?php

declare(strict_types=1);

namespace App\Chat\Controller;

use App\Chat\Entity\User;
use App\Chat\Repository\MessageRepository;
use JsonException;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;
use Marko\View\ViewInterface;

#[Middleware(AuthMiddleware::class)]
readonly class ChatController
{
    public function __construct(
        private MessageRepository $messageRepository,
        private PublisherInterface $publisher,
        private ViewInterface $view,
    ) {}

    #[Get('/chat/{room}', name: 'chat.room')]
    public function room(string $room): Response
    {
        $messages = $this->messageRepository->forRoom($room);

        return $this->view->render('chat::message/room', [
            'room' => $room,
            'messages' => $messages,
        ]);
    }

    /**
     * @throws JsonException
     */
    #[Post('/chat/{room}/messages', name: 'chat.send')]
    public function send(
        string $room,
        #[FromBody] string $body,
        #[CurrentUser] User $user,
    ): Response {
        $message = $this->messageRepository->create($room, $user->username, $body);

        $payload = json_encode([
            'id' => $message->id,
            'room' => $room,
            'username' => $user->username,
            'body' => $message->body,
        ], JSON_THROW_ON_ERROR);

        $this->publisher->publish(
            channel: "room.$room",
            message: new Message(channel: "room.$room", payload: $payload),
        );

        return Response::json(data: ['id' => $message->id], statusCode: 201);
    }
}
```

The `#[Middleware(AuthMiddleware::class)]` attribute at the class level protects every endpoint in this controller. `#[CurrentUser]` gives `send` the logged-in user as an `App\Chat\Entity\User`, the entity you add in Step 9, so the message carries the user's name. `#[FromBody]` reads the `body` field of the JSON the page sends. A request without it gets a `400`. Each route has a `name`, which the page in Step 7 uses to build its URLs.

The `PublisherInterface` is injected by the DI container --- since `marko/pubsub-redis` is installed, it resolves to the `RedisPublisher` automatically. The `room` method renders a Latte template via `ViewInterface` --- the template name `'chat::message/room'` resolves to `resources/views/message/room.latte` within the chat module.

## Step 6: Build the SSE Streaming Endpoint

This is the core of real-time delivery. Instead of polling the database, the SSE stream subscribes to a Redis PubSub channel. Messages arrive the instant they are published --- zero delay.

```php title="app/chat/src/Controller/StreamController.php"
<?php

declare(strict_types=1);

namespace App\Chat\Controller;

use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\PubSub\SubscriberInterface;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Sse\SseStream;
use Marko\Sse\StreamingResponse;
use Time\Duration;

#[Middleware(AuthMiddleware::class)]
readonly class StreamController
{
    public function __construct(
        private SubscriberInterface $subscriber,
    ) {}

    #[Get('/chat/{room}/stream', name: 'chat.stream')]
    public function stream(string $room): StreamingResponse
    {
        $subscription = $this->subscriber->subscribe("room.$room");

        $stream = new SseStream(
            subscription: $subscription,
            timeout: Duration::fromMinutes(5),
        );

        return new StreamingResponse(stream: $stream);
    }
}
```

Key design decisions:

- **`subscription` not `dataProvider`** --- The `SseStream` accepts either a `subscription` (for real-time PubSub delivery) or a `dataProvider` closure (for polling). PubSub is the right choice for chat because messages arrive with zero latency. A `dataProvider` that queries the database adds a `pollInterval` delay between checks. Step 8 keeps the `subscription` and adds an `eventFactory` and a `replay`.
- **`timeout: Duration::fromMinutes(5)`** --- The stream closes after 5 minutes. The client's `EventSource` will automatically reconnect. Messages sent while it is disconnected are missed for now; Step 8 recovers them.

## Step 7: Add the Chat View

Marko uses Latte templates stored in `resources/views/` within each module. The template name `'chat::message/room'` in the controller resolves to this file:

```latte title="app/chat/resources/views/message/room.latte"
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Marko Chat — {$room}</title>
    <style>
        #messages { height: 400px; overflow-y: auto; border: 1px solid #ccc; padding: 1rem; }
        .message { margin-bottom: 0.5rem; }
        .username { font-weight: bold; }
        #status { padding: 0.25rem 0; font-size: 0.9rem; color: #666; }
    </style>
</head>
<body>
    <h1>Chat Room: {$room}</h1>
    <div id="status">Connecting...</div>
    <div id="messages">
        {foreach $messages as $message}
            <div class="message">
                <span class="username">{$message->username}:</span> {$message->body}
            </div>
        {/foreach}
    </div>
    <form id="send-form">
        <input type="text" id="body" placeholder="Type a message..." autocomplete="off" />
        <button type="submit">Send</button>
    </form>

    <script>
        const room = {$room};
        const messagesDiv = document.getElementById('messages');
        const statusDiv = document.getElementById('status');

        // --- SSE connection ---
        const source = new EventSource({route('chat.stream', [room: $room])});

        // Step 8 sends an id with each event. A message can arrive twice around a reconnect, so skip ids already shown
        let lastId = 0;

        source.addEventListener('room.' + room, (event) => {
            const message = JSON.parse(event.data);

            if (message.id <= lastId) {
                return;
            }

            lastId = message.id;
            appendMessage(message.username, message.body);
        });

        source.addEventListener('open', () => {
            statusDiv.textContent = 'Connected';
        });

        source.addEventListener('error', () => {
            statusDiv.textContent = 'Reconnecting...';
        });

        // --- Send messages ---
        document.getElementById('send-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const input = document.getElementById('body');
            const body = input.value.trim();
            if (!body) return;

            await fetch({route('chat.send', [room: $room])}, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ body }),
            });

            input.value = '';
        });

        function appendMessage(username, body) {
            const div = document.createElement('div');
            div.className = 'message';
            const name = document.createElement('span');
            name.className = 'username';
            name.textContent = username + ':';
            div.append(name, ' ' + body);
            messagesDiv.appendChild(div);
            messagesDiv.scrollTop = messagesDiv.scrollHeight;
        }
    </script>
</body>
</html>
```

The template receives `$room` and `$messages` from the controller. Existing messages are rendered server-side in the `{foreach}` loop, while new messages arrive in real-time via the SSE connection below. Inside `<script>`, Latte writes `{$room}` as a quoted, escaped JavaScript string. `route()` builds the URL of a named route, and Latte prints it as a string in the same way. Latte also reads `{` followed by a letter as a Latte tag, so the script joins strings with `+` instead of using `${...}` template literals. `appendMessage` sets text instead of HTML, so a message can't inject markup into other users' pages.

The `EventSource` API handles reconnection automatically. When the SSE stream closes, for example after a network interruption, the browser reconnects and sends the last received event ID via the `Last-Event-ID` header. Step 8 uses this to replay any missed messages before resuming the live stream.

Note that `source.addEventListener` uses the event name `room.general` --- this matches the `channel` field on the `Message`, which `SseStream` sets as the SSE `event` type via `SseEvent`.

## Step 8: Add Event IDs for Reliable Delivery

The streaming endpoint in Step 6 delivers raw PubSub messages. To support `Last-Event-ID` recovery, the published payload must include the database ID. The `send` method in Step 5 already includes `'id' => $message->id` in the JSON payload.

By default, `SseStream` sends each subscription message without an event ID. To add one, pass an `eventFactory`. It receives each `Message` and returns the `SseEvent` to send, so it can decode the payload and set the `id`. To fill the gap after a reconnect, pass a `replay` closure too. It returns the events the client missed and runs once, after the subscription has started. Replace the controller with this version:

```php title="app/chat/src/Controller/StreamController.php"
<?php

declare(strict_types=1);

namespace App\Chat\Controller;

use App\Chat\Repository\MessageRepository;
use JsonException;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\PubSub\Message;
use Marko\PubSub\SubscriberInterface;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Request;
use Marko\Sse\SseEvent;
use Marko\Sse\SseStream;
use Marko\Sse\StreamingResponse;
use Time\Duration;

#[Middleware(AuthMiddleware::class)]
readonly class StreamController
{
    public function __construct(
        private SubscriberInterface $subscriber,
        private MessageRepository $messageRepository,
    ) {}

    #[Get('/chat/{room}/stream', name: 'chat.stream')]
    public function stream(
        string $room,
        Request $request,
    ): StreamingResponse {
        // 0 on a first visit
        $lastId = (int) $request->header('Last-Event-ID');

        $stream = new SseStream(
            subscription: $this->subscriber->subscribe("room.$room"),
            timeout: Duration::fromMinutes(5),
            eventFactory: fn (Message $message): SseEvent => $this->liveEvent($message),
            replay: fn (): array => $this->missedEvents($room, $lastId),
        );

        return new StreamingResponse(stream: $stream);
    }

    /**
     * The publisher in Step 5 puts the message id in the payload.
     *
     * @throws JsonException
     */
    private function liveEvent(
        Message $message,
    ): SseEvent {
        $payload = json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR);

        return new SseEvent(
            data: $message->payload,
            event: $message->channel,
            id: $payload['id'],
        );
    }

    /**
     * @return array<int, SseEvent>
     * @throws JsonException
     */
    private function missedEvents(
        string $room,
        int $lastId,
    ): array {
        // Nothing to replay on a first visit: the page already rendered the history
        if ($lastId === 0) {
            return [];
        }

        $events = [];

        foreach ($this->messageRepository->sinceId($room, $lastId) as $message) {
            $events[] = new SseEvent(
                data: json_encode([
                    'id' => $message->id,
                    'room' => $message->room,
                    'username' => $message->username,
                    'body' => $message->body,
                ], JSON_THROW_ON_ERROR),
                event: "room.$room",
                id: (int) $message->id,
            );
        }

        return $events;
    }
}
```

Every event now carries an explicit `id`. When the browser reconnects, `EventSource` sends the last `id` it received, and `replay` sends the missed messages before the live ones continue. A replayed event holds the same fields as a live one, so the page handles both the same way. Events still arrive instantly, because the stream waits on the PubSub channel instead of polling. The 5-minute `timeout` and the keepalive heartbeat work as in Step 6.

Delivery has limits:

- It is at most once. Pub/sub keeps nothing for a client that is not connected, so `replay` is what recovers messages sent while the connection was down.
- A message published while the subscription is being opened can be missed by the live stream.
- A message published while the replay runs can arrive both replayed and live. The page in Step 7 skips ids it has already shown, so keep that check.

## Step 9: Add Users and a Login Page

`AuthMiddleware` sends browsers that are not logged in to `/login`, and the session guard loads users through your application's `UserProviderInterface`. Add both.

The user entity uses the username as its identifier, so `$user->username` in `ChatController` is the name shown next to each message. The chat has no "remember me" option, so those methods have nothing to store:

```php title="app/chat/src/Entity/User.php"
<?php

declare(strict_types=1);

namespace App\Chat\Entity;

use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Core\Attributes\Hidden;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('users')]
class User extends Entity implements AuthenticatableInterface
{
    #[Column(primaryKey: true, length: 100)]
    public string $username;

    #[Column]
    #[Hidden]
    public string $password;

    public function getAuthIdentifier(): int|string
    {
        return $this->username;
    }

    public function getAuthIdentifierName(): string
    {
        return 'username';
    }

    public function getAuthPassword(): string
    {
        return $this->password;
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken(?string $token): void {}

    public function getRememberTokenExpiresAt(): ?DateTimeImmutable
    {
        return null;
    }

    public function setRememberTokenExpiresAt(?DateTimeImmutable $expiresAt): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
```

```php title="app/chat/src/Repository/UserRepository.php"
<?php

declare(strict_types=1);

namespace App\Chat\Repository;

use App\Chat\Entity\User;
use Marko\Database\Repository\Repository;

class UserRepository extends Repository
{
    protected const string ENTITY_CLASS = User::class;
}
```

```php title="app/chat/src/Auth/UserProvider.php"
<?php

declare(strict_types=1);

namespace App\Chat\Auth;

use App\Chat\Entity\User;
use App\Chat\Repository\UserRepository;
use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use SensitiveParameter;

readonly class UserProvider implements UserProviderInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private PasswordHasherInterface $passwordHasher,
    ) {}

    public function retrieveById(int|string $identifier): ?AuthenticatableInterface
    {
        /** @var User|null */
        return $this->userRepository->find($identifier);
    }

    public function retrieveByCredentials(
        #[SensitiveParameter] array $credentials,
    ): ?AuthenticatableInterface {
        return $this->retrieveById((string) $credentials['username']);
    }

    public function validateCredentials(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): bool {
        return $this->passwordHasher->verify(
            (string) $credentials['password'],
            $user->getAuthPassword(),
        );
    }

    public function rehashPasswordIfNeeded(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): void {
        if (
            !$user instanceof User
            || !$this->passwordHasher->needsRehash($user->password)
        ) {
            return;
        }

        $user->password = $this->passwordHasher->hash((string) $credentials['password']);
        $this->userRepository->save($user);
    }

    public function retrieveByRememberToken(
        int|string $identifier,
        string $token,
    ): ?AuthenticatableInterface {
        return null;
    }

    public function updateRememberToken(
        AuthenticatableInterface $user,
        ?string $token,
        ?DateTimeImmutable $expiresAt,
    ): void {}
}
```

```php title="app/chat/module.php"
<?php

declare(strict_types=1);

use App\Chat\Auth\UserProvider;
use Marko\Authentication\Contracts\UserProviderInterface;

return [
    'bindings' => [
        UserProviderInterface::class => UserProvider::class,
    ],
];
```

The login page posts a username and password to the same URL:

```php title="app/chat/src/Controller/LoginController.php"
<?php

declare(strict_types=1);

namespace App\Chat\Controller;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;
use Marko\Routing\UrlGeneratorInterface;
use Marko\View\ViewInterface;
use SensitiveParameter;

readonly class LoginController
{
    public function __construct(
        private AuthManager $authManager,
        private ViewInterface $view,
        private IntendedUrlInterface $intendedUrl,
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    #[Get('/login', name: 'login')]
    public function show(): Response
    {
        return $this->view->render('chat::auth/login', ['error' => null]);
    }

    /**
     * @throws UrlGenerationException
     */
    #[Post('/login', name: 'login.attempt')]
    public function login(
        #[FromBody] string $username,
        #[SensitiveParameter] #[FromBody] string $password,
    ): Response {
        $loggedIn = $this->authManager->attempt([
            'username' => $username,
            'password' => $password,
        ]);

        if ($loggedIn) {
            $defaultUrl = $this->urlGenerator->route('chat.room', ['room' => 'general']);

            return Response::redirect($this->intendedUrl->pull($defaultUrl));
        }

        return $this->view->render('chat::auth/login', ['error' => 'Invalid username or password.']);
    }
}
```

`#[FromBody]` reads the form fields here, and `UrlGeneratorInterface` builds the URL of a named route in PHP.

A guest who opens a room is sent to the login page, and `AuthMiddleware` remembers the room they asked for. After the login, `pull()` returns that room, or `/chat/general` when the user opened the login page directly. See [Logging In](/docs/packages/authentication/#logging-in).

```latte title="app/chat/resources/views/auth/login.latte"
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Log in</title>
</head>
<body>
    <h1>Log in</h1>
    <p n:if="$error">{$error}</p>
    <form method="post" action={route('login.attempt')}>
        <input type="text" name="username" placeholder="Username" required>
        <input type="password" name="password" placeholder="Password" required>
        <button type="submit">Log in</button>
    </form>
</body>
</html>
```

Finally, add a command that creates a user:

```php title="app/chat/src/Command/CreateUserCommand.php"
<?php

declare(strict_types=1);

namespace App\Chat\Command;

use App\Chat\Entity\User;
use App\Chat\Repository\UserRepository;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'chat:user', description: 'Create a chat user')]
readonly class CreateUserCommand implements CommandInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private PasswordHasherInterface $passwordHasher,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $username = $input->getArgument(0);
        $password = $input->getArgument(1);

        if (
            $username === null
            || $password === null
        ) {
            $output->writeLine('Usage: marko chat:user <username> <password>');

            return 1;
        }

        $user = new User();
        $user->username = $username;
        $user->password = $this->passwordHasher->hash($password);
        $this->userRepository->save($user);

        $output->writeLine("Created $username.");

        return 0;
    }
}
```

Create the `users` table and a user to log in with:

```bash
marko db:migrate
marko chat:user ada secret
```

## Step 10: Start the Server and Test

```bash
marko up
```

`marko up` (alias for `dev:up`) starts the full development environment automatically --- PHP server, Docker if detected, pub/sub listener if pubsub packages are installed, and frontend build tools if detected. For SSE applications this is important: `marko up` starts PHP with `PHP_CLI_SERVER_WORKERS=4` by default, so the SSE connection does not block all other requests on the single-threaded PHP built-in server.

Open `http://localhost:8000/chat/general` in a browser, log in as `ada`, and send a message. You can also test the flow with cURL. Log in first, so both requests carry a session cookie, then use separate terminals:

```bash
# Log in and save the session cookie
curl -c cookies.txt -d "username=ada&password=secret" http://localhost:8000/login

# Open the SSE stream (keep running)
curl -N -b cookies.txt http://localhost:8000/chat/general/stream

# Send a message from another terminal
curl -X POST -b cookies.txt http://localhost:8000/chat/general/messages \
    -H "Content-Type: application/json" \
    -d '{"body": "Hello from Marko!"}'
```

The message should appear instantly in the SSE stream terminal --- no polling, no delay.

## What You've Learned

- Setting up Redis PubSub with [`marko/pubsub`](/docs/packages/pubsub/) and [`marko/pubsub-redis`](/docs/packages/pubsub-redis/)
- Creating an SSE stream with [`SseStream`](/docs/packages/sse/) fed by a PubSub subscription for real-time delivery, with event IDs
- Publishing messages through [`PublisherInterface`](/docs/packages/pubsub/) and receiving them via [`SubscriberInterface`](/docs/packages/pubsub/)
- Handling reconnection with `Last-Event-ID` and replaying missed messages from the database
- Protecting endpoints with [`AuthMiddleware`](/docs/packages/authentication/) at the class level
- Reading input with [`#[FromBody]`](/docs/packages/routing/#binding-request-input) and building URLs from [route names](/docs/packages/routing/#named-routes-and-url-generation)

## Next Steps

- [Build a REST API](/docs/tutorials/build-a-rest-api/) --- add validation and token-based authentication
- [Build a Blog](/docs/tutorials/build-a-blog/) --- full CRUD application with views
- [`marko/sse`](/docs/packages/sse/) --- SSE package reference with `dataProvider` and `subscription` modes
- [`marko/pubsub`](/docs/packages/pubsub/) --- PubSub package reference with pattern subscriptions
