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
 * Based on com.google.zxing.ReaderException / NotFoundException / FormatException /
 * ChecksumException. The PHP versions are plain exception classes.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

class ReaderException extends \Exception {}

final class NotFoundException extends ReaderException {}

final class FormatException extends ReaderException {}

final class ChecksumException extends ReaderException {}
