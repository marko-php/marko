<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Tests\Feature;

use Marko\Core\Application;
use Marko\Queue\Rabbitmq\RabbitmqConnection;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function rabbitmqPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-rabbitmq-preference-' . bin2hex(random_bytes(6));
    $namespace = 'RabbitmqPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'encryption', 'log', 'queue', 'queue-rabbitmq'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/queue-rabbitmq.php",
        "<?php\n\nreturn [\n"
        . "    'host' => 'broker',\n"
        . "    'port' => 5671,\n"
        . "    'user' => 'app',\n"
        . "    'password' => 'secret',\n"
        . "    'vhost' => '/app',\n"
        . "    'tls' => ['cafile' => '/etc/ssl/broker-ca.pem'],\n"
        . "    'exchange' => [\n"
        . "        'name' => 'marko',\n"
        . "        'type' => 'direct',\n"
        . "        'durable' => true,\n"
        . "        'auto_delete' => false,\n"
        . "    ],\n"
        . "];\n",
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by rabbitmqPreferenceProject(). Symlinks are unlinked, never followed.
 */
function rabbitmqPreferenceCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            rabbitmqPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('RabbitMQ connection resolution', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            rabbitmqPreferenceCleanup($this->base);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('builds the connection from config', function (): void {
        $project = rabbitmqPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(RabbitmqConnection::class);

        expect($connection)->toBeInstanceOf(RabbitmqConnection::class)
            ->and($connection::class)->toBe(RabbitmqConnection::class)
            ->and($connection->host)->toBe('broker')
            ->and($connection->port)->toBe(5671)
            ->and($connection->user)->toBe('app')
            ->and($connection->password)->toBe('secret')
            ->and($connection->vhost)->toBe('/app')
            ->and($connection->tlsOptions)->toBe(['cafile' => '/etc/ssl/broker-ca.pem']);
    });

    it('gives a class that replaces the connection the same config', function (): void {
        $project = rabbitmqPreferenceProject([
            'BrokerConnection' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Queue\Rabbitmq\RabbitmqConnection;

                #[Preference(replaces: RabbitmqConnection::class)]
                class BrokerConnection extends RabbitmqConnection {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(RabbitmqConnection::class);

        expect($connection)->toBeInstanceOf($project['namespace'] . '\BrokerConnection')
            ->and($connection->host)->toBe('broker')
            ->and($connection->port)->toBe(5671)
            ->and($connection->user)->toBe('app')
            ->and($connection->password)->toBe('secret')
            ->and($connection->vhost)->toBe('/app')
            ->and($this->app->container->get(RabbitmqConnection::class))->toBe($connection);
    });

    it('passes the TLS options to a replaced RabbitMQ connection', function (): void {
        $project = rabbitmqPreferenceProject([
            'BrokerConnection' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Queue\Rabbitmq\RabbitmqConnection;

                #[Preference(replaces: RabbitmqConnection::class)]
                class BrokerConnection extends RabbitmqConnection {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(RabbitmqConnection::class);

        expect($connection->tlsOptions)->toBe(['cafile' => '/etc/ssl/broker-ca.pem']);
    });
});
