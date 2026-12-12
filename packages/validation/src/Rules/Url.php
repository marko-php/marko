<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use InvalidArgumentException;
use Marko\Validation\Contracts\ParameterizedRuleInterface;
use Uri\WhatWg\Url as WhatWgUrl;

/**
 * A well-formed URL with a host, whose scheme is in the allow-list (http and https by default).
 *
 * Schemes compare case-insensitively. This is not an SSRF guard: `http://127.0.0.1/` and
 * `http://169.254.169.254/` pass, so check the resolved address before the server fetches a URL.
 */
class Url implements ParameterizedRuleInterface
{
    private const array DEFAULT_SCHEMES = ['http', 'https'];

    /**
     * @var array<string>
     */
    private readonly array $schemes;

    /**
     * @throws InvalidArgumentException when schemes are given but all are blank
     */
    public function __construct(
        string ...$schemes,
    ) {
        if ($schemes === []) {
            $this->schemes = self::DEFAULT_SCHEMES;

            return;
        }

        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (string $scheme): string => strtolower(trim($scheme)), $schemes),
            static fn (string $scheme): bool => $scheme !== '',
        )));

        if ($normalized === []) {
            throw new InvalidArgumentException(
                'The url rule needs at least one scheme when a list is given, e.g. url:http,https,ftp',
            );
        }

        $this->schemes = $normalized;
    }

    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        if (
            $value === null
            || $value === ''
        ) {
            return true;
        }

        if (
            !is_string($value)
            || filter_var($value, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $url = WhatWgUrl::parse($value);

        return $url !== null
            && in_array($url->getScheme(), $this->schemes, true)
            && $url->getAsciiHost() !== null
            && $url->getAsciiHost() !== '';
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field must be a valid URL using one of these schemes: {$this->listed()}.";
    }

    public function parameters(): array
    {
        return [
            'schemes' => $this->listed(),
        ];
    }

    private function listed(): string
    {
        return implode(', ', $this->schemes);
    }
}
