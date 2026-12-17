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
 * Based on com.google.zxing.oned.ITFReader: start/end guards, the 10-narrow-module quiet zone
 * on both sides and the allowed lengths (6, 8, 10, 12, 14 or longer than 14) are verified as
 * in ZXing. Like ZXing, no checksum is applied (ITF has none of its own).
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class ITFReader extends OneDReader
{
    private const MAX_AVG_VARIANCE = 0.38;
    private const MAX_INDIVIDUAL_VARIANCE_2X = 0.5; // 2x wide lines -> stricter
    private const MAX_INDIVIDUAL_VARIANCE_3X = 0.75; // 3x wide lines -> less strict

    private const W = 3; // Pixel width of a 3x wide line
    private const w = 2; // Pixel width of a 2x wide line
    private const N = 1; // Pixel width of a narrow line

    /** Valid ITF lengths. Anything longer than the largest value is also allowed. */
    private const DEFAULT_ALLOWED_LENGTHS = [6, 8, 10, 12, 14];

    // Stores the actual narrow line width of the image being decoded.
    private int $narrowLineWidth = -1;

    /** Start guard pattern. */
    private const START_PATTERN = [self::N, self::N, self::N, self::N];
    /** End guard pattern, reversed because the row is reversed before searching for it. */
    private const END_PATTERN_REVERSED = [
        [self::N, self::N, self::w], // 2x
        [self::N, self::N, self::W], // 3x
    ];

    /** Patterns of Wide / Narrow lines to indicate each digit */
    private const PATTERNS = [
        [self::N, self::N, self::w, self::w, self::N], // 0
        [self::w, self::N, self::N, self::N, self::w], // 1
        [self::N, self::w, self::N, self::N, self::w], // 2
        [self::w, self::w, self::N, self::N, self::N], // 3
        [self::N, self::N, self::w, self::N, self::w], // 4
        [self::w, self::N, self::w, self::N, self::N], // 5
        [self::N, self::w, self::w, self::N, self::N], // 6
        [self::N, self::N, self::N, self::w, self::w], // 7
        [self::w, self::N, self::N, self::w, self::N], // 8
        [self::N, self::w, self::N, self::w, self::N], // 9
        [self::N, self::N, self::W, self::W, self::N], // 0
        [self::W, self::N, self::N, self::N, self::W], // 1
        [self::N, self::W, self::N, self::N, self::W], // 2
        [self::W, self::W, self::N, self::N, self::N], // 3
        [self::N, self::N, self::W, self::N, self::W], // 4
        [self::W, self::N, self::W, self::N, self::N], // 5
        [self::N, self::W, self::W, self::N, self::N], // 6
        [self::N, self::N, self::N, self::W, self::W], // 7
        [self::W, self::N, self::N, self::W, self::N], // 8
        [self::N, self::W, self::N, self::W, self::N], // 9
    ];

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        // Find out where the Middle section (payload) starts & ends
        $startRange = $this->decodeStart($row);
        $endRange = $this->decodeEnd($row);

        $result = '';
        self::decodeMiddle($row, $startRange[1], $endRange[0], $result);

        $allowedLengths = $hints['ALLOWED_LENGTHS'] ?? null;
        if (!$allowedLengths) {
            $allowedLengths = self::DEFAULT_ALLOWED_LENGTHS;
        }

        // To avoid false positives with 2D barcodes (and other patterns), make
        // an assumption that the decoded string must be a 'standard' length if it's short
        $length = strlen($result);
        $lengthOK = false;
        $maxAllowedLength = 0;
        foreach ($allowedLengths as $allowedLength) {
            if ($length === $allowedLength) {
                $lengthOK = true;
                break;
            }
            if ($allowedLength > $maxAllowedLength) {
                $maxAllowedLength = $allowedLength;
            }
        }
        if (!$lengthOK && $length > $maxAllowedLength) {
            $lengthOK = true;
        }
        if (!$lengthOK) {
            throw new FormatException();
        }

        return new Result($result, 'ITF', (float)$startRange[1], (float)$endRange[0], $rowNumber);
    }

    /** @throws NotFoundException */
    private static function decodeMiddle(BitArray $row, int $payloadStart, int $payloadEnd, string &$resultString): void
    {
        // Digits are interleaved in pairs - 5 black lines for one digit, and the
        // 5 interleaved white lines for the second digit.
        // Therefore, need to scan 10 lines and then split these into two arrays
        $counterDigitPair = array_fill(0, 10, 0);
        $counterBlack = [0, 0, 0, 0, 0];
        $counterWhite = [0, 0, 0, 0, 0];

        while ($payloadStart < $payloadEnd) {
            // Get 10 runs of black/white.
            self::recordPattern($row, $payloadStart, $counterDigitPair);
            // Split them into each array
            for ($k = 0; $k < 5; $k++) {
                $twoK = 2 * $k;
                $counterBlack[$k] = $counterDigitPair[$twoK];
                $counterWhite[$k] = $counterDigitPair[$twoK + 1];
            }

            $resultString .= chr(48 + self::decodeDigit($counterBlack));
            $resultString .= chr(48 + self::decodeDigit($counterWhite));

            foreach ($counterDigitPair as $counterDigit) {
                $payloadStart += $counterDigit;
            }
        }
    }

    /**
     * Identify where the start of the middle / payload section starts.
     *
     * @return int[]
     * @throws NotFoundException
     */
    private function decodeStart(BitArray $row): array
    {
        $endStart = self::skipWhiteSpace($row);
        $startPattern = self::findGuardPattern($row, $endStart, self::START_PATTERN);

        // Determine the width of a narrow line in pixels. We can do this by
        // getting the width of the start pattern and dividing by 4 because its
        // made up of 4 narrow lines.
        $this->narrowLineWidth = intdiv($startPattern[1] - $startPattern[0], 4);

        $this->validateQuietZone($row, $startPattern[0]);

        return $startPattern;
    }

    /**
     * The start & end patterns must be pre/post fixed by a quiet zone. This zone must be at
     * least 10 times the width of a narrow line. Scan back until we either get to the start of
     * the barcode or match the necessary number of quiet zone pixels.
     *
     * @throws NotFoundException if the quiet zone cannot be found
     */
    private function validateQuietZone(BitArray $row, int $startPattern): void
    {
        $quietCount = $this->narrowLineWidth * 10; // expect to find this many pixels of quiet zone

        // if there are not so many pixel at all let's try as many as possible
        $quietCount = min($quietCount, $startPattern);

        if (!$row->isRange($startPattern - $quietCount, $startPattern, false)) {
            // Unable to find the necessary number of quiet zone pixels.
            throw new NotFoundException();
        }
    }

    /** @throws NotFoundException */
    private static function skipWhiteSpace(BitArray $row): int
    {
        $width = $row->getSize();
        $endStart = $row->getNextSet(0);
        if ($endStart === $width) {
            throw new NotFoundException();
        }
        return $endStart;
    }

    /**
     * Identify where the end of the middle / payload section ends.
     *
     * @return int[]
     * @throws NotFoundException
     */
    private function decodeEnd(BitArray $row): array
    {
        // For convenience, reverse the row and then search from 'the start' for the end block
        $row->reverse();
        try {
            $endStart = self::skipWhiteSpace($row);
            try {
                $endPattern = self::findGuardPattern($row, $endStart, self::END_PATTERN_REVERSED[0]);
            } catch (NotFoundException $nfe) {
                $endPattern = self::findGuardPattern($row, $endStart, self::END_PATTERN_REVERSED[1]);
            }

            // The start & end patterns must be pre/post fixed by a quiet zone. This
            // zone must be at least 10 times the width of a narrow line.
            $this->validateQuietZone($row, $endPattern[0]);

            // Now recalculate the indices of where the 'endblock' starts & stops to
            // accommodate the reversed nature of the search
            $temp = $endPattern[0];
            $endPattern[0] = $row->getSize() - $endPattern[1];
            $endPattern[1] = $row->getSize() - $temp;

            return $endPattern;
        } finally {
            // Put the row back the right way.
            $row->reverse();
        }
    }

    /**
     * @param int[] $pattern
     * @return int[]
     * @throws NotFoundException if pattern is not found
     */
    private static function findGuardPattern(BitArray $row, int $rowOffset, array $pattern): array
    {
        $patternLength = count($pattern);
        $counters = array_fill(0, $patternLength, 0);
        $width = $row->getSize();
        $isWhite = false;

        $counterPosition = 0;
        $patternStart = $rowOffset;
        $x = $rowOffset;
        while ($x < $width) {
            $next = $isWhite ? $row->getNextSet($x) : $row->getNextUnset($x);
            $counters[$counterPosition] = $next - $x;
            if ($next === $width) {
                break;
            }
            $x = $next;
            if ($counterPosition === $patternLength - 1) {
                if (self::patternMatchVariance($counters, $pattern, self::MAX_INDIVIDUAL_VARIANCE_2X) < self::MAX_AVG_VARIANCE) {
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
     * Attempts to decode a sequence of ITF black/white lines into single digit.
     *
     * @param int[] $counters
     * @throws NotFoundException if digit cannot be decoded
     */
    private static function decodeDigit(array $counters): int
    {
        $bestVariance = self::MAX_AVG_VARIANCE; // worst variance we'll accept
        $bestMatch = -1;
        $max = count(self::PATTERNS);
        for ($i = 0; $i < $max; $i++) {
            $maxVariance = ($i <= 9 ? self::MAX_INDIVIDUAL_VARIANCE_2X : self::MAX_INDIVIDUAL_VARIANCE_3X);
            $variance = self::patternMatchVariance($counters, self::PATTERNS[$i], $maxVariance);
            if ($variance < $bestVariance) {
                $bestVariance = $variance;
                $bestMatch = $i;
            } elseif ($variance === $bestVariance) {
                // if we find a second 'best match' with the same variance, we can not reliably
                // report to have a suitable match
                $bestMatch = -1;
            }
        }
        if ($bestMatch >= 0) {
            return $bestMatch % 10;
        }
        throw new NotFoundException();
    }
}
