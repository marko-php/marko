<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\Exceptions\ConnectionException;
use Marko\Http\Exceptions\InvalidRequestOptionException;
use Marko\Http\Guzzle\GuzzleHttpClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    use: function (Application $app): void {
        $client = $app->container->get(HttpClientInterface::class);

        $options = (static function () use ($client): InvalidRequestOptionException {
            try {
                $client->get('http://127.0.0.1:1', ['form_param' => ['a' => 'b']]);
            } catch (InvalidRequestOptionException $e) {
                return $e;
            }

            throw new RuntimeException('An unknown request option was accepted.');
        })();
        $connection = (static function () use ($client): ConnectionException {
            try {
                $client->get('http://127.0.0.1:1', ['connect_timeout' => 2]);
            } catch (ConnectionException $e) {
                return $e;
            }

            throw new RuntimeException('A closed port did not raise ConnectionException.');
        })();

        expect($client)->toBeInstanceOf(GuzzleHttpClient::class)
            ->and($options->getMessage())->toContain('form_param')
            ->and($connection->getMessage())->toContain('127.0.0.1');
    },
);
