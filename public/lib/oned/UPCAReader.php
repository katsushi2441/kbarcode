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
 * Based on com.google.zxing.oned.UPCAReader: decodes as EAN-13 and accepts only results
 * starting with "0", which it returns without that leading "0".
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class UPCAReader extends UPCEANReader
{
    private EAN13Reader $ean13Reader;

    public function __construct()
    {
        $this->ean13Reader = new EAN13Reader();
    }

    public function decodeRowWithStart(int $rowNumber, BitArray $row, array $startGuardRange, array $hints): Result
    {
        return self::maybeReturnResult($this->ean13Reader->decodeRowWithStart($rowNumber, $row, $startGuardRange, $hints));
    }

    public function decodeRow(int $rowNumber, BitArray $row, array $hints): Result
    {
        return self::maybeReturnResult($this->ean13Reader->decodeRow($rowNumber, $row, $hints));
    }

    public function getBarcodeFormat(): string
    {
        return 'UPC_A';
    }

    public function decodeMiddle(BitArray $row, array $startRange, string &$resultString): int
    {
        return $this->ean13Reader->decodeMiddle($row, $startRange, $resultString);
    }

    /** @throws FormatException */
    private static function maybeReturnResult(Result $result): Result
    {
        $text = $result->text;
        if ($text[0] === '0') {
            return new Result(substr($text, 1), 'UPC_A', $result->left, $result->right, $result->rowNumber);
        }
        throw new FormatException();
    }
}
