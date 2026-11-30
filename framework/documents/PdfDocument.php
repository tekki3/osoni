<?php
declare(strict_types=1);

namespace Osoni\Documents;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/PdfFont.php';

final class PdfDocument
{
    /** @var list<array{text: string, size: int, bold: bool}> */
    private array $lines = [];
    private float $pageWidth = 595.28;
    private float $pageHeight = 841.89;
    private float $topMargin = 41.89;
    private float $rightMargin = 42.28;
    private float $bottomMargin = 42;
    private float $leftMargin = 42;
    private bool $customGeometry = false;

    public function page(string $orientation = 'portrait'): self
    {
        $this->ensureEmpty();
        if (!in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new InvalidArgumentException('PDF orientation must be portrait or landscape.');
        }
        $width = $orientation === 'portrait' ? 595.28 : 841.89;
        $height = $orientation === 'portrait' ? 841.89 : 595.28;
        $this->validateGeometry($width, $height, $this->topMargin, $this->rightMargin, $this->bottomMargin, $this->leftMargin);
        $this->pageWidth = $width;
        $this->pageHeight = $height;
        $this->customGeometry = true;
        return $this;
    }

    public function margins(float $top, float $right, float $bottom, float $left): self
    {
        $this->ensureEmpty();
        $this->validateGeometry($this->pageWidth, $this->pageHeight, $top, $right, $bottom, $left);
        $this->topMargin = $top;
        $this->rightMargin = $right;
        $this->bottomMargin = $bottom;
        $this->leftMargin = $left;
        $this->customGeometry = true;
        return $this;
    }

    public function heading(string $text, int $level = 1): self
    {
        if ($level < 1 || $level > 3) {
            throw new InvalidArgumentException('PDF heading levels must be between 1 and 3.');
        }
        $this->append($text, [1 => 18, 2 => 15, 3 => 12][$level], true);
        return $this;
    }

    public function paragraph(string $text): self
    {
        $this->append($text, 11, false);
        return $this;
    }

    /** @param list<string> $headers @param iterable<list<string|int|float|bool|null>> $rows */
    public function table(array $headers, iterable $rows): self
    {
        Documents::row($headers);
        if ($headers === [] || count($headers) > 10) {
            throw new InvalidArgumentException('PDF tables require 1 to 10 columns.');
        }
        foreach ($headers as $header) {
            if (!is_string($header)) {
                throw new InvalidArgumentException('Table headers must be strings.');
            }
        }
        $characters = (int) floor(($this->pageWidth - $this->leftMargin - $this->rightMargin) / 6);
        $width = intdiv($characters - (count($headers) - 1) * 3, count($headers));
        if ($width < 1) {
            throw new InvalidArgumentException('PDF table columns do not fit within the page margins.');
        }
        $lines = self::tableLines($headers, $width, true);
        foreach ($rows as $row) {
            Documents::row($row);
            if (count($row) !== count($headers)) {
                throw new InvalidArgumentException('Table rows must match the number of headers.');
            }
            array_push($lines, ...self::tableLines($row, $width, false));
        }
        array_push($this->lines, ...$lines);
        $this->lines[] = ['text' => '', 'size' => 10, 'bold' => false];
        return $this;
    }

