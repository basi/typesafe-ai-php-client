<?php

declare(strict_types=1);

namespace TypesafeAi\Tests\Unit\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TypesafeAi\Request\Image;
use TypesafeAi\Request\NonFiniteNumbers;
use TypesafeAi\Request\References;
use TypesafeAi\Tests\Support\Suit;

final class NonFiniteNumbersTest extends TestCase
{
    private string|false $xdebugNestingLevel = false;

    protected function setUp(): void
    {
        $this->xdebugNestingLevel = ini_get('xdebug.max_nesting_level');

        if ($this->xdebugNestingLevel !== false) {
            // Some tests nest 512 levels, deeper than the recursive walk goes within Xdebug's default.
            ini_set('xdebug.max_nesting_level', '2048');
        }
    }

    protected function tearDown(): void
    {
        if ($this->xdebugNestingLevel !== false) {
            ini_set('xdebug.max_nesting_level', $this->xdebugNestingLevel);
        }
    }

    /**
     * @return iterable<string, array{0: float, 1: string}>
     */
    public static function nonFiniteNumberProvider(): iterable
    {
        yield 'NAN' => [NAN, 'NaN'];
        yield 'a NaN with its sign bit set' => [-NAN, 'NaN'];
        yield 'a NaN that is computed' => [fdiv(0, 0), 'NaN'];
        yield 'INF' => [INF, 'Infinity'];
        yield 'an overflow' => [PHP_FLOAT_MAX * 2, 'Infinity'];
        yield '-INF' => [-INF, '-Infinity'];
        yield 'a negative overflow' => [-PHP_FLOAT_MAX * 2, '-Infinity'];
    }

    #[Test]
    #[DataProvider('nonFiniteNumberProvider')]
    public function replacesANonFiniteNumberWithItsString(float $number, string $expected): void
    {
        self::assertSame($expected, NonFiniteNumbers::replace($number));
    }

    /**
     * @return iterable<string, array{0: float}>
     */
    public static function finiteNumberProvider(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative zero' => [-0.0];
        yield 'a whole number' => [1.0];
        yield 'a fraction' => [0.1];
        yield 'a negative number' => [-2.5];
        yield 'a very large number' => [1e100];
        yield 'the largest number' => [PHP_FLOAT_MAX];
        yield 'the smallest normal number' => [PHP_FLOAT_MIN];
        yield 'the smallest number above zero' => [4.9E-324];
    }

