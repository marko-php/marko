<?php

declare(strict_types=1);

namespace Marko\Forms\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Forms\Exceptions\FormsException;

readonly class FormsConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * Dot paths of the input fields that are never flashed.
     *
     * @return list<string>
     *
     * @throws FormsException When an entry is not a non-empty string
     */
    public function neverFlash(): array
    {
        $fields = [];

        foreach ($this->config->getArray('forms.never_flash') as $field) {
            if (
                !is_string($field)
                || trim($field) === ''
            ) {
                throw FormsException::invalidNeverFlashField($field);
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * The path to redirect to when the request has no same-origin Referer.
     *
     * @throws FormsException When the value is not a local path
     */
    public function fallbackRedirect(): string
    {
        $path = $this->config->getString('forms.fallback_redirect');

        // '//host' and '/\host' are protocol-relative URLs to another site in browsers
        if (
            !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_starts_with($path, '/\\')
        ) {
            throw FormsException::invalidFallbackRedirect($path);
        }

        return $path;
    }

    /**
     * Whether a form posted with an expired CSRF token goes back to the form instead of a bare 419.
     *
     * @throws ConfigNotFoundException
     */
    public function redirectsExpiredCsrfToken(): bool
    {
        return $this->config->getBool('forms.csrf_expired.redirect');
    }

    /**
     * The message shown when a form is posted with an expired CSRF token.
     *
     * @throws ConfigNotFoundException|FormsException When the key is missing, or the message is empty or blank
     */
    public function expiredCsrfTokenMessage(): string
    {
        $message = $this->config->getString('forms.csrf_expired.message');

        if (trim($message) === '') {
            throw FormsException::blankExpiredCsrfTokenMessage();
        }

        return $message;
    }
}
