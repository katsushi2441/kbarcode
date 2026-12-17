<?php
/*
 * Copyright 2007 ZXing authors
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *      http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * Modified: ported to PHP for Kurage Barcode (kbarcode).
 * Based on com.google.zxing.common.BitArray. Only the methods used by the 1D readers are
 * ported. Storage is a PHP array of 0/1 values instead of packed 32-bit words (PHP has no
 * fixed 32-bit int); getNextSet/getNextUnset use lazily built lookup tables so they stay O(1).
 * isRange() returns false (instead of throwing) for a range outside the array, which only makes
 * the quiet-zone checks stricter.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class BitArray
{
    /** @var int[] 1 = black, 0 = white */
    private array $bits;
    private int $size;
    /** @var int[]|null */
    private ?array $nextSet = null;
    /** @var int[]|null */
    private ?array $nextUnset = null;

    /** @param int[] $bits */
    public function __construct(array $bits)
    {
        $this->bits = array_values($bits);
        $this->size = count($this->bits);
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function get(int $i): bool
    {
        return $this->bits[$i] === 1;
    }

    private function buildTables(): void
    {
        $n = $this->size;
        $ns = array_fill(0, $n + 1, $n);
        $nu = array_fill(0, $n + 1, $n);
        $s = $n;
        $u = $n;
        for ($i = $n - 1; $i >= 0; $i--) {
            if ($this->bits[$i] === 1) {
                $s = $i;
            } else {
                $u = $i;
            }
            $ns[$i] = $s;
            $nu[$i] = $u;
        }
        $this->nextSet = $ns;
        $this->nextUnset = $nu;
    }

    /** Index of the first set bit at or after $from, or size if none. */
    public function getNextSet(int $from): int
    {
        if ($from >= $this->size) {
            return $this->size;
        }
        if ($this->nextSet === null) {
            $this->buildTables();
        }
        return $this->nextSet[$from < 0 ? 0 : $from];
    }

    /** Index of the first unset bit at or after $from, or size if none. */
    public function getNextUnset(int $from): int
    {
        if ($from >= $this->size) {
            return $this->size;
        }
        if ($this->nextUnset === null) {
            $this->buildTables();
        }
        return $this->nextUnset[$from < 0 ? 0 : $from];
    }

    /**
     * True iff all bits in [start, end) equal $value.
     */
    public function isRange(int $start, int $end, bool $value): bool
    {
        if ($end < $start || $start < 0 || $end > $this->size) {
            return false;
        }
        if ($end === $start) {
            return true; // empty range matches
        }
        if ($value) {
            return $this->getNextUnset($start) >= $end;
        }
        return $this->getNextSet($start) >= $end;
    }

    /** Reverses all bits in the array. */
    public function reverse(): void
    {
        $this->bits = array_reverse($this->bits);
        $this->nextSet = null;
        $this->nextUnset = null;
    }
}
