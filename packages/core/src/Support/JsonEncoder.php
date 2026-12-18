<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use AllowDynamicProperties;
use ArrayIterator;
use ArrayObject;
use Closure;
use DateTimeInterface;
use JsonException;
use JsonSerializable;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Exceptions\UnencodableValueException;
use ReflectionClass;
use SimpleXMLElement;
use stdClass;
use Traversable;
use UnitEnum;
use Uri\Rfc3986\Uri as Rfc3986Uri;
use Uri\WhatWg\Url as WhatWgUrl;

/**
 * Encodes a value as JSON for a client or another system, writing every
 * date as an RFC 3339 string such as `2026-12-18T09:30:00-05:00` and every
 * URI as its string. An object whose data JSON would lose, because it would
 * become an empty object, throws an UnencodableValueException that names its
 * class and its path in the value.
 *
 * Use it for JSON that leaves the app. JSON that Marko stores and reads back
 * itself uses `json_encode()`.
 *
 *     $body = JsonEncoder::encode(['createdAt' => $post->createdAt]);
 */
class JsonEncoder
{
    private const int MAX_DEPTH = 512;

    private const string FINE = 'fine';

    /** the class may be an engine object whose JSON form only json_encode() knows */
    private const string PROBE = 'probe';

    private const string REFUSE = 'refuse';

    /** @var array<class-string, string> what an empty-looking object of each class does; a class never changes in a process */
    private static array $decisions = [];

    /** @var array<int, true> ids of the objects on the path from the given value to the one being read */
    private array $ancestors = [];

    private int $depth = 0;

    /** @var array<int, int|string> the key of each level on the way down, valid up to $depth; deeper entries are stale */
    private array $keys = [];

    private function __construct() {}

    /**
     * @throws JsonException|HiddenPropertyException
     */
    public static function encode(
        mixed $value,
        int $flags = 0,
    ): string {
        return json_encode(self::normalize($value), $flags | JSON_THROW_ON_ERROR);
    }

    /**
     * The value with every date and URI replaced by its string, for code that hands it to another
     * JSON encoder. An object whose data JSON would lose throws an UnencodableValueException with
     * its class and path. It throws a JsonException when the value contains itself or is nested
     * deeper than 512 levels, as json_encode() would, and a HiddenPropertyException for a #[Hidden]
     * attribute on a property that JSON never contains.
     *
     * @throws JsonException|HiddenPropertyException
     */
    public static function normalize(
        mixed $value,
    ): mixed {
        $changed = false;

        return new self()->walk($value, $changed);
    }

    /**
     * Returns the value itself unless something in it was replaced, and then sets $changed.
     *
     * @throws JsonException|HiddenPropertyException
     */
    private function walk(
        mixed $value,
        bool &$changed,
    ): mixed {
        if (is_array($value)) {
            return $this->walkArray($value, $changed);
        }

        if (!is_object($value)) {
            return $value;
        }

        $id = spl_object_id($value);

        if (isset($this->ancestors[$id])) {
            throw new JsonException('Recursion detected', JSON_ERROR_RECURSION);
        }

        $this->ancestors[$id] = true;
        $result = $value instanceof JsonSerializable
            ? $this->walkSerializable($value, $changed)
            : $this->walkObject($value, $changed, replace: false);
        unset($this->ancestors[$id]);

        return $result;
    }

    /**
     * @param array<array-key, mixed> $items
     * @return array<array-key, mixed>
     * @throws JsonException|HiddenPropertyException
     */
    private function walkArray(
        array $items,
        bool &$changed,
    ): array {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        $itemsChanged = false;
        $result = [];

        foreach ($items as $key => $item) {
            if (
                !is_array($item)
                && !is_object($item)
            ) {
                $result[$key] = $item;

                continue;
            }

            $this->keys[$this->depth - 1] = $key;
            $result[$key] = $this->walk($item, $itemsChanged);
        }

        $this->depth--;

        if (!$itemsChanged) {
            return $items;
        }

        $changed = true;

        return $result;
    }

    /**
     * @throws JsonException|HiddenPropertyException
     */
    private function walkSerializable(
        JsonSerializable $object,
        bool &$changed,
    ): mixed {
        $changed = true;
        $serialized = $object->jsonSerialize();

        if ($serialized === $object) {
            return $this->walkObject($object, $changed, replace: true);
        }

        $ignored = false;

        return $this->walk($serialized, $ignored);
    }

