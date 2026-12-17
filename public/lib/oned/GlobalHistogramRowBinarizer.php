<?php
/*
 * Copyright 2009 ZXing authors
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
 * Based on com.google.zxing.common.GlobalHistogramBinarizer: only the row path
 * (getBlackRow + estimateBlackPoint) used by the 1D readers. It takes a row of
 * luminance values (0-255) instead of a LuminanceSource.
 */

declare(strict_types=1);

namespace Kbarcode\OneD;

final class GlobalHistogramRowBinarizer
{
    private const LUMINANCE_BITS = 5;
    private const LUMINANCE_SHIFT = 8 - self::LUMINANCE_BITS;
    private const LUMINANCE_BUCKETS = 1 << self::LUMINANCE_BITS;

    /**
     * Applies simple sharpening to the row data and thresholds it at a black point estimated
     * from the row's histogram.
     *
     * @param int[] $lum luminance 0-255 (0 = black)
     * @throws NotFoundException if the row has too little contrast
     */
    public static function getBlackRow(array $lum): BitArray
    {
        $width = count($lum);
        $buckets = array_fill(0, self::LUMINANCE_BUCKETS, 0);
        foreach ($lum as $v) {
            $buckets[$v >> self::LUMINANCE_SHIFT]++;
        }
        $blackPoint = self::estimateBlackPoint($buckets);

        $bits = array_fill(0, $width, 0);
        if ($width < 3) {
            // Special case for very small images
            for ($x = 0; $x < $width; $x++) {
                if ($lum[$x] < $blackPoint) {
                    $bits[$x] = 1;
                }
            }
        } else {
            $threshold2 = $blackPoint << 1;
            $left = $lum[0];
            $center = $lum[1];
            for ($x = 1; $x < $width - 1; $x++) {
                $right = $lum[$x + 1];
                // A simple -1 4 -1 box filter with a weight of 2:
                // ((4 * center - left - right) / 2) < blackPoint
                if ((($center << 2) - $left - $right) < $threshold2) {
                    $bits[$x] = 1;
                }
                $left = $center;
                $center = $right;
            }
        }
        return new BitArray($bits);
    }

    /**
     * @param int[] $buckets
     * @throws NotFoundException
     */
    public static function estimateBlackPoint(array $buckets): int
    {
        // Find the tallest peak in the histogram.
        $numBuckets = count($buckets);
        $maxBucketCount = 0;
        $firstPeak = 0;
        $firstPeakSize = 0;
        for ($x = 0; $x < $numBuckets; $x++) {
            if ($buckets[$x] > $firstPeakSize) {
                $firstPeak = $x;
                $firstPeakSize = $buckets[$x];
            }
            if ($buckets[$x] > $maxBucketCount) {
                $maxBucketCount = $buckets[$x];
            }
        }

        // Find the second-tallest peak which is somewhat far from the tallest peak.
        $secondPeak = 0;
        $secondPeakScore = 0;
        for ($x = 0; $x < $numBuckets; $x++) {
            $distanceToBiggest = $x - $firstPeak;
            // Encourage more distant second peaks by multiplying by square of distance.
            $score = $buckets[$x] * $distanceToBiggest * $distanceToBiggest;
            if ($score > $secondPeakScore) {
                $secondPeak = $x;
                $secondPeakScore = $score;
            }
        }

        // Make sure firstPeak corresponds to the black peak.
        if ($firstPeak > $secondPeak) {
            $temp = $firstPeak;
            $firstPeak = $secondPeak;
            $secondPeak = $temp;
        }

        // If there is too little contrast in the image to pick a meaningful black point, throw
        // rather than waste time trying to decode the image, and risk false positives.
        if ($secondPeak - $firstPeak <= intdiv($numBuckets, 16)) {
            throw new NotFoundException();
        }

        // Find a valley between them that is low and closer to the white peak.
        $bestValley = $secondPeak - 1;
        $bestValleyScore = -1;
        for ($x = $secondPeak - 1; $x > $firstPeak; $x--) {
            $fromFirst = $x - $firstPeak;
            $score = $fromFirst * $fromFirst * ($secondPeak - $x) * ($maxBucketCount - $buckets[$x]);
            if ($score > $bestValleyScore) {
                $bestValley = $x;
                $bestValleyScore = $score;
            }
        }

        return $bestValley << self::LUMINANCE_SHIFT;
    }
}
