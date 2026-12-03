<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Compares share quantities, which pick up tiny errors when they're added up in floating point.
 *
 * A quantity counts as zero when it's within a billionth of the quantities it came from (or a
 * billionth of a share for holdings under one share). That's far smaller than any real holding,
 * a satoshi included, but far larger than the error from adding quantities up.
 */
final class Quantity
{
    public const TOLERANCE = 1e-9;

    /**
     * Whether what's left is zero, given the quantity it was worked out from
     */
    public static function isZero(float $quantity, float $scale = 1): bool
    {
        return abs($quantity) <= self::tolerance($scale);
    }

    /**
     * Whether a quantity is more than what's available
     */
    public static function exceeds(float $quantity, float $available): bool
    {
        return $quantity - $available > self::tolerance(max(abs($quantity), abs($available)));
    }

    private static function tolerance(float $scale): float
    {
        return self::TOLERANCE * max(1.0, abs($scale));
    }
}
