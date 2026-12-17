<?php
/*
 * Copyright 2007 ZXing authors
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
 * A reduced version of com.google.zxing.Result: text, format and the left/right x positions
 * of the symbol on the scanned row (the ResultPoint pair of the 1D readers).
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class Result
{
    public function __construct(
        public string $text,
        public string $format,
        public float $left,
        public float $right,
        public int $rowNumber
    ) {}
}
