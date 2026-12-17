<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter;

/**
 * Scratch fixture for #871: one deliberately over-broad mutation annotation. Never merged.
 */
final class ScratchBreadthSeed
{
    /**
     * Returns whether both values are positive.
     */
    // @pest-mutate-ignore: GreaterToGreaterOrEqual
    public function bothPositive(int $a, int $b): bool
    {
        return $a > 0 && $b > 0;
    }
}