    public function build(): DocumentFile
    {
        $pages = [];
        $stream = '';
        $y = $this->pageHeight - $this->topMargin;
        $unicode = false;
        foreach ($this->lines as $line) {
            if (self::needsUnicode($line['text'])) {
                $unicode = true;
                break;
            }
        }
        $characters = [];
        foreach ($this->lines as $line) {
            $height = $line['size'] + 5;
            if ($y - $height < $this->bottomMargin) {
                $pages[] = $stream;
                $stream = '';
                $y = $this->pageHeight - $this->topMargin;
            }
            if ($unicode) {
                $chunks = [];
                $plain = [];
                preg_match_all('/\X/u', $line['text'], $clusters);
                foreach ($clusters[0] as $cluster) {
                    $parts = [];
                    $actual = '';
                    preg_match_all('/./us', $cluster, $matches);
                    foreach ($matches[0] as $character) {
                        $encoded = iconv('UTF-8', 'UTF-16BE', $character);
                        if ($encoded === false || strlen($encoded) !== 2) {
                            throw new InvalidArgumentException('PDF text contains an unsupported character.');
                        }
                        $code = unpack('n', $encoded)[1];
                        $characters[$code] = true;
                        if (preg_match('/^\p{M}$/u', $character)) {
                            $parts[] = '602';
                        }
                        $actual .= strtoupper(bin2hex($encoded));
                        $parts[] = '<' . strtoupper(bin2hex($encoded)) . '>';
                    }
                    if (count($matches[0]) > 1) {
                        if ($plain !== []) {
                            $chunks[] = '[' . implode(' ', $plain) . '] TJ';
                            $plain = [];
                        }
                        $chunks[] = '/Span << /ActualText <FEFF' . $actual . '> >> BDC ['
                            . implode(' ', $parts) . '] TJ EMC';
                    } else {
                        array_push($plain, ...$parts);
                    }
                }
                if ($plain !== []) {
                    $chunks[] = '[' . implode(' ', $plain) . '] TJ';
                }
                $text = implode(' ', $chunks);
            } else {
                $encoded = iconv('UTF-8', 'Windows-1252', $line['text']);
                if ($encoded === false) {
                    throw new RuntimeException('Cannot encode PDF text.');
                }
                $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
                $text = '(' . $escaped . ') Tj';
            }
            $baseline = $this->customGeometry ? $y - $line['size'] : $y;
            $stream .= 'BT /' . ($line['bold'] ? 'F2' : 'F1') . ' ' . $line['size']
                . ' Tf 1 0 0 1 ' . self::number($this->leftMargin) . ' ' . self::number($baseline) . ' Tm ' . $text . " ET\n";
            $y -= $height;
        }
        $pages[] = $stream;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $fontObjects = 5 + count($pages) * 2;
        $fonts = $unicode
            ? '/F1 ' . $fontObjects . ' 0 R /F2 ' . ($fontObjects + 5) . ' 0 R'
            : '/F1 3 0 R /F2 4 0 R';
        foreach ($pages as $index => $content) {
            $id = 5 + $index * 2;
            $kids[] = $id . ' 0 R';
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
                . self::number($this->pageWidth) . ' ' . self::number($this->pageHeight) . ']'
                . ' /Resources << /Font << ' . $fonts . ' >> >> /Contents ' . ($id + 1) . ' 0 R >>';
            $objects[$id + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Count ' . count($pages) . ' /Kids [' . implode(' ', $kids) . '] >>';
        if ($unicode) {
            $toUnicode = $fontObjects + 10;
            foreach ([false, true] as $bold) {
                $font = PdfFont::load($bold);
                $id = $fontObjects + ($bold ? 5 : 0);
                $name = $bold ? 'DejaVuSansMono-Bold' : 'DejaVuSansMono';
                $map = str_repeat("\0", (max(array_keys($characters)) + 1) * 2);
                foreach ($characters as $code => $_) {
                    $glyph = $font->glyph($code);
                    if ($glyph === 0) {
                        throw new InvalidArgumentException(sprintf('The PDF font does not support U+%04X.', $code));
                    }
                    $map[$code * 2] = chr($glyph >> 8);
                    $map[$code * 2 + 1] = chr($glyph & 255);
                }
                $objects[$id] = '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name
                    . ' /Encoding /Identity-H /DescendantFonts [' . ($id + 1) . ' 0 R] /ToUnicode ' . $toUnicode . ' 0 R >>';
                $objects[$id + 1] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name
                    . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
                    . ' /FontDescriptor ' . ($id + 2) . ' 0 R /DW 602 /CIDToGIDMap ' . ($id + 4) . ' 0 R >>';
                $bbox = $bold ? '-447 -394 732 1041' : '-559 -375 718 1029';
                $objects[$id + 2] = '<< /Type /FontDescriptor /FontName /' . $name
                    . ' /Flags 33 /FontBBox [' . $bbox . '] /ItalicAngle 0 /Ascent 928 /Descent -236'
                    . ' /CapHeight 729 /StemV ' . ($bold ? '120' : '80') . ' /FontFile2 ' . ($id + 3) . ' 0 R >>';
                $fontData = $font->contents;
                $objects[$id + 3] = '<< /Length ' . (strlen($fontData) + 1) . ' /Length1 ' . strlen($fontData)
                    . " >>\nstream\n" . $fontData . "\nendstream";
                $objects[$id + 4] = '<< /Length ' . (strlen($map) + 2) . " >>\nstream\n" . $map . "\0\nendstream";
            }
            $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
                . "/CMapName /OsoniUnicode def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\nendcmap\n"
                . "CMapName currentdict /CMap defineresource pop\nend\nend\n";
            $objects[$toUnicode] = '<< /Length ' . strlen($cmap) . " >>\nstream\n" . $cmap . 'endstream';
        }
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
        for ($id = 1; $id < $count; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return new DocumentFile($pdf, 'application/pdf', 'pdf');
    }

    private function append(string $text, int $size, bool $bold): void
    {
        $text = self::encode($text);
        $width = max(1, (int) floor(($this->pageWidth - $this->leftMargin - $this->rightMargin) / ($size * 0.6)));
        foreach (self::wrap($text, $width) as $line) {
            $this->lines[] = ['text' => $line, 'size' => $size, 'bold' => $bold];
        }
        $this->lines[] = ['text' => '', 'size' => 5, 'bold' => false];
    }

    private function ensureEmpty(): void
    {
        if ($this->lines !== []) {
            throw new \LogicException('Configure PDF page geometry before adding content.');
        }
    }

    private function validateGeometry(float $width, float $height, float $top, float $right, float $bottom, float $left): void
    {
        foreach ([$top, $right, $bottom, $left] as $margin) {
            if (!is_finite($margin) || $margin < 0) {
                throw new InvalidArgumentException('PDF margins must be finite nonnegative numbers of points.');
            }
        }
        if ($left + $right + 10.8 > $width || $top + $bottom + 23 > $height) {
            throw new InvalidArgumentException('PDF margins leave insufficient space for content.');
        }
    }

    private static function number(float $number): string
    {
        return rtrim(rtrim(sprintf('%.4F', $number), '0'), '.');
    }

    private static function encode(string $text): string
    {
        Documents::text($text);
        if (str_contains($text, "\x7f")) {
            throw new InvalidArgumentException('PDF text must not contain control characters other than tabs and line breaks.');
        }
        if (preg_match('/(?:^|[\r\n])\p{M}/u', $text)) {
            throw new InvalidArgumentException('PDF combining marks must follow a character.');
        }
        if (!function_exists('iconv')) {
            throw new RuntimeException('PDF creation requires the native iconv extension.');
        }
        if (preg_match('/[^\x{0}-\x{7F}\x{A0}-\x{FF}\x{20AC}\x{201A}\x{192}\x{201E}\x{2026}\x{2020}\x{2021}\x{2C6}\x{2030}\x{160}\x{2039}\x{152}\x{17D}\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2013}\x{2014}\x{2DC}\x{2122}\x{161}\x{203A}\x{153}\x{17E}\x{178}\x{300}-\x{36F}\x{370}-\x{52F}\x{1F00}-\x{1FFF}\x{2DE0}-\x{2DFF}\x{A640}-\x{A69F}]/u', $text)) {
            throw new InvalidArgumentException('PDF text supports Windows-1252 and supported Greek and Cyrillic characters only.');
        }
        if (self::needsUnicode($text)) {
            preg_match_all('/[^\x{0}-\x{7F}]/u', $text, $matches);
            foreach ($matches[0] as $character) {
                $code = unpack('n', iconv('UTF-8', 'UTF-16BE', $character))[1];
                if (PdfFont::load(false)->glyph($code) === 0 || PdfFont::load(true)->glyph($code) === 0) {
                    throw new InvalidArgumentException(sprintf('The PDF font does not support U+%04X.', $code));
                }
            }
        }
        return str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);
    }

    private static function needsUnicode(string $text): bool
    {
        return preg_match('/[\x{300}-\x{36F}\x{370}-\x{52F}\x{1F00}-\x{1FFF}\x{2DE0}-\x{2DFF}\x{A640}-\x{A69F}]/u', $text) === 1;
    }

    /** @return list<string> */
    private static function wrap(string $text, int $width): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            preg_match_all('/\X/u', $paragraph, $matches);
            $characters = $matches[0];
            $count = count($characters);
            $offset = 0;
            while ($count - $offset > $width) {
                $end = $offset + $width;
                $break = $end;
                if ($characters[$end] !== ' ') {
                    while ($break > $offset && $characters[$break] !== ' ') {
                        $break--;
                    }
                    if ($break === $offset) {
                        $break = $end;
                    }
                }
                $lines[] = implode('', array_slice($characters, $offset, $break - $offset));
                $offset = $break + ($characters[$break] === ' ' ? 1 : 0);
            }
            $lines[] = implode('', array_slice($characters, $offset));
        }
        return $lines;
    }

    /** @param list<string|int|float|bool|null> $row @return list<array{text: string, size: int, bold: bool}> */
    private static function tableLines(array $row, int $width, bool $bold): array
    {
        $cells = [];
        foreach ($row as $value) {
            $cells[] = self::wrap(self::encode(Documents::cell($value)), $width);
        }
        $height = max(array_map('count', $cells));
        $lines = [];
        for ($index = 0; $index < $height; $index++) {
            $parts = [];
            foreach ($cells as $cell) {
                $value = $cell[$index] ?? '';
                preg_match_all('/\X/u', $value, $characters);
                $parts[] = $value . str_repeat(' ', max(0, $width - count($characters[0])));
            }

            $lines[] = ['text' => implode(' | ', $parts), 'size' => 10, 'bold' => $bold];
        }
        return $lines;
    }
}
