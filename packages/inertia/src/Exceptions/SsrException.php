<?php

declare(strict_types=1);

namespace Marko\Inertia\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class SsrException extends MarkoException
{
    private const int ANSWER_LIMIT = 500;

    public static function unusableAnswer(
        string $url,
        string $answer,
    ): self {
        return new self(
            message: sprintf(
                'The Inertia SSR server at %s gave an answer Marko cannot use: %s',
                $url,
                mb_substr($answer, 0, self::ANSWER_LIMIT),
            ),
            context: sprintf('While rendering a page through the Inertia SSR server at %s', $url),
            suggestion: 'Check that inertia.ssr.url points to the base URL of an Inertia SSR server, and look at that server\'s own output for a rendering error.',
        );
    }
}