    #[Test]
    #[DataProvider('finiteNumberProvider')]
    public function leavesAFiniteNumberAlone(float $number): void
    {
        $replaced = NonFiniteNumbers::replace($number);

        // Still a float, and the same one. `===` cannot tell 0.0 from -0.0, but the JSON can.
        self::assertSame($number, $replaced);
        self::assertSame(json_encode($number, JSON_THROW_ON_ERROR), json_encode($replaced, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function keepsTheSignOfANegativeZero(): void
    {
        self::assertSame('-0', json_encode(NonFiniteNumbers::replace(-0.0), JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function valueThatIsNotAFloatProvider(): iterable
    {
        yield 'an integer' => [42];
        yield 'zero' => [0];
        yield 'a string' => ['text'];
        yield 'an empty string' => [''];
        yield 'the string NaN' => ['NaN'];
        yield 'the string Infinity' => ['Infinity'];
        yield 'the string -Infinity' => ['-Infinity'];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'an empty array' => [[]];
    }

    #[Test]
    #[DataProvider('valueThatIsNotAFloatProvider')]
    public function leavesEverythingThatIsNotAFloatAlone(mixed $value): void
    {
        self::assertSame($value, NonFiniteNumbers::replace($value));
    }

    #[Test]
    public function aStringThatLooksLikeAReplacementIsLeftAsItIs(): void
    {
        $replaced = NonFiniteNumbers::replace(['NaN', NAN, '-Infinity', -INF]);

        self::assertSame(['NaN', 'NaN', '-Infinity', '-Infinity'], $replaced);
    }

    /**
     * @return iterable<string, array{0: array<array-key, mixed>, 1: string}>
     */
    public static function arrayShapeProvider(): iterable
    {
        yield 'a list' => [[1, NAN, 'x', INF, null], '[1,"NaN","x","Infinity",null]'];
        yield 'a list of one' => [[NAN], '["NaN"]'];
        yield 'a map' => [['a' => NAN, 'b' => 1, 'c' => -INF], '{"a":"NaN","b":1,"c":"-Infinity"}'];
        yield 'a map with integer keys' => [[3 => NAN, 'a' => 1], '{"3":"NaN","a":1}'];
        yield 'integer keys out of order' => [[1 => NAN, 0 => 'x'], '{"1":"NaN","0":"x"}'];
        yield 'a list with a gap' => [[0 => 'a', 2 => INF], '{"0":"a","2":"Infinity"}'];
        yield 'an empty array next to a number' => [['a' => [], 'b' => NAN], '{"a":[],"b":"NaN"}'];
        yield 'lists and maps inside each other' => [
            ['list' => [['max' => INF], ['max' => 3]], 'map' => ['x' => [NAN, [-INF]]]],
            '{"list":[{"max":"Infinity"},{"max":3}],"map":{"x":["NaN",["-Infinity"]]}}',
        ];
    }

    /**
     * @param array<array-key, mixed> $value
     */
    #[Test]
    #[DataProvider('arrayShapeProvider')]
    public function replacesNumbersInArraysAndKeepsTheKeysTheirOrderAndWhetherItIsAList(
        array $value,
        string $expected,
    ): void {
        $replaced = NonFiniteNumbers::replace($value);

        self::assertIsArray($replaced);
        self::assertSame(array_keys($value), array_keys($replaced));
        self::assertSame(array_is_list($value), array_is_list($replaced));
        self::assertSame($expected, json_encode($replaced, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function replacesNumbersInPlainObjectsAndKeepsTheirPropertiesInOrder(): void
    {
        $object = (object) [
            'value' => NAN,
            'inner' => (object) ['max' => INF, 'min' => 1.5],
            'list' => [(object) ['min' => -INF]],
        ];

        $replaced = NonFiniteNumbers::replace($object);

        self::assertInstanceOf(\stdClass::class, $replaced);
        self::assertSame(
            '{"value":"NaN","inner":{"max":"Infinity","min":1.5},"list":[{"min":"-Infinity"}]}',
            json_encode($replaced, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function keepsPropertyNamesThatAreNumbersOrEmpty(): void
    {
        $object = json_decode('{"0": 1, "": 2, "7": {"8": 3}}', flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $object);
        $inner = $object->{'7'};
        self::assertInstanceOf(\stdClass::class, $inner);
        $object->{'0'} = NAN;
        $object->{''} = INF;
        $inner->{'8'} = -INF;

        $replaced = NonFiniteNumbers::replace($object);

        self::assertSame(
            '{"0":"NaN","":"Infinity","7":{"8":"-Infinity"}}',
            json_encode($replaced, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function anEmptyPlainObjectStaysAnObject(): void
    {
        self::assertSame('{}', json_encode(NonFiniteNumbers::replace(new \stdClass()), JSON_THROW_ON_ERROR));
        self::assertSame(
            '{"empty":{},"number":"NaN"}',
            json_encode(NonFiniteNumbers::replace(['empty' => new \stdClass(), 'number' => NAN]), JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function neverModifiesTheArraysAndObjectsItIsGiven(): void
    {
        $inner = (object) ['max' => INF];
        $object = (object) ['value' => NAN, 'inner' => $inner];
        $array = ['object' => $object, 'number' => -INF, 'list' => [NAN]];

        $replaced = NonFiniteNumbers::replace($array);

        self::assertNotSame($array, $replaced);
        self::assertIsArray($replaced);
        self::assertNotSame($object, $replaced['object']);
        self::assertNan($object->value);
        self::assertInfinite($inner->max);
        self::assertSame($inner, $object->inner);
        self::assertInfinite($array['number']);
        self::assertNan($array['list'][0]);
    }

    #[Test]
    public function neverWritesThroughAPhpReferenceInTheCallersData(): void
    {
        $number = NAN;
        $array = ['reference' => &$number, 'copy' => INF];
        $object = (object) ['reference' => &$number];

        $replaced = NonFiniteNumbers::replace([$array, $object]);

        self::assertSame(
            '[{"reference":"NaN","copy":"Infinity"},{"reference":"NaN"}]',
            json_encode($replaced, JSON_THROW_ON_ERROR),
        );
        self::assertNan($number);
        self::assertNan($array['reference']);
        self::assertNan($object->reference);
    }

    private static function jsonSerializableReturning(mixed $data): \JsonSerializable
    {
        return new class ($data) implements \JsonSerializable {
            public function __construct(private readonly mixed $data)
            {
            }

            public function jsonSerialize(): mixed
            {
                return $this->data;
            }
        };
    }

    #[Test]
    public function callsJsonSerializeOnceAndWalksWhatItReturns(): void
    {
        $serializable = new class (['max' => INF, 'list' => [NAN]]) implements \JsonSerializable {
            public int $calls = 0;

            /**
             * @param array<string, mixed> $data
             */
            public function __construct(private readonly array $data)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                $this->calls++;

                return $this->data;
            }
        };

        $replaced = NonFiniteNumbers::replace(['criteria' => $serializable]);

        self::assertSame(['criteria' => ['max' => 'Infinity', 'list' => ['NaN']]], $replaced);
        self::assertSame(1, $serializable->calls);
    }

    #[Test]
    public function walksWhatJsonSerializableValuesReturnWhateverTheyReturn(): void
    {
        $value = [
            'a number' => self::jsonSerializableReturning(NAN),
            'inside each other' => self::jsonSerializableReturning([
                'a' => self::jsonSerializableReturning(['b' => self::jsonSerializableReturning(-INF)]),
            ]),
            'a plain object' => self::jsonSerializableReturning((object) ['max' => INF]),
        ];

        $replaced = NonFiniteNumbers::replace($value);

        self::assertSame(
            '{"a number":"NaN","inside each other":{"a":{"b":"-Infinity"}},"a plain object":{"max":"Infinity"}}',
            json_encode($replaced, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function treatsAnImageLikeAnyOtherJsonSerializable(): void
    {
        $image = Image::fromBytes('image');

        $replaced = NonFiniteNumbers::replace(['photo' => $image, 'score' => NAN]);

        self::assertSame(['photo' => (string) $image, 'score' => 'NaN'], $replaced);
    }

    #[Test]
    public function leavesAJsonSerializableThatReturnsItselfToJsonEncode(): void
    {
        $itself = new class implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                $this->calls++;

                return $this;
            }
        };

        $replaced = NonFiniteNumbers::replace(['state' => $itself]);

        self::assertIsArray($replaced);
        self::assertSame($itself, $replaced['state']);
        self::assertSame(1, $itself->calls);
    }

    /**
     * @return iterable<string, array{0: \Closure(): object}>
     */
    public static function objectHoldingNanProvider(): iterable
    {
        yield 'an ArrayObject' => [static fn (): object => new \ArrayObject(['number' => NAN])];
        yield 'an object with a public property' => [
            static fn (): object => new class {
                public float $number = NAN;
            },
        ];
        yield 'an object of a subclass of stdClass' => [
            static fn (): object => new class extends \stdClass {
                public float $number = NAN;
            },
        ];
    }

    /**
     * @return iterable<string, array{0: \Closure(): object}>
     */
    public static function objectJsonEncodeKnowsProvider(): iterable
    {
        yield 'a backed enum case' => [static fn (): object => Suit::Hearts];
        yield 'a date' => [
            static fn (): object => new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('UTC')),
        ];
    }

    /**
     * @param \Closure(): object $make
     */
    #[Test]
    #[DataProvider('objectHoldingNanProvider')]
    #[DataProvider('objectJsonEncodeKnowsProvider')]
    public function leavesEveryOtherObjectToJsonEncode(\Closure $make): void
    {
        $object = $make();

        $replaced = NonFiniteNumbers::replace(['state' => [$object]]);

        self::assertIsArray($replaced);
        self::assertIsArray($replaced['state']);
        self::assertSame($object, $replaced['state'][0]);
        self::assertSame($object, NonFiniteNumbers::replace($object));
    }

    #[Test]
    public function anEnumCaseAndADateAreEncodedAsJsonEncodeWritesThemNextToAReplacedNumber(): void
    {
        $date = new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('UTC'));
        $value = ['suit' => Suit::Spades, 'date' => $date, 'number' => NAN];

        [$json] = References::encode($value);

        self::assertSame(
            json_encode(['suit' => 'spades', 'date' => $date, 'number' => 'NaN'], JSON_THROW_ON_ERROR),
            $json,
        );
    }

    /**
     * @param \Closure(): object $make
     */
    #[Test]
    #[DataProvider('objectHoldingNanProvider')]
    public function aNonFiniteNumberInsideSuchAnObjectStillMakesTheEncodingThrow(\Closure $make): void
    {
        try {
            References::encode(['state' => $make()]);
            self::fail('Expected a JsonException.');
        } catch (\JsonException $exception) {
            self::assertSame(JSON_ERROR_INF_OR_NAN, $exception->getCode());
        }
    }

    #[Test]
    public function anObjectThatAppearsTwiceSideBySideIsNotACycle(): void
    {
        $shared = (object) ['number' => NAN];
        $serializable = new class implements \JsonSerializable {
            public int $calls = 0;

            /**
             * @return array<string, float>
             */
            public function jsonSerialize(): array
            {
                $this->calls++;

                return ['number' => INF];
            }
        };

        $replaced = NonFiniteNumbers::replace([$shared, [$shared], $serializable, $serializable]);

        self::assertSame(
            '[{"number":"NaN"},[{"number":"NaN"}],{"number":"Infinity"},{"number":"Infinity"}]',
            json_encode($replaced, JSON_THROW_ON_ERROR),
        );
        self::assertSame(2, $serializable->calls);
    }

    #[Test]
    public function aPlainObjectThatContainsItselfStillFailsToEncode(): void
    {
        $object = new \stdClass();
        $object->self = $object;
        $object->number = NAN;

        $this->expectException(\JsonException::class);

        References::encode(['state' => $object]);
    }

    #[Test]
    public function twoPlainObjectsThatContainEachOtherStillFailToEncode(): void
    {
        $first = new \stdClass();
        $second = new \stdClass();
        $first->other = [$second];
        $second->other = $first;
        $second->number = INF;

        $this->expectException(\JsonException::class);

        References::encode($first);
    }

    #[Test]
    public function twoJsonSerializableValuesThatReturnEachOtherStillFailToEncode(): void
    {
        // No array or object between them, so the depth is no help: only knowing which objects are
        // being walked ends this one.
        $first = new class implements \JsonSerializable {
            public mixed $other = null;

            public function jsonSerialize(): mixed
            {
                return $this->other;
            }
        };
        $second = clone $first;
        $first->other = $second;
        $second->other = $first;

        $this->expectException(\JsonException::class);

        References::encode(['state' => $first]);
    }

    #[Test]
    public function aJsonSerializableThatReturnsItselfInsideAnArrayStillFailsToEncode(): void
    {
        $cycle = new class implements \JsonSerializable {
            public int $calls = 0;

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                $this->calls++;

                return ['self' => $this, 'number' => NAN];
            }
        };

        try {
            References::encode(['state' => $cycle]);
            self::fail('Expected a JsonException.');
        } catch (\JsonException $exception) {
            self::assertSame(JSON_ERROR_RECURSION, $exception->getCode());
        }

        self::assertLessThanOrEqual(2, $cycle->calls);
    }

    #[Test]
    public function anArrayThatContainsAReferenceToItselfStillFailsToEncode(): void
    {
        $array = ['number' => NAN];
        $array['self'] = &$array;

        $this->expectException(\JsonException::class);

        References::encode($array);
    }

    #[Test]
    public function anArrayThatContainsSeveralReferencesToItselfFailsToEncodeInsteadOfBeingWalkedForever(): void
    {
        // Every branch of this one ends in itself, so a walk that stopped each branch on its own
        // would visit 2 to the power of 512 of them and run out of memory long before that.
        $array = ['number' => NAN];
        $array['left'] = &$array;
        $array['right'] = &$array;

        $this->expectException(\JsonException::class);

        References::encode($array);
    }

    private static function nestedArrays(int $levels, mixed $inner): mixed
    {
        for ($level = 0; $level < $levels; $level++) {
            $inner = [$inner];
        }

        return $inner;
    }

    /**
     * @return iterable<string, array{0: \Closure(int, mixed): mixed, 1: string, 2: string}>
     */
    public static function nestingProvider(): iterable
    {
        yield 'arrays' => [
            static fn (int $levels, mixed $inner): mixed => self::nestedArrays($levels, $inner),
            '[',
            ']',
        ];
        yield 'plain objects' => [
            static function (int $levels, mixed $inner): mixed {
                for ($level = 0; $level < $levels; $level++) {
                    $inner = (object) ['a' => $inner];
                }

                return $inner;
            },
            '{"a":',
            '}',
        ];
        // json_encode() does not count a JsonSerializable as a level, and neither does the walk.
        yield 'arrays returned by JsonSerializable values' => [
            static function (int $levels, mixed $inner): mixed {
                for ($level = 0; $level < $levels; $level++) {
                    $inner = self::jsonSerializableReturning([$inner]);
                }

                return $inner;
            },
            '[',
            ']',
        ];
    }

    /**
     * @return iterable<string, array{0: \Closure(int, mixed): mixed}>
     */
    public static function nesterProvider(): iterable
    {
        foreach (self::nestingProvider() as $name => [$nest]) {
            yield $name => [$nest];
        }
    }

    /**
     * @param \Closure(int, mixed): mixed $nest
     */
    #[Test]
    #[DataProvider('nestingProvider')]
    public function replacesANumberAtTheDeepestLevelJsonEncodeAccepts(\Closure $nest, string $open, string $close): void
    {
        [$json] = References::encode($nest(512, NAN));

        self::assertSame(str_repeat($open, 512) . '"NaN"' . str_repeat($close, 512), $json);
    }

    /**
     * @param \Closure(int, mixed): mixed $nest
     */
    #[Test]
    #[DataProvider('nesterProvider')]
    public function aValueNestedDeeperThanJsonEncodeAcceptsStillFailsToEncode(\Closure $nest): void
    {
        $this->expectException(\JsonException::class);

        References::encode($nest(513, NAN));
    }

    #[Test]
    public function givesBackAValueNestedDeeperThanJsonEncodeAcceptsAsItWas(): void
    {
        $value = [INF, self::nestedArrays(513, INF)];

        self::assertSame($value, NonFiniteNumbers::replace($value));
    }
}
