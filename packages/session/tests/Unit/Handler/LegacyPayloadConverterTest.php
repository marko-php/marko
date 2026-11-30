<?php

declare(strict_types=1);

use Marko\Session\Handler\LegacyPayloadConverter;

class LegacyPayloadProbe
{
    public static bool $woken = false;

    public function __construct(
        public string $name = 'x',
    ) {}

    /** @noinspection PhpUnused - Invoked by unserialize() when the probe is instantiated */
    public function __wakeup(): void
    {
        self::$woken = true;
    }
}

describe('LegacyPayloadConverter', function (): void {
    it('never unserializes objects from a legacy session payload', function (): void {
        LegacyPayloadProbe::$woken = false;
        $object = serialize(new LegacyPayloadProbe('a|b'));
        LegacyPayloadProbe::$woken = false;

        $converted = new LegacyPayloadConverter()->convert('probe|' . $object . 'n|i:1;');

        expect($converted)->toBe('a:2:{s:5:"probe";' . $object . 's:1:"n";i:1;}')
            ->and(LegacyPayloadProbe::$woken)->toBeFalse();
    });

    it('leaves an undecodable payload unchanged so session start fails loudly', function (string $payload): void {
        expect(new LegacyPayloadConverter()->convert($payload))->toBe($payload);
    })->with([
        'no key separator' => ['garbage'],
        'truncated string' => ['k|s:10:"abc";'],
        'string length mismatch' => ['k|s:2:"abc";'],
        'unknown type' => ['k|x:1;'],
        'missing terminator' => ['k|i:1'],
        'unclosed array' => ['k|a:1:{i:0;i:1;'],
        'array short of members' => ['k|a:2:{i:0;i:1;}'],
        'back reference' => ['k|a:2:{i:0;O:8:"stdClass":0:{}i:1;r:2;}'],
        'value reference' => ['k|a:2:{i:0;i:1;i:1;R:2;}'],
    ]);

    it('converts every scalar type and nested structures byte for byte', function (): void {
        $values = [
            'n' => null,
            't' => true,
            'i' => -7,
            'f' => 1.0E+25,
            'nan' => NAN,
            'inf' => -INF,
            's' => "multi\nline|\"q\";",
            'a' => ['x' => ['y' => [1, 2.5, 'z']]],
        ];
        $legacy = '';

        foreach ($values as $key => $value) {
            $legacy .= $key . '|' . serialize($value);
        }

        expect(new LegacyPayloadConverter()->convert($legacy))->toBe(serialize($values));
    });
});
