<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use Marko\Core\Contracts\UploadedFileInterface;
use Marko\Validation\Contracts\ParameterizedRuleInterface;

/**
 * The uploaded file is no larger than the given size in kilobytes (1 KB = 1024 bytes).
 */
readonly class MaxSize extends AbstractFileRule implements ParameterizedRuleInterface
{
    public function __construct(
        private int|float $kilobytes,
    ) {}

    public function parameters(): array
    {
        return [
            'max' => $this->kilobytes,
        ];
    }

    protected function passesFile(
        UploadedFileInterface $file,
    ): bool {
        return $file->size() / 1024 <= $this->kilobytes;
    }

    protected function fileMessage(
        string $field,
    ): string {
        return "The $field field must not be larger than $this->kilobytes kilobytes.";
    }
}
