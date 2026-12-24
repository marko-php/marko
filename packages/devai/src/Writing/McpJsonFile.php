<?php

declare(strict_types=1);

namespace Marko\DevAi\Writing;

use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\ValueObject\McpRegistration;
use stdClass;

class McpJsonFile
{
    /** @var list<string> */
    private static array $notices = [];

    /**
     * Add the registration to an mcp.json, keeping everything else in it.
     *
     * @param string $serversKey the key that holds the servers (`mcpServers`, `servers`)
     * @throws UnreadableConfigException when the file exists but cannot be read
     */
    public static function register(
        string $projectRoot,
        string $relativePath,
        string $serversKey,
        McpRegistration $registration,
    ): void {
        if (JsonConfigFile::invalidJsonHasKey($projectRoot, $relativePath, $registration->serverName)) {
            self::$notices[] = "$relativePath is not valid JSON and already has $registration->serverName,"
                . ' so devai left it as it is and did not check the entry.';

            return;
        }

        $entry = self::entry($registration);
        $suggestion = UnreadableConfigException::mcpJsonSuggestion(
            serversKey: $serversKey,
            serverName: $registration->serverName,
            entry: $entry,
        );
        $config = json_decode(JsonConfigFile::read($projectRoot, $relativePath, $suggestion));

        $path = $projectRoot . '/' . $relativePath;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $servers = $config->$serversKey ?? null;

        if (is_array($servers)) {
            $servers = (object) $servers;
        }

        if (!$servers instanceof stdClass) {
            $servers = new stdClass();
        }

        $config->$serversKey = $servers;
        $servers->{$registration->serverName} = $entry;

        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT));
    }

    /**
     * @return list<string>
     */
    public static function takeNotices(): array
    {
        $notices = self::$notices;
        self::$notices = [];

        return $notices;
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(
        McpRegistration $registration,
    ): array {
        $entry = [
            'type' => $registration->transport,
            'command' => $registration->command,
            'args' => $registration->args,
        ];

        if ($registration->env !== []) {
            $entry['env'] = $registration->env;
        }

        return $entry;
    }
}
