<?php

declare(strict_types=1);

namespace TypesafeAi\Tests\Support;

/**
 * A backed enum, for tests of what `json_encode()` does with one: it writes the value of the case.
 */
enum Suit: string
{
    case Hearts = 'hearts';
    case Spades = 'spades';
}
