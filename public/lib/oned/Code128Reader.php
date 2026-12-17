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
 * Based on com.google.zxing.oned.Code128Reader: start pattern with its quiet zone, the
 * Mod-103 check codeword, the stop pattern and the trailing quiet zone are verified as in
 * ZXing. Characters above 127 (FNC4) are returned as UTF-8.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class Code128Reader extends OneDReader
{
    public const CODE_PATTERNS = [
        [2, 1, 2, 2, 2, 2],
        [2, 2, 2, 1, 2, 2],
        [2, 2, 2, 2, 2, 1],
        [1, 2, 1, 2, 2, 3],
        [1, 2, 1, 3, 2, 2],
        [1, 3, 1, 2, 2, 2],
        [1, 2, 2, 2, 1, 3],
        [1, 2, 2, 3, 1, 2],
        [1, 3, 2, 2, 1, 2],
        [2, 2, 1, 2, 1, 3],
        [2, 2, 1, 3, 1, 2],
        [2, 3, 1, 2, 1, 2],
        [1, 1, 2, 2, 3, 2],
        [1, 2, 2, 1, 3, 2],
        [1, 2, 2, 2, 3, 1],
        [1, 1, 3, 2, 2, 2],
        [1, 2, 3, 1, 2, 2],
        [1, 2, 3, 2, 2, 1],
        [2, 2, 3, 2, 1, 1],
        [2, 2, 1, 1, 3, 2],
        [2, 2, 1, 2, 3, 1],
        [2, 1, 3, 2, 1, 2],
        [2, 2, 3, 1, 1, 2],
        [3, 1, 2, 1, 3, 1],
        [3, 1, 1, 2, 2, 2],
        [3, 2, 1, 1, 2, 2],
        [3, 2, 1, 2, 2, 1],
        [3, 1, 2, 2, 1, 2],
        [3, 2, 2, 1, 1, 2],
        [3, 2, 2, 2, 1, 1],
        [2, 1, 2, 1, 2, 3],
        [2, 1, 2, 3, 2, 1],
        [2, 3, 2, 1, 2, 1],
        [1, 1, 1, 3, 2, 3],
        [1, 3, 1, 1, 2, 3],
        [1, 3, 1, 3, 2, 1],
        [1, 1, 2, 3, 1, 3],
        [1, 3, 2, 1, 1, 3],
        [1, 3, 2, 3, 1, 1],
        [2, 1, 1, 3, 1, 3],
        [2, 3, 1, 1, 1, 3],
        [2, 3, 1, 3, 1, 1],
        [1, 1, 2, 1, 3, 3],
        [1, 1, 2, 3, 3, 1],
        [1, 3, 2, 1, 3, 1],
        [1, 1, 3, 1, 2, 3],
        [1, 1, 3, 3, 2, 1],
        [1, 3, 3, 1, 2, 1],
        [3, 1, 3, 1, 2, 1],
        [2, 1, 1, 3, 3, 1],
        [2, 3, 1, 1, 3, 1],
        [2, 1, 3, 1, 1, 3],
        [2, 1, 3, 3, 1, 1],
        [2, 1, 3, 1, 3, 1],
        [3, 1, 1, 1, 2, 3],
        [3, 1, 1, 3, 2, 1],
        [3, 3, 1, 1, 2, 1],
        [3, 1, 2, 1, 1, 3],
        [3, 1, 2, 3, 1, 1],
        [3, 3, 2, 1, 1, 1],
        [3, 1, 4, 1, 1, 1],
        [2, 2, 1, 4, 1, 1],
        [4, 3, 1, 1, 1, 1],
        [1, 1, 1, 2, 2, 4],
        [1, 1, 1, 4, 2, 2],
        [1, 2, 1, 1, 2, 4],
        [1, 2, 1, 4, 2, 1],
        [1, 4, 1, 1, 2, 2],
        [1, 4, 1, 2, 2, 1],
        [1, 1, 2, 2, 1, 4],
        [1, 1, 2, 4, 1, 2],
        [1, 2, 2, 1, 1, 4],
        [1, 2, 2, 4, 1, 1],
        [1, 4, 2, 1, 1, 2],
        [1, 4, 2, 2, 1, 1],
        [2, 4, 1, 2, 1, 1],
        [2, 2, 1, 1, 1, 4],
        [4, 1, 3, 1, 1, 1],
        [2, 4, 1, 1, 1, 2],
        [1, 3, 4, 1, 1, 1],
        [1, 1, 1, 2, 4, 2],
        [1, 2, 1, 1, 4, 2],
        [1, 2, 1, 2, 4, 1],
        [1, 1, 4, 2, 1, 2],
        [1, 2, 4, 1, 1, 2],
        [1, 2, 4, 2, 1, 1],
        [4, 1, 1, 2, 1, 2],
        [4, 2, 1, 1, 1, 2],
        [4, 2, 1, 2, 1, 1],
        [2, 1, 2, 1, 4, 1],
        [2, 1, 4, 1, 2, 1],
        [4, 1, 2, 1, 2, 1],
        [1, 1, 1, 1, 4, 3],
        [1, 1, 1, 3, 4, 1],
        [1, 3, 1, 1, 4, 1],
        [1, 1, 4, 1, 1, 3],
        [1, 1, 4, 3, 1, 1],
        [4, 1, 1, 1, 1, 3],
        [4, 1, 1, 3, 1, 1],
        [1, 1, 3, 1, 4, 1],
        [1, 1, 4, 1, 3, 1],
        [3, 1, 1, 1, 4, 1],
        [4, 1, 1, 1, 3, 1],
        [2, 1, 1, 4, 1, 2],
        [2, 1, 1, 2, 1, 4],
        [2, 1, 1, 2, 3, 2],
        [2, 3, 3, 1, 1, 1, 2],
    ];

    private const MAX_AVG_VARIANCE = 0.25;
    private const MAX_INDIVIDUAL_VARIANCE = 0.7;

    private const CODE_SHIFT = 98;

    private const CODE_CODE_C = 99;
    private const CODE_CODE_B = 100;
    private const CODE_CODE_A = 101;

    private const CODE_FNC_1 = 102;
    private const CODE_FNC_2 = 97;
    private const CODE_FNC_3 = 96;
    private const CODE_FNC_4_A = 101;
    private const CODE_FNC_4_B = 100;

    private const CODE_START_A = 103;
    private const CODE_START_B = 104;
    private const CODE_START_C = 105;
    private const CODE_STOP = 106;

    /**
     * @return int[] [patternStart, patternEnd, startCode]
     * @throws NotFoundException
     */
    private static function findStartPattern(BitArray $row): array
    {
        $width = $row->getSize();
        $rowOffset = $row->getNextSet(0);

        $counterPosition = 0;
        $counters = [0, 0, 0, 0, 0, 0];
        $patternStart = $rowOffset;
        $isWhite = false;
        $patternLength = 6;

        $i = $rowOffset;
        while ($i < $width) {
            $next = $isWhite ? $row->getNextSet($i) : $row->getNextUnset($i);
            $counters[$counterPosition] = $next - $i;
            if ($next === $width) {
                break;
            }
            $i = $next;
            if ($counterPosition === $patternLength - 1) {
                $bestVariance = self::MAX_AVG_VARIANCE;
                $bestMatch = -1;
                for ($startCode = self::CODE_START_A; $startCode <= self::CODE_START_C; $startCode++) {
                    $variance = self::patternMatchVariance($counters, self::CODE_PATTERNS[$startCode], self::MAX_INDIVIDUAL_VARIANCE);
                    if ($variance < $bestVariance) {
                        $bestVariance = $variance;
                        $bestMatch = $startCode;
                    }
                }
                // Look for whitespace before start pattern, >= 50% of width of start pattern
                if ($bestMatch >= 0
                    && $row->isRange(max(0, $patternStart - intdiv($i - $patternStart, 2)), $patternStart, false)) {
                    return [$patternStart, $i, $bestMatch];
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
     * @param int[] $counters
     * @throws NotFoundException
     */
    private static function decodeCode(BitArray $row, array &$counters, int $rowOffset): int
    {
        self::recordPattern($row, $rowOffset, $counters);
        $bestVariance = self::MAX_AVG_VARIANCE; // worst variance we'll accept
        $bestMatch = -1;
        foreach (self::CODE_PATTERNS as $d => $pattern) {
            $variance = self::patternMatchVariance($counters, $pattern, self::MAX_INDIVIDUAL_VARIANCE);
            if ($variance < $bestVariance) {
                $bestVariance = $variance;
                $bestMatch = $d;
            }
        }
        // TODO (from ZXing) We're overlooking the fact that the STOP pattern has 7 values, not 6.
        if ($bestMatch >= 0) {
            return $bestMatch;
        }
        throw new NotFoundException();
    }

    private static function chr(int $c): string
    {
        if ($c < 128) {
            return chr($c);
        }
        // code points 128-255 as UTF-8
        return chr(0xC0 | ($c >> 6)) . chr(0x80 | ($c & 0x3F));
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        $convertFNC1 = !empty($hints['ASSUME_GS1']);

        $startPatternInfo = self::findStartPattern($row);
        $startCode = $startPatternInfo[2];

        switch ($startCode) {
            case self::CODE_START_A:
                $codeSet = self::CODE_CODE_A;
                break;
            case self::CODE_START_B:
                $codeSet = self::CODE_CODE_B;
                break;
            case self::CODE_START_C:
                $codeSet = self::CODE_CODE_C;
                break;
            default:
                throw new FormatException();
        }

        $rawCodes = [$startCode];

        $lastStart = $startPatternInfo[0];
        $nextStart = $startPatternInfo[1];
        $counters = [0, 0, 0, 0, 0, 0];

        // Pass 1: Read all codewords up to CODE_STOP without speculatively mutating output state.
        while (true) {
            $code = self::decodeCode($row, $counters, $nextStart);
            $rawCodes[] = $code;

            // Advance to where the next code will start
            $lastStart = $nextStart;
            foreach ($counters as $counter) {
                $nextStart += $counter;
            }

            if ($code === self::CODE_STOP) {
                break;
            }

            // Take care of illegal start codes
            if ($code === self::CODE_START_A || $code === self::CODE_START_B || $code === self::CODE_START_C) {
                throw new FormatException();
            }
        }
        $rawCodesSize = count($rawCodes);

        $lastPatternSize = $nextStart - $lastStart;

        // Check for ample whitespace following pattern, but, to do this we first need to remember
        // that we fudged decoding CODE_STOP since it actually has 7 bars, not 6. There is a black
        // bar left to read off. Here we just skip it:
        $nextStart = $row->getNextUnset($nextStart);
        if (!$row->isRange($nextStart, min($row->getSize(), $nextStart + intdiv($nextStart - $lastStart, 2)), false)) {
            throw new NotFoundException();
        }

        // A valid symbol requires at least Start, one payload codeword, Check, and Stop.
        if ($rawCodesSize < 4) {
            throw new NotFoundException();
        }

        // Verify Mod-103 checksum over start + payload codewords before decoding payload.
        $payloadEnd = $rawCodesSize - 2; // exclusive; index of check code
        $checksumTotal = $startCode;
        for ($i = 1; $i < $payloadEnd; $i++) {
            $checksumTotal = ($checksumTotal + $i * $rawCodes[$i]) % 103;
        }
        $checkCode = $rawCodes[$payloadEnd];
        if ($checksumTotal !== $checkCode) {
            throw new ChecksumException();
        }

        // Pass 2: Decode only the verified payload codewords (excluding Start, Check, and Stop).
        $result = '';
        $resultLen = 0; // number of characters (not bytes) in $result
        $hasLeadingFNC1 = false;
        $hasSecondFNC1 = false;
        $readerInit = false;
        $isNextShifted = false;
        $upperMode = false;
        $shiftUpperMode = false;

        for ($i = 1; $i < $payloadEnd; $i++) {
            $code = $rawCodes[$i];

            $currentCodeSet = $codeSet;
            if ($isNextShifted) {
                $currentCodeSet = $codeSet === self::CODE_CODE_A ? self::CODE_CODE_B : self::CODE_CODE_A;
                $isNextShifted = false;
            }

            if ($code === self::CODE_FNC_1) {
                if ($resultLen === 0 && !$hasLeadingFNC1) {
                    // GS1 specification 5.4.3.7. and 5.4.6.4. If the first char after the start
                    // code is FNC1 then this is GS1-128.
                    $hasLeadingFNC1 = true;
                    if ($convertFNC1) {
                        $result .= ']C1';
                        $resultLen += 3;
                    }
                } elseif ($resultLen === 1 && !$hasLeadingFNC1 && !$hasSecondFNC1) {
                    $hasSecondFNC1 = true;
                    if ($convertFNC1) {
                        $result .= chr(29);
                        $resultLen++;
                    }
                } else {
                    // ISO/IEC 15417 4.3.4.3 / GS1 5.4.7.5: every subsequent FNC1 is returned as GS.
                    $result .= chr(29);
                    $resultLen++;
                }
                continue;
            }

            switch ($currentCodeSet) {
                case self::CODE_CODE_A:
                    if ($code < 64) {
                        $result .= self::chr($shiftUpperMode === $upperMode ? 32 + $code : 32 + $code + 128);
                        $resultLen++;
                        $shiftUpperMode = false;
                    } elseif ($code < 96) {
                        $result .= self::chr($shiftUpperMode === $upperMode ? $code - 64 : $code + 64);
                        $resultLen++;
                        $shiftUpperMode = false;
                    } else {
                        switch ($code) {
                            case self::CODE_FNC_2:
                                break;
                            case self::CODE_FNC_3:
                                $readerInit = true;
                                break;
                            case self::CODE_FNC_4_A:
                                if ($shiftUpperMode) {
                                    $upperMode = !$upperMode;
                                    $shiftUpperMode = false;
                                } else {
                                    $shiftUpperMode = true;
                                }
                                break;
                            case self::CODE_SHIFT:
                                $isNextShifted = true;
                                break;
                            case self::CODE_CODE_B:
                                $codeSet = self::CODE_CODE_B;
                                break;
                            case self::CODE_CODE_C:
                                $codeSet = self::CODE_CODE_C;
                                break;
                            default:
                                break;
                        }
                    }
                    break;
                case self::CODE_CODE_B:
                    if ($code < 96) {
                        $result .= self::chr($shiftUpperMode === $upperMode ? 32 + $code : 32 + $code + 128);
                        $resultLen++;
                        $shiftUpperMode = false;
                    } else {
                        switch ($code) {
                            case self::CODE_FNC_2:
                                break;
                            case self::CODE_FNC_3:
                                $readerInit = true;
                                break;
                            case self::CODE_FNC_4_B:
                                if ($shiftUpperMode) {
                                    $upperMode = !$upperMode;
                                    $shiftUpperMode = false;
                                } else {
                                    $shiftUpperMode = true;
                                }
                                break;
                            case self::CODE_SHIFT:
                                $isNextShifted = true;
                                break;
                            case self::CODE_CODE_A:
                                $codeSet = self::CODE_CODE_A;
                                break;
                            case self::CODE_CODE_C:
                                $codeSet = self::CODE_CODE_C;
                                break;
                            default:
                                break;
                        }
                    }
                    break;
                case self::CODE_CODE_C:
                    if ($code < 100) {
                        $result .= sprintf('%02d', $code);
                        $resultLen += 2;
                    } else {
                        switch ($code) {
                            case self::CODE_CODE_A:
                                $codeSet = self::CODE_CODE_A;
                                break;
                            case self::CODE_CODE_B:
                                $codeSet = self::CODE_CODE_B;
                                break;
                            default:
                                break;
                        }
                    }
                    break;
                default:
                    break;
            }
        }

        if ($resultLen === 0 && !$readerInit) {
            // false positive
            throw new NotFoundException();
        }

        $left = ($startPatternInfo[1] + $startPatternInfo[0]) / 2.0;
        $right = $lastStart + $lastPatternSize / 2.0;
        return new Result($result, 'CODE_128', $left, $right, $rowNumber);
    }
}
