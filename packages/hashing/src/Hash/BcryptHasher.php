<?php

declare(strict_types=1);

namespace Marko\Hashing\Hash;

use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Exceptions\InvalidHasherConfigException;
use Marko\Hashing\Exceptions\InvalidValueException;
use SensitiveParameter;

readonly class BcryptHasher implements HasherInterface
{
    public const int DEFAULT_COST = 12;

    /**
     * Bcrypt ignores every byte past the 72nd, so longer values are rejected rather than truncated.
     */
    public const int MAX_VALUE_BYTES = 72;

    /**
     * Salt and digest of a bcrypt hash no real value is expected to match; the cost prefix is
     * added per instance so a dummy verification costs exactly as much as a real one.
     */
    private const string DUMMY_HASH_BODY = 'ZxSPF.27pFWWE6Ew0jDzE.HiJNsq8davb61hvjFFesMqHyLDmjNbe';

    private int $cost;

    private string $dummyHash;

    /**
     * @throws InvalidHasherConfigException
     */
    public function __construct(
        ?int $cost = null,
    ) {
        $this->cost = $cost ?? self::DEFAULT_COST;
        $this->validateCost();
        $this->dummyHash = sprintf('$2y$%02d$%s', $this->cost, self::DUMMY_HASH_BODY);
    }

    /**
     * @throws InvalidValueException When the value is longer than 72 bytes or contains a NUL byte
     */
    public function hash(
        #[SensitiveParameter] string $value,
    ): string {
        if (strlen($value) > self::MAX_VALUE_BYTES) {
            throw InvalidValueException::tooLong(
                algorithm: $this->algorithm(),
                maxBytes: self::MAX_VALUE_BYTES,
                actualBytes: strlen($value),
            );
        }

        if (str_contains($value, "\0")) {
            throw InvalidValueException::containsNulByte($this->algorithm());
        }

        return password_hash($value, PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }

    /**
     * Against a bcrypt hash (any $2 prefix), returns false for a value bcrypt cannot hash in full
     * (over 72 bytes or containing a NUL byte), since no hash() result can belong to it. A dummy
     * hash of the configured cost is still checked so rejecting such a value costs the same time as
     * checking a real one. Any other hash, such as one made before switching back from Argon2, is
     * verified by password_verify() as it is, because bcrypt's limits do not apply to it.
     */
    public function verify(
        #[SensitiveParameter] string $value,
        string $hash,
    ): bool {
        if (
            str_starts_with($hash, '$2')
            && (
                strlen($value) > self::MAX_VALUE_BYTES
                || str_contains($value, "\0")
            )
        ) {
            $this->verifyDummy($value);

            return false;
        }

        return password_verify($value, $hash);
    }

    public function needsRehash(
        string $hash,
    ): bool {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }

    public function algorithm(): string
    {
        return 'bcrypt';
    }

    /**
     * Runs a full-cost bcrypt verification and discards the result, so a rejected value takes as
     * long as a real check.
     */
    protected function verifyDummy(
        #[SensitiveParameter] string $value,
    ): void {
        password_verify($value, $this->dummyHash);
    }

    /**
     * @throws InvalidHasherConfigException
     */
    private function validateCost(): void
    {
        if (
            $this->cost < 4
            || $this->cost > 31
        ) {
            throw new InvalidHasherConfigException(
                message: 'Invalid bcrypt cost parameter',
                context: "Cost must be between 4 and 31, got $this->cost",
                suggestion: 'Update config/hashing.php bcrypt cost to a value between 4 and 31',
            );
        }
    }
}
