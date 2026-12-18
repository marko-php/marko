<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use ArrayIterator;
use ArrayObject;
use DateTimeInterface;
use JsonException;
use JsonSerializable;
use UnitEnum;

/**
 * Encodes a value as JSON for a client or another system, writing every
 * date as an RFC 3339 string such as `2026-12-18T09:30:00-05:00`.
 *
 * Use it for JSON that leaves the app. JSON that Marko stores and reads back
 * itself uses `json_encode()`.
 *
 *     $body = JsonEncoder::encode(['createdAt' => $post->createdAt]);
 */
class JsonEncoder
{
    private const int MAX_DEPTH = 512;

    /** @var array<int, true> ids of the objects on the path from the given value to the one being read */
    private array $ancestors = [];

    private int $depth = 0;

    private function __construct() {}

    /**
     * @throws JsonException
     */
    public static function encode(
        mixed $value,
        int $flags = 0,
    ): string {
        return json_encode(self::normalize($value), $flags | JSON_THROW_ON_ERROR);
    }

    /**
     * The value with every date replaced, for code that hands it to another JSON encoder.
     *
     * @throws JsonException when it contains itself or is nested deeper than 512 levels, as json_encode() would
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
     * @throws JsonException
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
     * @throws JsonException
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
     * @throws JsonException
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
     * @throws JsonException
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

        if ($object instanceof UnitEnum) {
            return $object;
        }

        $items = ($object instanceof ArrayObject || $object instanceof ArrayIterator)
            ? $object->getArrayCopy()
            : get_object_vars($object);
        $itemsChanged = $replace;
        $walked = $this->walkArray($items, $itemsChanged);

        if (!$itemsChanged) {
            return $object;
        }

        $changed = true;

        return (object) $walked;
    }
}