    /**
     * @param bool $replace always return a new object, as when jsonSerialize() returned the object itself
     * @throws JsonException|HiddenPropertyException
     */
    private function walkObject(
        object $object,
        bool &$changed,
        bool $replace,
    ): object|string {
        if ($object instanceof DateTimeInterface) {
            $changed = true;

            return $object->format(DateTimeInterface::ATOM);
        }

        if ($object instanceof Rfc3986Uri) {
            $changed = true;

            return $object->toRawString();
        }

        if ($object instanceof WhatWgUrl) {
            $changed = true;

            return $object->toAsciiString();
        }

        if ($object instanceof UnitEnum) {
            return $object;
        }

        $readsItems = $object instanceof ArrayObject
            || $object instanceof ArrayIterator;
        $items = $readsItems
            ? $object->getArrayCopy()
            : get_object_vars($object);

        if ($items === []) {
            $this->assertWritable($object);
        }

        $itemsChanged = $replace;
        $hidden = $readsItems ? [] : HiddenProperties::of($object::class);

        if ($hidden !== []) {
            $items = array_diff_key($items, $hidden);
            $itemsChanged = true;
        }

        $walked = $this->walkArray($items, $itemsChanged);

        if (!$itemsChanged) {
            return $object;
        }

        $changed = true;

        return (object) $walked;
    }

    /**
     * @throws JsonException
     */
    private function assertWritable(
        object $object,
    ): void {
        $decision = self::$decisions[$object::class] ??= $this->decide($object);

        if (
            $decision === self::FINE
            || (
                $decision === self::PROBE
                && json_encode($object) !== '{}'
            )
        ) {
            return;
        }

        throw UnencodableValueException::forObject(
            class: get_debug_type($object),
            path: $this->path(),
            context: 'JSON would hold an empty object, {}, and the data would be lost',
            suggestion: $this->suggestionFor($object, $decision),
        );
    }

    private function decide(
        object $object,
    ): string {
        if (
            $object instanceof stdClass
            || $object instanceof ArrayObject
            || $object instanceof ArrayIterator
            || $object instanceof SimpleXMLElement
        ) {
            return self::FINE;
        }

        $class = new ReflectionClass($object);

        if ($this->hasEngineAncestor($class)) {
            return self::PROBE;
        }

        return $this->losesPrivateState($class) ? self::REFUSE : self::FINE;
    }

    /**
     * A plain class declares no public property, has non-public ones, and cannot hold undeclared public data.
     *
     * @param ReflectionClass<covariant object> $class
     */
    private function losesPrivateState(
        ReflectionClass $class,
    ): bool {
        $hasNonPublic = false;

        for (
            $current = $class;
            $current !== false;
            $current = $current->getParentClass()
        ) {
            if ($current->getAttributes(AllowDynamicProperties::class) !== []) {
                return false;
            }

            foreach ($current->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }

                if ($property->isPublic()) {
                    return false;
                }

                $hasNonPublic = true;
            }
        }

        return $hasNonPublic;
    }

    private function suggestionFor(
        object $object,
        string $decision,
    ): string {
        return match (true) {
            $decision === self::REFUSE => 'Implement JsonSerializable, make the properties public, or pass an array of the fields to send',
            $object instanceof Closure => 'Call the closure and pass its result',
            $object instanceof Traversable => 'Pass an array, for example with iterator_to_array()',
            default => 'Pass the data to send as an array, a string or a number',
        };
    }

    private function path(): string
    {
        $path = '';

        foreach (array_slice($this->keys, 0, $this->depth) as $key) {
            $path .= $this->pathSegment($key, $path === '');
        }

        return $path;
    }

    private function pathSegment(
        int|string $key,
        bool $first,
    ): string {
        if (is_int($key)) {
            return "[$key]";
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1) {
            return $first ? $key : ".$key";
        }

        return '[' . json_encode($key, JSON_INVALID_UTF8_SUBSTITUTE) . ']';
    }

    /**
     * @param ReflectionClass<covariant object> $class
     */
    private function hasEngineAncestor(
        ReflectionClass $class,
    ): bool {
        while (
            $class !== false
            && !$class->isInternal()
        ) {
            $class = $class->getParentClass();
        }

        return $class !== false;
    }
}
