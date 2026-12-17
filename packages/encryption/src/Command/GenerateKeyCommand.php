<?php

declare(strict_types=1);

namespace Marko\Encryption\Command;

use Marko\Config\EnvFile;
use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\Exceptions\NoDriverException;
use Random\RandomException;
use SensitiveParameter;

/** @noinspection PhpUnused */
#[Command(
    name: 'encryption:key',
    description: 'Generate an encryption key, and write it to .env with --write',
    flags: ['write', 'force'],
    destructive: true,
)]
readonly class GenerateKeyCommand implements CommandInterface
{
    private const string COMMAND_NAME = 'encryption:key';

    private const string KEY_VARIABLE = 'ENCRYPTION_KEY';

    private const string PREVIOUS_KEYS_VARIABLE = 'ENCRYPTION_PREVIOUS_KEYS';

    public function __construct(
        private EncryptionKeyGeneratorInterface $encryptionKeyGenerator,
        private EnvFile $envFile,
    ) {}

    /**
     * @throws EncryptionException|EnvFileException|NoDriverException|RandomException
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

        $key = $this->encryptionKeyGenerator->generate();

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
     * @throws EncryptionException|EnvFileException|NoDriverException|RandomException
     */
    private function rotate(
        #[SensitiveParameter] string $key,
        Output $output,
    ): void {
        $this->envFile->rotate(
            self::KEY_VARIABLE,
            $key,
            self::PREVIOUS_KEYS_VARIABLE,
            $this->encryptionKeyGenerator->accepts(?),
        );

        $output->writeLine(self::KEY_VARIABLE . ' was replaced in ' . $this->envFile->path() . '.');
        $output->writeLine(
            'The old key, if there was one, is now the first entry of ' . self::PREVIOUS_KEYS_VARIABLE . '. '
            . 'Values encrypted or signed with it stay valid as long as it is listed there.',
        );
        $output->writeLine(
            'Running workers still hold the old key and refuse jobs signed with the new one: restart them.',
        );
        $output->writeLine(
            'If the old key leaked, whoever has it can sign jobs and cached values while it is listed. '
            . 'Re-encrypt stored values, then remove it from ' . self::PREVIOUS_KEYS_VARIABLE . ' and restart. '
            . 'Values still encrypted with it cannot be decrypted after that.',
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
