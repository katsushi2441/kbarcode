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
 * Based on com.google.zxing.oned.MultiFormatUPCEANReader. UPC-E is not ported, so it is
 * not part of the default reader list.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class MultiFormatUPCEANReader extends OneDReader
{
    /** @var UPCEANReader[] */
    private array $readers = [];

    public function __construct(array $hints)
    {
        $possibleFormats = $hints['POSSIBLE_FORMATS'] ?? null;
        if ($possibleFormats) {
            if (in_array('EAN_13', $possibleFormats, true)) {
                $this->readers[] = new EAN13Reader();
            } elseif (in_array('UPC_A', $possibleFormats, true)) {
                $this->readers[] = new UPCAReader();
            }
            if (in_array('EAN_8', $possibleFormats, true)) {
                $this->readers[] = new EAN8Reader();
            }
        }
        if (!$this->readers) {
            $this->readers[] = new EAN13Reader();
            // UPC-A is covered by EAN-13
            $this->readers[] = new EAN8Reader();
        }
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        // Compute this location once and reuse it on multiple implementations
        $startGuardPattern = UPCEANReader::findStartGuardPattern($row);
        foreach ($this->readers as $reader) {
            try {
                $result = $reader->decodeRowWithStart($rowNumber, $row, $startGuardPattern, $hints);
                // Special case: a 12-digit code encoded in UPC-A is identical to a "0"
                // followed by those 12 digits encoded as EAN-13. Each will recognize such a code,
                // UPC-A as a 12-digit string and EAN-13 as a 13-digit string starting with "0".
                // If we've been looking for both types, we'd like to call it a UPC-A code.
                // But, don't return UPC-A if UPC-A was not a requested format!
                $ean13MayBeUPCA = $result->format === 'EAN_13' && $result->text[0] === '0';
                $possibleFormats = $hints['POSSIBLE_FORMATS'] ?? null;
                $canReturnUPCA = !$possibleFormats || in_array('UPC_A', $possibleFormats, true);
                if ($ean13MayBeUPCA && $canReturnUPCA) {
                    return new Result(substr($result->text, 1), 'UPC_A', $result->left, $result->right, $result->rowNumber);
                }
                return $result;
            } catch (ReaderException $ignored) {
                // continue
            }
        }
        throw new NotFoundException();
    }
}
