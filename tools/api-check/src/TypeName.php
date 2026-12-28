<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use PhpParser\Node\ComplexType;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;

/**
 * Writes a type in one normal form, so formatting is never a difference: union and intersection members
 * are sorted, and a single type that also allows null is always "?Type".
 */
class TypeName
{
    public static function of(
        Identifier|Name|ComplexType|null $type,
    ): ?string {
        return match (true) {
            $type === null => null,
            $type instanceof NullableType => self::union([self::of($type->type), 'null']),
            $type instanceof UnionType => self::union(
                array_map(
                    fn (Identifier|Name|IntersectionType $member): string => self::member($member),
                    $type->types,
                ),
            ),
            $type instanceof IntersectionType => self::sorted(
                '&',
                array_map(fn (Name|Identifier $member): string => self::of($member), $type->types),
            ),
            $type instanceof Identifier => $type->toLowerString(),
            default => $type->toString(),
        };
    }

    /**
     * The two types of a change, for a message. An undeclared type is called "none".
     */
    public static function fromTo(
        ?string $old,
        ?string $new,
    ): string {
        return sprintf('from %s to %s', $old ?? 'none', $new ?? 'none');
    }

    private static function member(
        Identifier|Name|IntersectionType $type,
    ): string {
        return $type instanceof IntersectionType
            ? '(' . self::of($type) . ')'
            : self::of($type);
    }

    /**
     * @param array<string> $members
     */
    private static function union(
        array $members,
    ): string {
        $others = array_values(array_diff($members, ['null']));

        return (count($members) === 2 && count($others) === 1 && !str_starts_with($others[0], '('))
            ? "?$others[0]"
            : self::sorted('|', $members);
    }

    /**
     * @param array<string> $members
     */
    private static function sorted(
        string $separator,
        array $members,
    ): string {
        sort($members, SORT_STRING);

        return implode($separator, $members);
    }
}
