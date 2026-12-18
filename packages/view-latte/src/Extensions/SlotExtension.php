<?php

declare(strict_types=1);

namespace Marko\View\Latte\Extensions;

use Generator;
use Latte\Compiler\Nodes\StatementNode;
use Latte\Compiler\PrintContext;
use Latte\Compiler\Tag;
use Latte\Engine;
use Latte\Extension;
use Marko\View\Slot;

class SlotExtension extends Extension
{
    /**
     * Bump when the compiled `slot` output changes, so Latte recompiles cached templates.
     */
    private const int COMPILED_OUTPUT_VERSION = 2;

    public function getCacheKey(
        Engine $engine,
    ): int {
        return self::COMPILED_OUTPUT_VERSION;
    }

    public function getTags(): array
    {
        return [
            'slot' => [SlotNode::class, 'create'],
        ];
    }
}

/**
 * @phpstan-consistent-constructor
 */
class SlotNode extends StatementNode
{
    public string $name;

    public static function create(
        Tag $tag,
    ): Generator {
        $tag->expectArguments();
        $node = $tag->node = new static();
        $node->name = $tag->parser->stream->consume()->text;
        yield;

        return $node;
    }

    public function print(
        PrintContext $context,
    ): string {
        $nonce = '$' . Slot::NONCE_VARIABLE;

        return $context->format(
            'echo \Marko\View\Slot::render('
                . 'isset($slots) && is_array($slots) ? $slots : null, '
                . '%dump, '
                . "isset($nonce) && is_string($nonce) ? $nonce : null"
                . ') %line;',
            $this->name,
            $this->position,
        );
    }

    public function &getIterator(): Generator
    {
        false
            && yield;
    }
}
