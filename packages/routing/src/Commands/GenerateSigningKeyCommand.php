<?php

declare(strict_types=1);

namespace Marko\Routing\Commands;

use Marko\Config\EnvFile;
use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Routing\Signing\HmacUrlSigner;
use Random\RandomException;
use SensitiveParameter;

/** @noinspection PhpUnused */
#[Command(
    name: 'routing:signing-key',
    description: 'Generate a URL signing key, and write it to .env with --write',
    flags: ['write', 'force'],
    destructive: true,
)]
readonly class GenerateSigningKeyCommand implements CommandInterface
{
    private const string COMMAND_NAME = 'routing:signing-key';

    private const string KEY_VARIABLE = 'URL_SIGNING_KEY';

    private const string PREVIOUS_KEYS_VARIABLE = 'URL_SIGNING_PREVIOUS_KEYS';

    public function __construct(
        private EnvFile $envFile,
    ) {}

    /**
     * @throws EnvFileException|RandomException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $isWrite = $input->hasOption('write');

        if (
            !$isWrite
            && $input->hasOption('force')
        ) {
            throw EnvFileException::forceWithoutWrite(self::COMMAND_NAME);
        }

        $key = bin2hex(random_bytes(HmacUrlSigner::MIN_KEY_LENGTH));

        if (!$isWrite) {
            $output->writeLine($key);

            return 0;
        }

        if ($input->hasOption('force')) {
            $this->rotate($key, $output);
        } else {
            $this->envFile->set(self::KEY_VARIABLE, $key);
            $output->writeLine(self::KEY_VARIABLE . ' was written to ' . $this->envFile->path() . '.');
        }

        $this->writeReminders($output);

        return 0;
    }

    /**
     * @throws EnvFileException|RandomException
     */
    private function rotate(
        #[SensitiveParameter] string $key,
        Output $output,
    ): void {
        $this->envFile->rotate(
            self::KEY_VARIABLE,
            $key,
            self::PREVIOUS_KEYS_VARIABLE,
            fn (#[SensitiveParameter] string $oldKey): bool => strlen($oldKey) >= HmacUrlSigner::MIN_KEY_LENGTH,
        );

        $output->writeLine(self::KEY_VARIABLE . ' was replaced in ' . $this->envFile->path() . '.');
        $output->writeLine(
            'The old key, if there was one, is now the first entry of ' . self::PREVIOUS_KEYS_VARIABLE . '.',
        );
        $output->writeLine(
            'Links signed with the old key stay valid while it is in ' . self::PREVIOUS_KEYS_VARIABLE . ', and running workers still hold the old key: restart them.',
        );
    }

    private function writeReminders(
        Output $output,
    ): void {
        foreach (EnvFile::REMINDERS as $reminder) {
            $output->writeLine($reminder);
        }
    }
}
