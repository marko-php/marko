<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Exceptions\ConfigException;

#[ConfigSection('authentication-token')]
readonly class TokenConfig
{
    /**
     * @param int|null $expirationDays Default lifetime, in days, of a token created without an explicit expiry; null means such tokens never expire
     *
     * @throws ConfigException When the number of days is below 1
     */
    public function __construct(
        #[ConfigKey('token_expiration_days')] public ?int $expirationDays,
    ) {
        if (
            $expirationDays !== null
            && $expirationDays < 1
        ) {
            throw new ConfigException(
                message: 'Configuration key "authentication-token.token_expiration_days" must be a positive integer or null',
                context: sprintf('Got %s', var_export($expirationDays, true)),
                suggestion: 'Set it to the number of days a new personal access token stays valid (e.g. 365), or null for tokens that never expire unless createToken() is given an expiresAt.',
            );
        }
    }
}
