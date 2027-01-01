<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class CaptchaImage
{
    // Five pixels per row, seven rows per glyph. Omit ambiguous pairs such as 0/O, 1/I and 5/S.
    private const GLYPHS = [
        'A' => [14, 17, 17, 31, 17, 17, 17], 'B' => [30, 17, 17, 30, 17, 17, 30],
        'C' => [14, 17, 16, 16, 16, 17, 14], 'D' => [30, 17, 17, 17, 17, 17, 30],
        'E' => [31, 16, 16, 30, 16, 16, 31], 'F' => [31, 16, 16, 30, 16, 16, 16],
        'G' => [14, 17, 16, 23, 17, 17, 14], 'H' => [17, 17, 17, 31, 17, 17, 17],
        'J' => [31, 2, 2, 2, 2, 18, 12],     'K' => [17, 18, 20, 24, 20, 18, 17],
        'M' => [17, 27, 21, 21, 17, 17, 17], 'N' => [17, 25, 25, 21, 19, 19, 17],
        'P' => [30, 17, 17, 30, 16, 16, 16], 'Q' => [14, 17, 17, 17, 21, 18, 13],
        'R' => [30, 17, 17, 30, 20, 18, 17], 'T' => [31, 4, 4, 4, 4, 4, 4],
        'U' => [17, 17, 17, 17, 17, 17, 14], 'V' => [17, 17, 17, 17, 17, 10, 4],
        'W' => [17, 17, 17, 21, 21, 21, 10], 'X' => [17, 17, 10, 4, 10, 17, 17],
        'Y' => [17, 17, 10, 4, 4, 4, 4],
        '2' => [14, 17, 1, 2, 4, 8, 31],     '3' => [30, 1, 1, 14, 1, 1, 30],
        '4' => [2, 6, 10, 18, 31, 2, 2],     '6' => [14, 16, 16, 30, 17, 17, 14],
        '7' => [31, 1, 2, 4, 8, 8, 8],        '9' => [14, 17, 17, 15, 1, 1, 14],
    ];
    private const WIDTH = 164;
    private const HEIGHT = 56;

    public static function answer(): string
    {
        $symbols = array_keys(self::GLYPHS);
        do {
            $answer = '';
            for ($i = 0; $i < 4; ++$i) {
                $answer .= $symbols[random_int(0, count($symbols) - 1)];
            }
        } while (!preg_match('/[A-Z]/', $answer) || !preg_match('/[0-9]/', $answer));
        return $answer;
    }

    public static function render(string $answer): string
    {
        $rows = array_fill(0, self::HEIGHT, str_repeat("\0", self::WIDTH));
        for ($i = 0; $i < 4; ++$i) {
            $glyph = self::GLYPHS[$answer[$i]];
            $sx = random_int(5, 6);
            $sy = random_int(5, 6);
            $left = 9 + $i * 39 + random_int(-2, 2);
            $top = intdiv(self::HEIGHT - 7 * $sy, 2) + random_int(-3, 3);
            $lean = random_int(-7, 7);
            $tilt = random_int(-5, 5);
            $ink = chr(random_int(3, 6));
            for ($y = 0; $y < 7 * $sy; ++$y) {
                $mask = $glyph[intdiv($y, $sy)];
                $shift = intdiv(($y - 3 * $sy) * $lean, 7 * $sy);
                for ($x = 0; $x < 5 * $sx; ++$x) {
                    if ($mask & (16 >> intdiv($x, $sx))) {
                        $rise = intdiv(($x - 2 * $sx) * $tilt, 5 * $sx);
                        $rows[$top + $y + $rise][$left + $x + $shift] = $ink;
                    }
                }
            }
        }
        for ($i = 0; $i < 3; ++$i) {
            $base = random_int(10, self::HEIGHT - 11);
            $phase = random_int(0, 60) / 10;
            $period = random_int(12, 35);
            for ($x = 0; $x < self::WIDTH; ++$x) {
                $rows[$base + (int) (8 * sin($phase + $x / $period))][$x] = "\x02";
            }
        }
        for ($i = 0; $i < 240; ++$i) {
            $rows[random_int(0, self::HEIGHT - 1)][random_int(0, self::WIDTH - 1)] = chr(random_int(1, 2));
        }

        // Indexed PNG: one filter byte per scanline and one uncompressed DEFLATE block (<64 KiB).
        // No GD/zlib extension, embedded text, font files or remote image service required.
        $pixels = "\0" . implode("\0", $rows);
        $length = strlen($pixels);
        $zlib = "\x78\x01\x01" . pack('vv', $length, $length ^ 0xffff) . $pixels . hash('adler32', $pixels, true);
        $palette = hex2bin('f5f9ffbaccdf92b2cb1b3155174569304f44493277');
        $png = "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', self::WIDTH, self::HEIGHT, 8, 3, 0, 0, 0))
            . self::chunk('PLTE', $palette) . self::chunk('IDAT', $zlib) . self::chunk('IEND', '');
        return 'data:image/png;base64,' . base64_encode($png);
    }

    private static function chunk(string $type, string $bytes): string
    {
        return pack('N', strlen($bytes)) . $type . $bytes . hash('crc32b', $type . $bytes, true);
    }
}
