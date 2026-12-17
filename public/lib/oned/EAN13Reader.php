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
 * Based on com.google.zxing.oned.EAN13Reader.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class EAN13Reader extends UPCEANReader
{
    // For an EAN-13 barcode, the first digit is represented by the parities used
    // to encode the next six digits, according to the table below. For example,
    // if the barcode is 5 123456 789012 then the value of the first digit is
    // signified by using odd for '1', even for '2', even for '3', odd for '4',
    // odd for '5', and even for '6'.
    //
    //                Parity of next 6 digits
    //    Digit   0     1     2     3     4     5
    //       0    Odd   Odd   Odd   Odd   Odd   Odd
    //       1    Odd   Odd   Even  Odd   Even  Even
    //       2    Odd   Odd   Even  Even  Odd   Even
    //       3    Odd   Odd   Even  Even  Even  Odd
    //       4    Odd   Even  Odd   Odd   Even  Even
    //       5    Odd   Even  Even  Odd   Odd   Even
    //       6    Odd   Even  Even  Even  Odd   Odd
    //       7    Odd   Even  Odd   Even  Odd   Even
    //       8    Odd   Even  Odd   Even  Even  Odd
    //       9    Odd   Even  Even  Odd   Even  Odd
    //
    // The encoding is represented by the following array, which is a bit pattern
    // using Odd = 0 and Even = 1.
    public const FIRST_DIGIT_ENCODINGS = [0x00, 0x0B, 0x0D, 0x0E, 0x13, 0x19, 0x1C, 0x15, 0x16, 0x1A];

    public function decodeMiddle(BitArray $row, array $startRange, string &$resultString): int
    {
        $counters = [0, 0, 0, 0];
        $end = $row->getSize();
        $rowOffset = $startRange[1];

        $lgPatternFound = 0;

        for ($x = 0; $x < 6 && $rowOffset < $end; $x++) {
            $bestMatch = self::decodeDigit($row, $counters, $rowOffset, self::L_AND_G_PATTERNS);
            $resultString .= chr(48 + $bestMatch % 10);
            foreach ($counters as $counter) {
                $rowOffset += $counter;
            }
            if ($bestMatch >= 10) {
                $lgPatternFound |= 1 << (5 - $x);
            }
        }

        $resultString = self::determineFirstDigit($resultString, $lgPatternFound);

        $middleRange = self::findGuardPattern($row, $rowOffset, true, self::MIDDLE_PATTERN);
        $rowOffset = $middleRange[1];

        for ($x = 0; $x < 6 && $rowOffset < $end; $x++) {
            $bestMatch = self::decodeDigit($row, $counters, $rowOffset, self::L_PATTERNS);
            $resultString .= chr(48 + $bestMatch);
            foreach ($counters as $counter) {
                $rowOffset += $counter;
            }
        }

        return $rowOffset;
    }

    public function getBarcodeFormat(): string
    {
        return 'EAN_13';
    }

    /** @throws NotFoundException */
    private static function determineFirstDigit(string $resultString, int $lgPatternFound): string
    {
        for ($d = 0; $d < 10; $d++) {
            if ($lgPatternFound === self::FIRST_DIGIT_ENCODINGS[$d]) {
                return chr(48 + $d) . $resultString;
            }
        }
        throw new NotFoundException();
    }
}
