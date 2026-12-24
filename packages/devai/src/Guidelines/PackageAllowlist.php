<?php

declare(strict_types=1);

namespace Marko\DevAi\Guidelines;

use Marko\Config\ConfigRepositoryInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;

/**
 * The devai.guidelines.allow_packages rule, shared by everything devai copies out of
 * an installed package (guidelines and skills): marko/* packages are always allowed;
 * any other package is allowed when no allowlist is configured (null) or when it is
 * named in the configured list.
 */
readonly class PackageAllowlist
{
    private const string FIRST_PARTY_PREFIX = 'marko/';

    private const string ALLOW_PACKAGES_KEY = 'devai.guidelines.allow_packages';

    public function __construct(
        private ?ConfigRepositoryInterface $configRepository = null,
    ) {}

    /**
     * Whether a package ships with Marko itself.
     */
    public static function isFirstParty(
        string $packageName,
    ): bool {
        return str_starts_with($packageName, self::FIRST_PARTY_PREFIX);
    }

    /**
     * @throws DevAiInstallException when devai.guidelines.allow_packages is neither null nor a list of package names
     */
    public function allows(
        string $packageName,
    ): bool {
        $allowPackages = $this->allowPackages();

        return $allowPackages === null
            || self::isFirstParty($packageName)
            || in_array($packageName, $allowPackages, true);
    }

    /**
     * Fail loudly on an invalid allowlist even when there is no package to check.
     *
     * @throws DevAiInstallException
     */
    public function assertValid(): void
    {
        $this->allowPackages();
    }

    /**
     * @return list<string>|null null when every package is allowed
     * @throws DevAiInstallException
     */
    private function allowPackages(): ?array
    {
        if ($this->configRepository?->has(self::ALLOW_PACKAGES_KEY) !== true) {
            return null;
        }

        $value = $this->configRepository->get(self::ALLOW_PACKAGES_KEY);

        if ($value === null) {
            return null;
        }

        if (
            !is_array($value)
            || !array_is_list($value)
            || array_filter($value, 'is_string') !== $value
        ) {
            throw DevAiInstallException::invalidConfig(
                key: self::ALLOW_PACKAGES_KEY,
                expected: 'a list of package names (e.g. [\'acme/blog\'])',
                value: $value,
            );
        }

        return $value;
    }
}
