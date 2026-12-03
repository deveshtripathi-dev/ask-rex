<?php

namespace AskRex\Knowledge;

/** Vector helpers: vectors are stored as packed 32-bit floats (little endian) in a BLOB. */
class Vectors
{
    /**
     * @param float[] $vector
     * @return float[] the same direction with length 1
     */
    public static function normalise(array $vector): array
    {
        $length = 0.0;
        foreach ($vector as $value) {
            $length += $value * $value;
        }
        $length = sqrt($length);
        if ($length == 0) {
            return array_map('floatval', $vector);
        }
        return array_map(function ($value) use ($length) {
            return $value / $length;
        }, $vector);
    }

    /** @param float[] $vector */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /** @return float[] */
    public static function unpack(string $blob): array
    {
        return array_values(unpack('g*', $blob) ?: []);
    }

    /**
     * Dot product; for normalised vectors this is the cosine similarity (1 = same direction).
     *
     * @param float[] $a
     * @param float[] $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }
        return $sum;
    }
}
