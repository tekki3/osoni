<?php
declare(strict_types=1);

namespace Osoni\Documents;

use RuntimeException;

/** @internal */
final class PdfFont
{
    /** @var array<int, self> */
    private static array $fonts = [];
    private int $cmap;
    private int $segments;
    /** @var array<int, int> */
    private array $glyphs = [];

    private function __construct(public readonly string $contents)
    {
        $tables = $this->u16(4);
        $cmapTable = 0;
        for ($index = 0; $index < $tables; $index++) {
            $record = 12 + $index * 16;
            if (substr($contents, $record, 4) === 'cmap') {
                $cmapTable = $this->u32($record + 8);
                break;
            }
        }
        if ($cmapTable === 0) {
            throw new RuntimeException('The bundled PDF font has no character map.');
        }
        $count = $this->u16($cmapTable + 2);
        for ($index = 0; $index < $count; $index++) {
            $record = $cmapTable + 4 + $index * 8;
            if ($this->u16($record) === 3 && $this->u16($record + 2) === 1) {
                $this->cmap = $cmapTable + $this->u32($record + 4);
                if ($this->u16($this->cmap) !== 4) {
                    throw new RuntimeException('The bundled PDF font has an unsupported character map.');
                }
                $this->segments = intdiv($this->u16($this->cmap + 6), 2);
                return;
            }
        }
        throw new RuntimeException('The bundled PDF font has no Unicode character map.');
    }

    public static function load(bool $bold): self
    {
        $index = (int) $bold;
        if (!isset(self::$fonts[$index])) {
            $path = __DIR__ . '/fonts/DejaVuSansMono' . ($bold ? '-Bold' : '') . '.ttf';
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException('The bundled PDF font is missing or unreadable.');
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Cannot read the bundled PDF font.');
            }
            self::$fonts[$index] = new self($contents);
        }
        return self::$fonts[$index];
    }

    public function glyph(int $code): int
    {
        if (isset($this->glyphs[$code])) {
            return $this->glyphs[$code];
        }
        $end = $this->cmap + 14;
        $start = $end + 2 * $this->segments + 2;
        $delta = $start + 2 * $this->segments;
        $ranges = $delta + 2 * $this->segments;
        for ($index = 0; $index < $this->segments; $index++) {
            $first = $this->u16($start + 2 * $index);
            if ($code >= $first && $code <= $this->u16($end + 2 * $index)) {
                $offset = $this->u16($ranges + 2 * $index);
                $glyph = $offset === 0 ? $code : $this->u16($ranges + 2 * $index + $offset + 2 * ($code - $first));
                return $this->glyphs[$code] = $glyph === 0 ? 0 : ($glyph + $this->u16($delta + 2 * $index)) & 0xFFFF;
            }
        }
        return $this->glyphs[$code] = 0;
    }

    private function u16(int $offset): int
    {
        if ($offset < 0 || $offset + 2 > strlen($this->contents)) {
            throw new RuntimeException('The bundled PDF font is invalid.');
        }
        return unpack('n', $this->contents, $offset)[1];
    }

    private function u32(int $offset): int
    {
        if ($offset < 0 || $offset + 4 > strlen($this->contents)) {
            throw new RuntimeException('The bundled PDF font is invalid.');
        }
        return unpack('N', $this->contents, $offset)[1];
    }
}
