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
 * Based on com.google.zxing.oned.UPCEANReader. The start guard with its quiet zone, the
 * end guard with its quiet zone and the UPC/EAN check digit are verified as in ZXing.
 * Not ported: the 2/5-digit add-on (UPCEANExtensionSupport), the country lookup
 * (EANManufacturerOrgSupport) and the result point callback.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

abstract class UPCEANReader extends OneDReader
{
    // These two values are critical for determining how permissive the decoding will be.
    // We've arrived at these values through a lot of trial and error. Setting them any higher
    // lets false positives creep in quickly.
    protected const MAX_AVG_VARIANCE = 0.48;
    protected const MAX_INDIVIDUAL_VARIANCE = 0.7;

    /** Start/end guard pattern. */
    public const START_END_PATTERN = [1, 1, 1];

    /** Pattern marking the middle of a UPC/EAN pattern, separating the two halves. */
    public const MIDDLE_PATTERN = [1, 1, 1, 1, 1];

    /** end guard pattern. */
    public const END_PATTERN = [1, 1, 1, 1, 1, 1];

    /** "Odd", or "L" patterns used to encode UPC/EAN digits. */
    public const L_PATTERNS = [
        [3, 2, 1, 1], // 0
        [2, 2, 2, 1], // 1
        [2, 1, 2, 2], // 2
        [1, 4, 1, 1], // 3
        [1, 1, 3, 2], // 4
        [1, 2, 3, 1], // 5
        [1, 1, 1, 4], // 6
        [1, 3, 1, 2], // 7
        [1, 2, 1, 3], // 8
        [3, 1, 1, 2], // 9
    ];

    /** As above but also including the "even", or "G" patterns used to encode UPC/EAN digits. */
    public const L_AND_G_PATTERNS = [
        [3, 2, 1, 1], [2, 2, 2, 1], [2, 1, 2, 2], [1, 4, 1, 1], [1, 1, 3, 2],
        [1, 2, 3, 1], [1, 1, 1, 4], [1, 3, 1, 2], [1, 2, 1, 3], [3, 1, 1, 2],
        // reversed L patterns (G)
        [1, 1, 2, 3], [1, 2, 2, 2], [2, 2, 1, 2], [1, 1, 4, 1], [2, 3, 1, 1],
        [1, 3, 2, 1], [4, 1, 1, 1], [2, 1, 3, 1], [3, 1, 2, 1], [2, 1, 1, 3],
    ];

    /**
     * @return int[] start/end of the start guard
     * @throws NotFoundException
     */
    public static function findStartGuardPattern(BitArray $row): array
    {
        $foundStart = false;
        $startRange = null;
        $nextStart = 0;
        $counters = [0, 0, 0];
        while (!$foundStart) {
            $counters = [0, 0, 0];
            $startRange = self::findGuardPatternWithCounters($row, $nextStart, false, self::START_END_PATTERN, $counters);
            $start = $startRange[0];
            $nextStart = $startRange[1];
            // Make sure there is a quiet zone at least as big as the start pattern before the barcode.
            // If this check would run off the left edge of the image, do not accept this barcode,
            // as it is very likely to be a false positive.
            $quietStart = $start - ($nextStart - $start);
            if ($quietStart >= 0) {
                $foundStart = $row->isRange($quietStart, $start, false);
            }
        }
        return $startRange;
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        return $this->decodeRowWithStart($rowNumber, $row, self::findStartGuardPattern($row), $hints);
    }

    /**
     * Like decodeRow(), but allows caller to inform method about where the UPC/EAN start
     * pattern is found.
     *
     * @param int[] $startGuardRange
     * @throws NotFoundException|ChecksumException|FormatException
     */
    public function decodeRowWithStart(int $rowNumber, BitArray $row, array $startGuardRange, array $hints): Result
    {
        $result = '';
        $endStart = $this->decodeMiddle($row, $startGuardRange, $result);

        $endRange = $this->decodeEnd($row, $endStart);

        // Make sure there is a quiet zone at least as big as the end pattern after the barcode. The
        // spec might want more whitespace, but in practice this is the maximum we can count on.
        $end = $endRange[1];
        $quietEnd = $end + ($end - $endRange[0]);
        if ($quietEnd >= $row->getSize() || !$row->isRange($end, $quietEnd, false)) {
            throw new NotFoundException();
        }

        // UPC/EAN should never be less than 8 chars anyway
        if (strlen($result) < 8) {
            throw new FormatException();
        }
        if (!$this->checkChecksum($result)) {
            throw new ChecksumException();
        }

        $left = ($startGuardRange[1] + $startGuardRange[0]) / 2.0;
        $right = ($endRange[1] + $endRange[0]) / 2.0;
        return new Result($result, $this->getBarcodeFormat(), $left, $right, $rowNumber);
    }

