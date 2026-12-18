<?php

declare(strict_types=1);

namespace Marko\Forms\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use Marko\Forms\Exceptions\FormsException;

#[ConfigSection('forms')]
readonly class FormsConfig
{
    /**
     * @param list<string> $neverFlash Dot paths of the input fields that are never flashed
     * @param string $fallbackRedirect The path to redirect to when the request has no same-origin Referer
     * @param bool $redirectsExpiredCsrfToken Whether a form posted with an expired CSRF token goes back to the form instead of a bare 419
     * @param string $expiredCsrfTokenMessage The message shown when a form is posted with an expired CSRF token
     *
     * @throws FormsException When a never_flash entry is blank, or the fallback redirect is not a local path
     */
    public function __construct(
        #[ListOf('string')] public array $neverFlash,
        public string $fallbackRedirect,
        #[ConfigKey('csrf_expired.redirect')] public bool $redirectsExpiredCsrfToken,
        #[ConfigKey('csrf_expired.message')] public string $expiredCsrfTokenMessage,
    ) {
        foreach ($neverFlash as $field) {
            if (trim($field) === '') {
                throw FormsException::invalidNeverFlashField($field);
            }
        }

        // '//host' and '/\host' are protocol-relative URLs to another site in browsers
        if (
            !str_starts_with($fallbackRedirect, '/')
            || str_starts_with($fallbackRedirect, '//')
            || str_starts_with($fallbackRedirect, '/\\')
        ) {
            throw FormsException::invalidFallbackRedirect($fallbackRedirect);
        }
    }
}
