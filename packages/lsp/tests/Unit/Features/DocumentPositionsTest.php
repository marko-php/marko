<?php

declare(strict_types=1);

use Marko\Lsp\Features\DocumentPositions;

it('converts between LSP positions and byte offsets when the line has accents and emoji', function (): void {
    $text = "a😀é\nb";
    $positions = new DocumentPositions($text);

    // "a" is 1 unit and 1 byte, the emoji 2 units and 4 bytes, "é" 1 unit and 2 bytes
    expect($positions->offsetAt(0, 0))->toBe(0)
        ->and($positions->offsetAt(0, 1))->toBe(1)
        ->and($positions->offsetAt(0, 3))->toBe(5)
        ->and($positions->offsetAt(0, 4))->toBe(7)
        ->and($positions->offsetAt(1, 0))->toBe(8)
        ->and($positions->positionAt(5))->toBe(['line' => 0, 'character' => 3])
        ->and($positions->positionAt(7))->toBe(['line' => 0, 'character' => 4])
        ->and($positions->positionAt(9))->toBe(['line' => 1, 'character' => 1])
        // a character past the end of the line stays on the line, also before "\r\n"
        ->and($positions->offsetAt(0, 99))->toBe(7)
        ->and(new DocumentPositions("ab\r\ncd")->offsetAt(0, 99))->toBe(2)
        ->and($positions->offsetAt(9, 0))->toBe(strlen($text));
});
