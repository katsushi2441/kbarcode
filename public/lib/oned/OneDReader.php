<?php
/*
 * Copyright 2008 ZXing authors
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
 * Based on com.google.zxing.oned.OneDReader: the shared helpers (recordPattern,
 * recordPatternInReverse, patternMatchVariance) and the decodeRow contract.
 * The row-scanning loop (doDecode: rows from the middle outward, each row forward and
 * reversed, then the image rotated 90 degrees) lives in kb_oned.php, which feeds rows
 * of a GD image to decodeRow().
 * Hints are a PHP array: ['POSSIBLE_FORMATS' => string[], 'ASSUME_CODE_39_CHECK_DIGIT' => bool,
 * 'ASSUME_GS1' => bool, 'ALLOWED_LENGTHS' => int[]].
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

abstract class OneDReader
{
    /**
     * Attempts to decode a one-dimensional barcode format given a single row of an image.
     *
     * @throws NotFoundException|ChecksumException|FormatException
     */
    abstract public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result;

    /**
     * Records the size of successive runs of white and black pixels in a row, starting at a
     * given point. The values are recorded in the given array, and the number of runs recorded
     * is equal to the size of the array.
     *
     * @param int[] $counters
     * @throws NotFoundException if counters cannot be filled entirely from row before running out
     */
    protected static function recordPattern(BitArray $row, int $start, array &$counters): void
    {
        $numCounters = count($counters);
        $end = $row->getSize();
        if ($start >= $end) {
            for ($k = 0; $k < $numCounters; $k++) {
                $counters[$k] = 0;
            }
            throw new NotFoundException();
        }
        $isWhite = !$row->get($start);
        $counterPosition = 0;
        $i = $start;
        while ($counterPosition < $numCounters && $i < $end) {
            $next = $isWhite ? $row->getNextSet($i) : $row->getNextUnset($i);
            $counters[$counterPosition++] = $next - $i;
            $i = $next;
            $isWhite = !$isWhite;
        }
        if ($counterPosition < $numCounters) {
            for ($k = $counterPosition; $k < $numCounters; $k++) {
                $counters[$k] = 0;
            }
            throw new NotFoundException();
        }
    }

    /**
     * @param int[] $counters
     * @throws NotFoundException
     */
    protected static function recordPatternInReverse(BitArray $row, int $start, array &$counters): void
    {
        $numTransitionsLeft = count($counters);
        $last = $row->get($start);
        while ($start > 0 && $numTransitionsLeft >= 0) {
            if ($row->get(--$start) !== $last) {
                $numTransitionsLeft--;
                $last = !$last;
            }
        }
        if ($numTransitionsLeft >= 0) {
            throw new NotFoundException();
        }
        self::recordPattern($row, $start + 1, $counters);
    }

    /**
     * Determines how closely a set of observed counts of runs of black/white values matches a
     * given target pattern. This is reported as the ratio of the total variance from the
     * expected pattern proportions across all pattern elements, to the length of the pattern.
     *
     * @param int[] $counters observed counters
     * @param int[] $pattern expected pattern
     * @return float ratio of total variance between counters and pattern compared to total pattern size
     */
    protected static function patternMatchVariance(array $counters, array $pattern, float $maxIndividualVariance): float
    {
        $numCounters = count($counters);
        $total = 0;
        $patternLength = 0;
        for ($i = 0; $i < $numCounters; $i++) {
            $total += $counters[$i];
            $patternLength += $pattern[$i];
        }
        if ($total < $patternLength) {
            // If we don't even have one pixel per unit of bar width, assume this is too small
            // to reliably match, so fail:
            return INF;
        }

        $unitBarWidth = $total / $patternLength;
        $maxIndividualVariance *= $unitBarWidth;

        $totalVariance = 0.0;
        for ($x = 0; $x < $numCounters; $x++) {
            $counter = $counters[$x];
            $scaledPattern = $pattern[$x] * $unitBarWidth;
            $variance = $counter > $scaledPattern ? $counter - $scaledPattern : $scaledPattern - $counter;
            if ($variance > $maxIndividualVariance) {
                return INF;
            }
            $totalVariance += $variance;
        }
        return $totalVariance / $total;
    }
}
