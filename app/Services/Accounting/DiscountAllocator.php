<?php

namespace App\Services\Accounting;

use InvalidArgumentException;

class DiscountAllocator
{
    /**
     * @param  array<int, array{line_index:int, base_centavos:int}>  $lines
     * @return array<int, int>
     */
    public function allocate(int $discountCentavos, array $lines): array
    {
        if ($discountCentavos < 0) {
            throw new InvalidArgumentException('Discount cannot be negative.');
        }

        $sumBase = array_sum(array_map(
            static fn (array $line): int => $line['base_centavos'],
            $lines,
        ));
        if ($discountCentavos > $sumBase) {
            throw new InvalidArgumentException('Discount exceeds eligible line base.');
        }

        $allocations = [];
        $remainders = [];
        foreach ($lines as $line) {
            $base = $line['base_centavos'];
            $lineIndex = $line['line_index'];
            if ($base < 0) {
                throw new InvalidArgumentException('Line base cannot be negative.');
            }
            $baseProduct = $discountCentavos * $base;
            $allocations[$lineIndex] = $sumBase === 0
                ? 0
                : intdiv($baseProduct, $sumBase);
            $remainders[$lineIndex] = $sumBase === 0
                ? 0
                : $baseProduct % $sumBase;
        }

        $remaining = $discountCentavos - array_sum($allocations);
        $orderedIndexes = array_keys($lines);
        usort($orderedIndexes, static function (int $left, int $right) use ($lines, $remainders): int {
            $leftIndex = $lines[$left]['line_index'];
            $rightIndex = $lines[$right]['line_index'];
            $remainderComparison = $remainders[$rightIndex] <=> $remainders[$leftIndex];

            return $remainderComparison !== 0
                ? $remainderComparison
                : $leftIndex <=> $rightIndex;
        });

        foreach ($orderedIndexes as $position) {
            if ($remaining <= 0) {
                break;
            }
            $lineIndex = $lines[$position]['line_index'];
            if ($allocations[$lineIndex] < $lines[$position]['base_centavos']) {
                $allocations[$lineIndex]++;
                $remaining--;
            }
        }

        if (array_sum($allocations) !== $discountCentavos) {
            throw new InvalidArgumentException('Allocator did not allocate the exact discount.');
        }

        ksort($allocations);

        return $allocations;
    }
}
