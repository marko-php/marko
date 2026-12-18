<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

readonly class AttributeArgument
{
    /**
     * @param string $attribute Full class name of the attribute, without a leading backslash
     * @param int $position Zero based position of the argument
     * @param ?string $name Name of a named argument
     * @param bool $inArray True when the cursor is in the array that is the argument
     * @param ?string $quote `'`, `"` or null when the value is not in a string
     * @param string $partial The value as typed, without the quote
     * @param int $start Byte offset where the replaced range starts
     * @param int $end Byte offset where the replaced range ends
     */
    public function __construct(
        public string $attribute,
        public int $position,
        public ?string $name,
        public bool $inArray,
        public ?string $quote,
        public string $partial,
        public int $start,
        public int $end,
    ) {}
}
