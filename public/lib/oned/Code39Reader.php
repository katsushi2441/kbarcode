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
 * Based on com.google.zxing.oned.Code39Reader: the "*" start/stop characters, the quiet zone
 * before the start and after the stop, the narrow/wide check of every character and the
 * optional mod-43 check digit are verified as in ZXing. Supports "Full ASCII Code 39" when
 * extended mode is on.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class Code39Reader extends OneDReader
{
    public const ALPHABET_STRING = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%';

    /**
     * These represent the encodings of characters, as patterns of wide and narrow bars.
     * The 9 least-significant bits of each int correspond to the pattern of wide and narrow,
     * with 1s representing "wide" and 0s representing narrow.
     */
    public const CHARACTER_ENCODINGS = [
        0x034, 0x121, 0x061, 0x160, 0x031, 0x130, 0x070, 0x025, 0x124, 0x064, // 0-9
        0x109, 0x049, 0x148, 0x019, 0x118, 0x058, 0x00D, 0x10C, 0x04C, 0x01C, // A-J
        0x103, 0x043, 0x142, 0x013, 0x112, 0x052, 0x007, 0x106, 0x046, 0x016, // K-T
        0x181, 0x0C1, 0x1C0, 0x091, 0x190, 0x0D0, 0x085, 0x184, 0x0C4, 0x0A8, // U-$
        0x0A2, 0x08A, 0x02A, // /-%
    ];

    public const ASTERISK_ENCODING = 0x094;

    private bool $usingCheckDigit;
    private bool $extendedMode;

    /**
     * @param bool $usingCheckDigit if true, treat the last data character as a check digit, not
     * data, and verify that the checksum passes.
     * @param bool $extendedMode if true, will attempt to decode extended Code 39 sequences.
     */
    public function __construct(bool $usingCheckDigit = false, bool $extendedMode = false)
    {
        $this->usingCheckDigit = $usingCheckDigit;
        $this->extendedMode = $extendedMode;
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        $theCounters = array_fill(0, 9, 0);
        $result = '';

        $start = self::findAsteriskPattern($row, $theCounters);
        // Read off white space
        $nextStart = $row->getNextSet($start[1]);
        $end = $row->getSize();

        do {
            self::recordPattern($row, $nextStart, $theCounters);
            $pattern = self::toNarrowWidePattern($theCounters);
            if ($pattern < 0) {
                throw new NotFoundException();
            }
            $decodedChar = self::patternToChar($pattern);
            $result .= $decodedChar;
            $lastStart = $nextStart;
            foreach ($theCounters as $counter) {
                $nextStart += $counter;
            }
            // Read off white space
            $nextStart = $row->getNextSet($nextStart);
        } while ($decodedChar !== '*');
        $result = substr($result, 0, -1); // remove asterisk

        // Look for whitespace after pattern:
        $lastPatternSize = 0;
        foreach ($theCounters as $counter) {
            $lastPatternSize += $counter;
        }
        $whiteSpaceAfterEnd = $nextStart - $lastStart - $lastPatternSize;
        // If 50% of last pattern size, following last pattern, is not whitespace, fail
        // (but if it's whitespace to the very end of the image, that's OK)
        if ($nextStart !== $end && ($whiteSpaceAfterEnd * 2) < $lastPatternSize) {
            throw new NotFoundException();
        }

        if ($this->usingCheckDigit) {
            if ($result === '') {
                // false positive -- a symbol with no payload cannot carry a check digit
                throw new NotFoundException();
            }
            $max = strlen($result) - 1;
            $total = 0;
            for ($i = 0; $i < $max; $i++) {
                $total += strpos(self::ALPHABET_STRING, $result[$i]);
            }
            if ($result[$max] !== self::ALPHABET_STRING[$total % 43]) {
                throw new ChecksumException();
            }
            $result = substr($result, 0, $max);
        }

        if ($result === '') {
            // false positive
            throw new NotFoundException();
        }

        $resultString = $this->extendedMode ? self::decodeExtended($result) : $result;

        $left = ($start[1] + $start[0]) / 2.0;
        $right = $lastStart + $lastPatternSize / 2.0;
        return new Result($resultString, 'CODE_39', $left, $right, $rowNumber);
    }

    /**
     * @param int[] $counters
     * @return int[]
     * @throws NotFoundException
     */
    private static function findAsteriskPattern(BitArray $row, array &$counters): array
    {
        $width = $row->getSize();
        $rowOffset = $row->getNextSet(0);

        $counterPosition = 0;
        $patternStart = $rowOffset;
        $isWhite = false;
        $patternLength = count($counters);

        $i = $rowOffset;
        while ($i < $width) {
            $next = $isWhite ? $row->getNextSet($i) : $row->getNextUnset($i);
            $counters[$counterPosition] = $next - $i;
            if ($next === $width) {
                break;
            }
            $i = $next;
            if ($counterPosition === $patternLength - 1) {
                // Look for whitespace before start pattern, >= 50% of width of start pattern
                if (self::toNarrowWidePattern($counters) === self::ASTERISK_ENCODING
                    && $row->isRange(max(0, $patternStart - intdiv($i - $patternStart, 2)), $patternStart, false)) {
                    return [$patternStart, $i];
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
     * Returns -1 on failure.
     *
     * @param int[] $counters
     */
    private static function toNarrowWidePattern(array $counters): int
    {
        $numCounters = count($counters);
        $maxNarrowCounter = 0;
        do {
            $minCounter = PHP_INT_MAX;
            foreach ($counters as $counter) {
                if ($counter < $minCounter && $counter > $maxNarrowCounter) {
                    $minCounter = $counter;
                }
            }
            $maxNarrowCounter = $minCounter;
            $wideCounters = 0;
            $totalWideCountersWidth = 0;
            $pattern = 0;
            for ($i = 0; $i < $numCounters; $i++) {
                $counter = $counters[$i];
                if ($counter > $maxNarrowCounter) {
                    $pattern |= 1 << ($numCounters - 1 - $i);
                    $wideCounters++;
                    $totalWideCountersWidth += $counter;
                }
            }
            if ($wideCounters === 3) {
                // Found 3 wide counters, but are they close enough in width?
                // We can perform a cheap, conservative check to see if any individual
                // counter is more than 1.5 times the average:
                for ($i = 0; $i < $numCounters && $wideCounters > 0; $i++) {
                    $counter = $counters[$i];
                    if ($counter > $maxNarrowCounter) {
                        $wideCounters--;
                        // totalWideCountersWidth = 3 * average, so this checks if counter >= 3/2 * average
                        if (($counter * 2) >= $totalWideCountersWidth) {
                            return -1;
                        }
                    }
                }
                return $pattern;
            }
        } while ($wideCounters > 3);
        return -1;
    }

    /** @throws NotFoundException */
    private static function patternToChar(int $pattern): string
    {
        $i = array_search($pattern, self::CHARACTER_ENCODINGS, true);
        if ($i !== false) {
            return self::ALPHABET_STRING[$i];
        }
        if ($pattern === self::ASTERISK_ENCODING) {
            return '*';
        }
        throw new NotFoundException();
    }

    /** @throws FormatException */
    private static function decodeExtended(string $encoded): string
    {
        $length = strlen($encoded);
        $decoded = '';
        for ($i = 0; $i < $length; $i++) {
            $c = $encoded[$i];
            if ($c === '+' || $c === '$' || $c === '%' || $c === '/') {
                if ($i >= $length - 1) {
                    throw new FormatException();
                }
                $next = ord($encoded[$i + 1]);
                $A = ord('A');
                $Z = ord('Z');
                switch ($c) {
                    case '+':
                        // +A to +Z map to a to z
                        if ($next >= $A && $next <= $Z) {
                            $decodedChar = $next + 32;
                        } else {
                            throw new FormatException();
                        }
                        break;
                    case '$':
                        // $A to $Z map to control codes SH to SB
                        if ($next >= $A && $next <= $Z) {
                            $decodedChar = $next - 64;
                        } else {
                            throw new FormatException();
                        }
                        break;
                    case '%':
                        // %A to %E map to control codes ESC to US
                        if ($next >= $A && $next <= ord('E')) {
                            $decodedChar = $next - 38;
                        } elseif ($next >= ord('F') && $next <= ord('J')) {
                            $decodedChar = $next - 11;
                        } elseif ($next >= ord('K') && $next <= ord('O')) {
                            $decodedChar = $next + 16;
                        } elseif ($next >= ord('P') && $next <= ord('T')) {
                            $decodedChar = $next + 43;
                        } elseif ($next === ord('U')) {
                            $decodedChar = 0;
                        } elseif ($next === ord('V')) {
                            $decodedChar = ord('@');
                        } elseif ($next === ord('W')) {
                            $decodedChar = ord('`');
                        } elseif ($next === ord('X') || $next === ord('Y') || $next === ord('Z')) {
                            $decodedChar = 127;
                        } else {
                            throw new FormatException();
                        }
                        break;
                    default: // '/'
                        // /A to /O map to ! to , and /Z maps to :
                        if ($next >= $A && $next <= ord('O')) {
                            $decodedChar = $next - 32;
                        } elseif ($next === $Z) {
                            $decodedChar = ord(':');
                        } else {
                            throw new FormatException();
                        }
                        break;
                }
                $decoded .= chr($decodedChar);
                // bump up i again since we read two characters
                $i++;
            } else {
                $decoded .= $c;
            }
        }
        return $decoded;
    }
}
