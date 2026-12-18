<?php

declare(strict_types=1);

namespace TypesafeAi\Request;

/**
 * Mirrors the official SDK, whose request serializer sends `NaN`, `Infinity` and `-Infinity` as the
 * strings "NaN", "Infinity" and "-Infinity": in the body since 0.7.4, and in the question fields
 * (`instructions` and `criteria`) since 0.7.6, which 0.7.4 still sent as `null`. `json_encode()`
 * has no option for this: it throws a `\JsonException`.
 *
 * An object that is neither a plain `\stdClass` nor a `\JsonSerializable` is left to
 * `json_encode()` and its own rules: the public properties of an object, the elements of an
 * `\ArrayObject`, the value of an enum, a date. Those rules are not repeated here, because a copy
 * of them would drift from the real ones. The price is that a non-finite number inside such an
 * object still makes `json_encode()` throw a `\JsonException`, as it always did.
 *
 * Arrays and plain objects are copied, never written to: an element can be a PHP reference to a
 * variable of the caller's, and a write would change that variable.
 *
 * The walk is recursive, with two or three calls per level of nesting: under Xdebug's develop mode,
 * whose `xdebug.max_nesting_level` is 512 by default, a value nested a few hundred levels deep
 * stops with Xdebug's error before `json_encode()` sees it.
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

    public static function replace(mixed $value): mixed
    {
        $tooDeep = false;
        $replaced = self::walk($value, 0, [], $tooDeep);

        return $tooDeep ? $value : $replaced;
    }

    /**
     * @param array<int, true> $beingWalked Every call gets its own copy, so that siblings do not
     *     see each other: an object that appears twice side by side is not a cycle.
     */
    private static function walk(mixed $value, int $depth, array $beingWalked, bool &$tooDeep): mixed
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
            return self::walkMembers($value, $depth, $beingWalked, $tooDeep);
        }

        if (!is_object($value)) {
            return $value;
        }

        $id = spl_object_id($value);
        if (isset($beingWalked[$id])) {
            return $value;
        }
        $beingWalked[$id] = true;

        if ($value instanceof \JsonSerializable) {
            $serialized = $value->jsonSerialize();

            // `return $this` is a case json_encode() handles itself. A result of any other kind
            // takes the object's place, and so its depth: json_encode() does not count a
            // JsonSerializable as a level either.
            return $serialized === $value ? $value : self::walk($serialized, $depth, $beingWalked, $tooDeep);
        }

        // Exactly stdClass, not its subclasses: whatever else an object is, json_encode() knows.
        if (get_class($value) !== \stdClass::class) {
            return $value;
        }

        // The cast keeps names that are numbers, or empty, working as property names.
        return (object) self::walkMembers(get_object_vars($value), $depth, $beingWalked, $tooDeep);
    }

    /**
     * The result is a copy, not $members written into: a member can be a PHP reference.
     *
     * @param array<array-key, mixed> $members
     * @param array<int, true> $beingWalked
     *
     * @return array<array-key, mixed>
     */
    private static function walkMembers(array $members, int $depth, array $beingWalked, bool &$tooDeep): array
    {
        if ($depth >= self::MAX_DEPTH) {
            $tooDeep = true;

            return $members;
        }

        $walked = [];
        foreach ($members as $key => $member) {
            $walked[$key] = self::walk($member, $depth + 1, $beingWalked, $tooDeep);
            if ($tooDeep) {
                break;
            }
        }

        return $walked;
    }
}