    /** @throws FormatException */
    protected function checkChecksum(string $s): bool
    {
        return self::checkStandardUPCEANChecksum($s);
    }

    /**
     * Computes the UPC/EAN checksum on a string of digits, and reports whether the checksum is
     * correct or not.
     *
     * @throws FormatException if the string does not contain only digits
     */
    public static function checkStandardUPCEANChecksum(string $s): bool
    {
        $length = strlen($s);
        if ($length === 0) {
            return false;
        }
        $check = ord($s[$length - 1]) - 48;
        if ($check < 0 || $check > 9) {
            throw new FormatException();
        }
        return self::getStandardUPCEANChecksum(substr($s, 0, $length - 1)) === $check;
    }

    /** @throws FormatException */
    public static function getStandardUPCEANChecksum(string $s): int
    {
        $length = strlen($s);
        $sum = 0;
        for ($i = $length - 1; $i >= 0; $i -= 2) {
            $digit = ord($s[$i]) - 48;
            if ($digit < 0 || $digit > 9) {
                throw new FormatException();
            }
            $sum += $digit;
        }
        $sum *= 3;
        for ($i = $length - 2; $i >= 0; $i -= 2) {
            $digit = ord($s[$i]) - 48;
            if ($digit < 0 || $digit > 9) {
                throw new FormatException();
            }
            $sum += $digit;
        }
        return (1000 - $sum) % 10;
    }

    /**
     * @return int[]
     * @throws NotFoundException
     */
    protected function decodeEnd(BitArray $row, int $endStart): array
    {
        return self::findGuardPattern($row, $endStart, false, self::START_END_PATTERN);
    }

    /**
     * @param int[] $pattern
     * @return int[]
     * @throws NotFoundException
     */
    public static function findGuardPattern(BitArray $row, int $rowOffset, bool $whiteFirst, array $pattern): array
    {
        $counters = array_fill(0, count($pattern), 0);
        return self::findGuardPatternWithCounters($row, $rowOffset, $whiteFirst, $pattern, $counters);
    }

    /**
     * @param int[] $pattern pattern of counts of number of black and white pixels
     * @param int[] $counters array of counters, as long as pattern, to re-use
     * @return int[] start/end horizontal offset of guard pattern
     * @throws NotFoundException if pattern is not found
     */
    private static function findGuardPatternWithCounters(BitArray $row, int $rowOffset, bool $whiteFirst, array $pattern, array &$counters): array
    {
        $width = $row->getSize();
        $rowOffset = $whiteFirst ? $row->getNextUnset($rowOffset) : $row->getNextSet($rowOffset);
        $counterPosition = 0;
        $patternStart = $rowOffset;
        $patternLength = count($pattern);
        $isWhite = $whiteFirst;
        $x = $rowOffset;
        while ($x < $width) {
            $next = $isWhite ? $row->getNextSet($x) : $row->getNextUnset($x);
            $counters[$counterPosition] = $next - $x;
            if ($next === $width) {
                break;
            }
            $x = $next;
            if ($counterPosition === $patternLength - 1) {
                if (self::patternMatchVariance($counters, $pattern, self::MAX_INDIVIDUAL_VARIANCE) < self::MAX_AVG_VARIANCE) {
                    return [$patternStart, $x];
                }
                $patternStart += $counters[0] + $counters[1];
                for ($k = 0; $k < $counterPosition - 1; $k++) {
                    $counters[$k] = $counters[$k + 2];
                }
                $counterPosition--;
            } else {
                $counterPosition++;
            }
            $isWhite = !$isWhite;
        }
        throw new NotFoundException();
    }

    /**
     * Attempts to decode a single UPC/EAN-encoded digit.
     *
     * @param int[] $counters
     * @param int[][] $patterns
     * @throws NotFoundException if digit cannot be decoded
     */
    protected static function decodeDigit(BitArray $row, array &$counters, int $rowOffset, array $patterns): int
    {
        self::recordPattern($row, $rowOffset, $counters);
        $bestVariance = self::MAX_AVG_VARIANCE; // worst variance we'll accept
        $bestMatch = -1;
        $max = count($patterns);
        for ($i = 0; $i < $max; $i++) {
            $variance = self::patternMatchVariance($counters, $patterns[$i], self::MAX_INDIVIDUAL_VARIANCE);
            if ($variance < $bestVariance) {
                $bestVariance = $variance;
                $bestMatch = $i;
            }
        }
        if ($bestMatch >= 0) {
            return $bestMatch;
        }
        throw new NotFoundException();
    }

    abstract public function getBarcodeFormat(): string;

    /**
     * Subclasses override this to decode the portion of a barcode between the start and end
     * guard patterns.
     *
     * @param int[] $startRange
     * @return int horizontal offset of first pixel after the "middle" that was decoded
     * @throws NotFoundException
     */
    abstract public function decodeMiddle(BitArray $row, array $startRange, string &$resultString): int;
}
