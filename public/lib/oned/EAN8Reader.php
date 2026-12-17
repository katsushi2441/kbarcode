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
 * Based on com.google.zxing.oned.EAN8Reader.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class EAN8Reader extends UPCEANReader
{
    public function decodeMiddle(BitArray $row, array $startRange, string &$result): int
    {
        $counters = [0, 0, 0, 0];
        $end = $row->getSize();
        $rowOffset = $startRange[1];

        for ($x = 0; $x < 4 && $rowOffset < $end; $x++) {
            $bestMatch = self::decodeDigit($row, $counters, $rowOffset, self::L_PATTERNS);
            $result .= chr(48 + $bestMatch);
            foreach ($counters as $counter) {
                $rowOffset += $counter;
            }
        }

        $middleRange = self::findGuardPattern($row, $rowOffset, true, self::MIDDLE_PATTERN);
        $rowOffset = $middleRange[1];

        for ($x = 0; $x < 4 && $rowOffset < $end; $x++) {
            $bestMatch = self::decodeDigit($row, $counters, $rowOffset, self::L_PATTERNS);
            $result .= chr(48 + $bestMatch);
            foreach ($counters as $counter) {
                $rowOffset += $counter;
            }
        }

        return $rowOffset;
    }

    public function getBarcodeFormat(): string
    {
        return 'EAN_8';
    }
}
