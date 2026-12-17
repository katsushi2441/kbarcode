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
 * Based on com.google.zxing.oned.MultiFormatOneDReader. Only EAN-13, EAN-8, UPC-A, CODE 39,
 * CODE 128 and ITF are ported; Codabar, Code 93, UPC-E and RSS are not.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class MultiFormatOneDReader extends OneDReader
{
    public const FORMATS = ['EAN_13', 'EAN_8', 'UPC_A', 'CODE_39', 'CODE_128', 'ITF'];

    /** @var OneDReader[] */
    private array $readers = [];

    public function __construct(array $hints)
    {
        $possibleFormats = $hints['POSSIBLE_FORMATS'] ?? null;
        $useCode39CheckDigit = !empty($hints['ASSUME_CODE_39_CHECK_DIGIT']);
        if ($possibleFormats) {
            if (in_array('EAN_13', $possibleFormats, true)
                || in_array('UPC_A', $possibleFormats, true)
                || in_array('EAN_8', $possibleFormats, true)) {
                $this->readers[] = new MultiFormatUPCEANReader($hints);
            }
            if (in_array('CODE_39', $possibleFormats, true)) {
                $this->readers[] = new Code39Reader($useCode39CheckDigit);
            }
            if (in_array('CODE_128', $possibleFormats, true)) {
                $this->readers[] = new Code128Reader();
            }
            if (in_array('ITF', $possibleFormats, true)) {
                $this->readers[] = new ITFReader();
            }
        }
        if (!$this->readers) {
            $this->readers[] = new MultiFormatUPCEANReader($hints);
            $this->readers[] = new Code39Reader();
            $this->readers[] = new Code128Reader();
            $this->readers[] = new ITFReader();
        }
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        foreach ($this->readers as $reader) {
            try {
                return $reader->decodeRow($rowNumber, $row, $hints);
            } catch (ReaderException $re) {
                // continue
            }
        }
        throw new NotFoundException();
    }
}
