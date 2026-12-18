<?php

declare(strict_types=1);

namespace TypesafeAi\Request;

/**
 * Replaces the numbers that JSON cannot hold with the strings the official SDK sends for them:
 * `NAN` as `"NaN"`, `INF` as `"Infinity"` and `-INF` as `"-Infinity"`.
 *
 * Mirrors the official SDK. Since 0.7.4 the serializer of its request body writes such a number as
 * a string, and since 0.7.6 it does the same in the question fields (`instructions` and
 * `criteria`), which 0.7.4 still sent as `null`. `json_encode()` has no option for this: it throws
 * a `\JsonException`. So {@see References::encode()} passes the request through
 * {@see self::replace()} first, and encodes what comes back.
 *
 * The walk goes into arrays, into plain `\stdClass` objects, and into what a `\JsonSerializable`
 * returns. For a `\JsonSerializable`, an {@see Image} included, it calls `jsonSerialize()` once, as
 * `json_encode()` would, and walks the result in the object's place. That is why it has to run
 * while the {@see References} context of the encoding is active: the `jsonSerialize()` of an image
 * reports the image to that context. A `\JsonSerializable` that returns itself is left to
 * `json_encode()`, which handles that case on its own, and so calls `jsonSerialize()` once more.
 *
 * Every other object is left as it is, and `json_encode()` applies its own rules to it: the public
 * properties of an object, the elements of an `\ArrayObject`, the value of an enum, a date. Those
 * rules are not repeated here, because a copy of them would drift from the real ones. The price is
 * that a non-finite number inside such an object still makes `json_encode()` throw a
 * `\JsonException`, as it always did.
 *
 * What the caller passes in is never modified. Arrays and plain objects are copied as they are
 * walked, never written to: an element can be a PHP reference to a variable of the caller's, and a
 * write would change that variable. Keys and their order are kept, so that a list stays a list and
 * a map stays a map. A value without a non-finite number is encoded to the same JSON with this walk
 * as without it.
 *
 * A value that contains itself is left for `json_encode()` to report, as it always has. An object
 * that is met again while it is being walked is returned as it is. A value that is nested deeper
 * than the 512 levels `json_encode()` accepts cannot be encoded, whatever is replaced in it: the
 * walk gives up on it at once and returns the value as it was, for `json_encode()` to refuse. That
 * also ends a cycle of PHP references between arrays, instead of walking it round and round.
 *
 * @internal
 */
final class NonFiniteNumbers
{
    /**
     * The depth `json_encode()` accepts by default.
     */
    private const int MAX_DEPTH = 512;

    private function __construct()
    {
    }

    /**
     * $value with every non-finite float in it replaced by its string, in the places the class
     * documentation lists. $value itself is left as it was, and is what comes back when it is
     * nested deeper than `json_encode()` accepts.
     */
    public static function replace(mixed $value): mixed
    {
        $tooDeep = false;
        $replaced = self::walk($value, 0, [], $tooDeep);

        return $tooDeep ? $value : $replaced;
    }

    /**
     * @param int $depth How many arrays and plain objects enclose $value.
     * @param array<int, true> $path The objects being walked at the moment, by `spl_object_id()`.
     *     Every call gets its own copy, so that siblings do not see each other: an object that
     *     appears twice side by side is not a cycle.
     * @param bool $tooDeep Set when a container is nested deeper than `json_encode()` accepts.
     */
    private static function walk(mixed $value, int $depth, array $path, bool &$tooDeep): mixed
    {
        if (is_float($value)) {
            return match (true) {
                is_nan($value) => 'NaN',
                $value === INF => 'Infinity',
                $value === -INF => '-Infinity',
                default => $value,
            };
        }

        if (is_array($value)) {
            return self::walkMembers($value, $depth, $path, $tooDeep);
        }

        if (!is_object($value)) {
            return $value;
        }

        $id = spl_object_id($value);
        if (isset($path[$id])) {
            // A cycle: json_encode() reports it, as it always has.
            return $value;
        }
        $path[$id] = true;

        if ($value instanceof \JsonSerializable) {
            $serialized = $value->jsonSerialize();

            // `return $this` is a case json_encode() handles itself. A result of any other kind
            // takes the object's place, and so its depth: json_encode() does not count a
            // JsonSerializable as a level either.
            return $serialized === $value ? $value : self::walk($serialized, $depth, $path, $tooDeep);
        }

        // Exactly stdClass, not its subclasses: whatever else an object is, json_encode() knows.
        if (get_class($value) !== \stdClass::class) {
            return $value;
        }

        // The cast keeps names that are numbers, or empty, working as property names.
        return (object) self::walkMembers(get_object_vars($value), $depth, $path, $tooDeep);
    }

    /**
     * A copy of the members of an array or a plain object, each of them walked, under the same key
     * and in the same place. It is a copy, not $members written into: a member can be a PHP
     * reference. A container nested too deep is not walked: $tooDeep is set instead.
     *
     * @param array<array-key, mixed> $members
     * @param int $depth How many arrays and plain objects enclose the container of $members.
     * @param array<int, true> $path
     * @param bool $tooDeep
     *
     * @return array<array-key, mixed>
     */
    private static function walkMembers(array $members, int $depth, array $path, bool &$tooDeep): array
    {
        if ($depth >= self::MAX_DEPTH) {
            $tooDeep = true;

            return $members;
        }

        $walked = [];
        foreach ($members as $key => $member) {
            $walked[$key] = self::walk($member, $depth + 1, $path, $tooDeep);
            if ($tooDeep) {
                break;
            }
        }

        return $walked;
    }
}
