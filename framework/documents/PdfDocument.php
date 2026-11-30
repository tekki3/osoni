<?php
declare(strict_types=1);

namespace Osoni\Documents;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/PdfFont.php';

final class PdfDocument
{
    /** @var list<array<string, mixed>> */
    private array $lines = [];
    private float $pageWidth = 595.28;
    private float $pageHeight = 841.89;
    private float $topMargin = 41.89;
    private float $rightMargin = 42.28;
    private float $bottomMargin = 42;
    private float $leftMargin = 42;
    private bool $customGeometry = false;
    /** @var list<array{width: int, height: int, data: string, filter: string, colors: string, alpha: ?string}> */
    private array $images = [];
    /** @var list<array<string, mixed>> */
    private array $decorations = [];
    /** @var array{size: int, bold: bool, color: string, align: string, spacing: float, font: string} */
    private array $textStyle = ['size' => 11, 'bold' => false, 'color' => '#000000', 'align' => 'left', 'spacing' => 5, 'font' => 'mono'];
    /** @var null|array{columns: list<string>, height: float, style: array{size: int, bold: bool, color: string, align: string, spacing: float, font: string}} */
    private ?array $header = null;
    /** @var null|array{columns: list<string>, height: float, style: array{size: int, bold: bool, color: string, align: string, spacing: float, font: string}} */
    private ?array $footer = null;

    /**
     * Set defaults for text() elements. Coordinates and dimensions are PDF points.
     * @param array{size?: int, bold?: bool, color?: string, align?: string, spacing?: int|float, font?: string} $style
     */
    public function style(array $style): self
    {
        $this->textStyle = self::textOptions($style, $this->textStyle);
        return $this;
    }

    /**
     * Add flowing text, or place a text box at an absolute top-left coordinate.
     * @param array{size?: int, bold?: bool, color?: string, align?: string, spacing?: int|float, font?: string, x?: int|float, y?: int|float, width?: int|float, padding?: int|float, background?: string, keepTogether?: bool} $options
     */
    public function text(string $text, array $options = []): self
    {
        $text = self::encode($text);
        $allowed = ['size', 'bold', 'color', 'align', 'spacing', 'font', 'x', 'y', 'width', 'padding', 'background', 'keepTogether'];
        foreach (array_keys($options) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('Unknown PDF text option: ' . $key);
            }
        }
        $style = self::textOptions(array_intersect_key($options, $this->textStyle), $this->textStyle);
        $x = self::coordinate($options['x'] ?? $this->leftMargin);
        $width = self::positive($options['width'] ?? ($this->pageWidth - $this->rightMargin - $x));
        if ($x + $width > $this->pageWidth) {
            throw new InvalidArgumentException('PDF text box extends beyond the page.');
        }
        $absoluteY = array_key_exists('y', $options) ? self::coordinate($options['y']) : null;
        $keepTogether = $options['keepTogether'] ?? false;
        if (!is_bool($keepTogether) || ($keepTogether && $absoluteY !== null)) {
            throw new InvalidArgumentException('PDF keepTogether requires flowing text and a boolean value.');
        }
        $padding = self::coordinate($options['padding'] ?? 0);
        $background = $options['background'] ?? null;
        if ($background !== null) {
            if (!is_string($background)) {
                throw new InvalidArgumentException('PDF colors must use #RRGGBB notation.');
            }
            self::color($background);
        }
        if ($width <= 2 * $padding) {
            throw new InvalidArgumentException('PDF text box is too narrow for its padding.');
        }
        $wrapped = self::wrapWidth($text, $width - 2 * $padding, $style['size'], $style['font'], $style['bold']);
        $height = $style['size'] + $style['spacing'] + 2 * $padding;
        if ($absoluteY === null && $height > $this->pageHeight - $this->topMargin - $this->bottomMargin) {
            throw new InvalidArgumentException('PDF text line does not fit between the page margins.');
        }
        if ($absoluteY !== null && $absoluteY + count($wrapped) * $height > $this->pageHeight) {
            throw new InvalidArgumentException('Positioned PDF text extends beyond the page.');
        }
        if ($keepTogether) {
            $this->lines[] = ['kind' => 'keep', 'height' => count($wrapped) * $height];
        }
        foreach ($wrapped as $index => $line) {
            $this->lines[] = [
                'text' => $line, 'size' => $style['size'], 'bold' => $style['bold'],
                'color' => $style['color'], 'align' => $style['align'], 'width' => $width - 2 * $padding,
                'font' => $style['font'],
                'x' => $x + $padding, 'y' => $absoluteY === null ? null : $absoluteY + $index * $height,
                'height' => $height, 'padding' => $padding, 'background' => $background, 'boxWidth' => $width,
            ];
        }
        return $this;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#000000', float $width = 1): self
    {
        foreach ([$x1, $y1, $x2, $y2] as $coordinate) {
            self::coordinate($coordinate);
        }
        self::color($color);
        self::positive($width);
        if ($x1 > $this->pageWidth || $x2 > $this->pageWidth || $y1 > $this->pageHeight || $y2 > $this->pageHeight) {
            throw new InvalidArgumentException('PDF line extends beyond the page.');
        }
        $this->lines[] = ['kind' => 'line', 'x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2, 'color' => $color, 'width' => $width];
        return $this;
    }

    public function rectangle(float $x, float $y, float $width, float $height, string $color): self
    {
        self::coordinate($x);
        self::coordinate($y);
        self::positive($width);
        self::positive($height);
        self::color($color);
        if ($x + $width > $this->pageWidth || $y + $height > $this->pageHeight) {
            throw new InvalidArgumentException('PDF rectangle extends beyond the page.');
        }
        $this->lines[] = ['kind' => 'rectangle', 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'color' => $color];
        return $this;
    }

    /**
     * Add a local JPEG or PNG. A supplied width and height form an aspect-preserving bounding box.
     * @param array{x?: int|float, y?: int|float, width?: int|float, height?: int|float, align?: string, spacing?: int|float} $options
     */
    public function image(string $path, array $options = []): self
    {
        foreach (array_keys($options) as $key) {
            if (!in_array($key, ['x', 'y', 'width', 'height', 'align', 'spacing'], true)) {
                throw new InvalidArgumentException('Unknown PDF image option: ' . $key);
            }
        }
        $align = $options['align'] ?? 'left';
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            throw new InvalidArgumentException('PDF image alignment must be left, center, or right.');
        }
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('PDF images must be readable local files.');
        }
        $data = file_get_contents($path, false, null, 0, 20 * 1024 * 1024 + 1);
        if ($data === false) {
            throw new RuntimeException('Cannot read the PDF image.');
        }
        if (strlen($data) > 20 * 1024 * 1024) {
            throw new InvalidArgumentException('PDF images must not exceed 20 MiB.');
        }
        $image = self::readImage($data);
        $width = isset($options['width']) ? self::positive($options['width']) : null;
        $height = isset($options['height']) ? self::positive($options['height']) : null;
        $scale = $width !== null && $height !== null ? min($width / $image['width'], $height / $image['height'])
            : ($width !== null ? $width / $image['width'] : ($height !== null ? $height / $image['height'] : 1));
        $width = $image['width'] * $scale;
        $height = $image['height'] * $scale;
        $available = $this->pageWidth - $this->leftMargin - $this->rightMargin;
        $x = isset($options['x']) ? self::coordinate($options['x']) : $this->leftMargin
            + ($align === 'right' ? $available - $width : ($align === 'center' ? ($available - $width) / 2 : 0));
        $y = isset($options['y']) ? self::coordinate($options['y']) : null;
        $spacing = self::coordinate($options['spacing'] ?? 5);
        if ($x < 0 || $x + $width > $this->pageWidth || ($y !== null && $y + $height > $this->pageHeight)
            || ($y === null && $height + $spacing > $this->pageHeight - $this->topMargin - $this->bottomMargin)) {
            throw new InvalidArgumentException('PDF image does not fit in the available page area.');
        }
        $index = count($this->images);
        $this->images[] = $image;
        $this->lines[] = ['kind' => 'image', 'image' => $index, 'x' => $x, 'y' => $y,
            'width' => $width, 'height' => $height, 'spacing' => $spacing];
        return $this;
    }

    public function pageBreak(): self
    {
        $this->lines[] = ['kind' => 'break'];
        return $this;
    }

    /**
     * Repeat absolute text, images and vector graphics on every page.
     * @param callable(self): void $draw
     */
    public function repeatOnPages(callable $draw): self
    {
        $canvas = new self();
        $canvas->pageWidth = $this->pageWidth;
        $canvas->pageHeight = $this->pageHeight;
        $canvas->topMargin = $this->topMargin;
        $canvas->rightMargin = $this->rightMargin;
        $canvas->bottomMargin = $this->bottomMargin;
        $canvas->leftMargin = $this->leftMargin;
        $canvas->textStyle = $this->textStyle;
        $draw($canvas);
        if ($canvas->pageWidth !== $this->pageWidth || $canvas->pageHeight !== $this->pageHeight
            || $canvas->topMargin !== $this->topMargin || $canvas->rightMargin !== $this->rightMargin
            || $canvas->bottomMargin !== $this->bottomMargin || $canvas->leftMargin !== $this->leftMargin
            || $canvas->header !== null || $canvas->footer !== null || $canvas->decorations !== []) {
            throw new InvalidArgumentException('PDF repeating decorations cannot change page geometry or running regions.');
        }
        foreach ($canvas->lines as $item) {
            $kind = $item['kind'] ?? 'text';
            if (!in_array($kind, ['text', 'image', 'line', 'rectangle'], true)
                || (($kind === 'text' || $kind === 'image') && !isset($item['y']))) {
                throw new InvalidArgumentException('PDF repeating decorations must be absolutely positioned.');
            }
        }
        $offset = count($this->images);
        array_push($this->images, ...$canvas->images);
        foreach ($canvas->lines as $item) {
            if (($item['kind'] ?? '') === 'image') {
                $item['image'] += $offset;
            }
            $this->decorations[] = $item;
        }
        return $this;
    }

    /**
     * Flow text blocks side by side, keeping the block together when it fits a page.
     * @param list<string> $columns
     * @param array<string, mixed> $options Table width, alignment, padding and text style options.
     */
    public function columns(array $columns, array $options = []): self
    {
        Documents::row($columns);
        if ($columns === [] || count($columns) > 10) {
            throw new InvalidArgumentException('PDF columns require one to ten text blocks.');
        }
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('PDF column blocks must be strings.');
            }
        }
        $options['showHeader'] = false;
        $options['repeatHeader'] = false;
        return $this->layoutTable(array_fill(0, count($columns), ''), [$columns], $options);
    }

    /**
     * Repeat text in the reserved header area. {page} and {pages} are replaced when building.
     * @param string|list<string> $content
     * @param array{size?: int, bold?: bool, color?: string, align?: string, spacing?: int|float, font?: string} $style
     */
    public function header(string|array $content, float $height = 30, array $style = []): self
    {
        $region = $this->runningRegion($content, $height, $style);
        $this->validateRegions($region['height'], $this->footer['height'] ?? 0);
        $this->header = $region;
        return $this;
    }

    /**
     * Repeat text in the reserved footer area. Multiple strings form equal-width columns.
     * @param string|list<string> $content
     * @param array{size?: int, bold?: bool, color?: string, align?: string, spacing?: int|float, font?: string} $style
     */
    public function footer(string|array $content, float $height = 30, array $style = []): self
    {
        $region = $this->runningRegion($content, $height, $style);
        $this->validateRegions($this->header['height'] ?? 0, $region['height']);
        $this->footer = $region;
        return $this;
    }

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

    /** @param array<string, array<int, bool>> $characters */
    private function renderDecorations(int $page, int $pageCount, bool $unicode, array &$characters): string
    {
        $stream = '';
        foreach ($this->decorations as $item) {
            $kind = $item['kind'] ?? 'text';
            if ($kind === 'line') {
                $stream .= 'q ' . self::color($item['color']) . ' RG ' . self::number($item['width'])
                    . ' w ' . self::number($item['x1']) . ' ' . self::number($this->pageHeight - $item['y1'])
                    . ' m ' . self::number($item['x2']) . ' ' . self::number($this->pageHeight - $item['y2']) . " l S Q\n";
            } elseif ($kind === 'rectangle') {
                $stream .= 'q ' . self::color($item['color']) . ' rg ' . self::number($item['x']) . ' '
                    . self::number($this->pageHeight - $item['y'] - $item['height']) . ' '
                    . self::number($item['width']) . ' ' . self::number($item['height']) . " re f Q\n";
            } elseif ($kind === 'image') {
                $stream .= 'q ' . self::number($item['width']) . ' 0 0 ' . self::number($item['height']) . ' '
                    . self::number($item['x']) . ' ' . self::number($this->pageHeight - $item['y'] - $item['height'])
                    . ' cm /Im' . $item['image'] . " Do Q\n";
            } else {
                $text = str_replace(['{page}', '{pages}'], [(string) $page, (string) $pageCount], $item['text']);
                $family = $item['font'];
                if ($item['background'] !== null) {
                    $stream .= 'q ' . self::color($item['background']) . ' rg '
                        . self::number($item['x'] - $item['padding']) . ' '
                        . self::number($this->pageHeight - $item['y'] - $item['height']) . ' '
                        . self::number($item['boxWidth']) . ' ' . self::number($item['height']) . " re f Q\n";
                }
                $width = self::textWidth($text, $item['size'], $family, $item['bold'], $unicode);
                if ($width > $item['width'] + 0.00001) {
                    throw new InvalidArgumentException('PDF repeating text does not fit after page number substitution.');
                }
                $remaining = $item['width'] - $width;
                $x = $item['x'] + ($item['align'] === 'right' ? $remaining : ($item['align'] === 'center' ? $remaining / 2 : 0));
                $baseline = $this->pageHeight - $item['y'] - $item['padding'] - $item['size'];
                $stream .= 'q ' . self::color($item['color']) . ' rg BT /' . self::fontResource($family, $item['bold'])
                    . ' ' . $item['size'] . ' Tf 1 0 0 1 ' . self::number($x) . ' ' . self::number($baseline)
                    . ' Tm ' . self::pdfText($text, $unicode, $characters[$family], $family, $item['bold']) . " ET Q\n";
            }
        }
        return $stream;
    }

    /** @param list<string> $headers @param iterable<list<string|int|float|bool|null>> $rows @param array<string, mixed> $options */
    public function table(array $headers, iterable $rows, array $options = []): self
    {
        Documents::row($headers);
        if ($headers === [] || count($headers) > 10) {
            throw new InvalidArgumentException('PDF tables require 1 to 10 columns.');
        }
        foreach ($headers as $header) {
            if (!is_string($header)) {
                throw new InvalidArgumentException('Table headers must be strings.');
            }
            if ($options !== []) {
                return $this->layoutTable($headers, $rows, $options);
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
        $this->validateRegions($this->header['height'] ?? 0, $this->footer['height'] ?? 0);
        $top = $this->pageHeight - $this->topMargin - ($this->header['height'] ?? 0);
        $bottom = $this->bottomMargin + ($this->footer['height'] ?? 0);
        $y = $top;
        $unicode = false;
        $enhancedFlow = $this->customGeometry || $this->header !== null || $this->footer !== null;
        $families = ['mono' => true];
        foreach ($this->lines as $line) {
            if (isset($line['height']) || in_array($line['kind'] ?? '', ['table', 'image'], true)) {
                $enhancedFlow = true;
            }
            if (isset($line['text']) && self::needsUnicode($line['text'])) {
                $unicode = true;
            }
            if (isset($line['font'])) {
                $families[$line['font']] = true;
            } elseif (($line['kind'] ?? '') === 'table') {
                $families[$line['style']['font']] = true;
            }
        }
        foreach ([$this->header, $this->footer] as $region) {
            if ($region !== null) {
                $families[$region['style']['font']] = true;
                foreach ($region['columns'] as $column) {
                    $unicode = $unicode || self::needsUnicode($column);
                }
            }
        }
        foreach ($this->decorations as $decoration) {
            if (isset($decoration['text']) && self::needsUnicode($decoration['text'])) {
                $unicode = true;
            }
            if (isset($decoration['font'])) {
                $families[$decoration['font']] = true;
            }
        }
        $unicode = $unicode || count($families) > 1;
        $characters = ['mono' => [], 'sans' => [], 'serif' => []];
        foreach ($this->lines as $line) {
            $kind = $line['kind'] ?? 'text';
            if ($kind === 'break') {
                $pages[] = $stream;
                $stream = '';
                $y = $top;
                continue;
            }
            if ($kind === 'keep') {
                if ($line['height'] <= $top - $bottom && $y - $line['height'] < $bottom) {
                    $pages[] = $stream;
                    $stream = '';
                    $y = $top;
                }
                continue;
            }
            if ($kind === 'line') {
                $stream .= 'q ' . self::color($line['color']) . ' RG ' . self::number($line['width'])
                    . ' w ' . self::number($line['x1']) . ' ' . self::number($this->pageHeight - $line['y1'])
                    . ' m ' . self::number($line['x2']) . ' ' . self::number($this->pageHeight - $line['y2']) . " l S Q\n";
                continue;
            }
            if ($kind === 'rectangle') {
                $stream .= 'q ' . self::color($line['color']) . ' rg ' . self::number($line['x']) . ' '
                    . self::number($this->pageHeight - $line['y'] - $line['height']) . ' '
                    . self::number($line['width']) . ' ' . self::number($line['height']) . " re f Q\n";
                continue;
            }
            if ($kind === 'image') {
                $positioned = isset($line['y']);
                $height = $line['height'] + $line['spacing'];
                if (!$positioned && $height > $top - $bottom) {
                    throw new InvalidArgumentException('PDF image does not fit between the header and footer.');
                }
                if (!$positioned && $y - $height < $bottom) {
                    $pages[] = $stream;
                    $stream = '';
                    $y = $top;
                }
                $imageBottom = $positioned ? $this->pageHeight - $line['y'] - $line['height'] : $y - $line['height'];
                $stream .= 'q ' . self::number($line['width']) . ' 0 0 ' . self::number($line['height']) . ' '
                    . self::number($line['x']) . ' ' . self::number($imageBottom) . ' cm /Im' . $line['image'] . " Do Q\n";
                if (!$positioned) {
                    $y -= $height;
                }
                continue;
            }
            if ($kind === 'table') {
                $this->renderTable($line, $pages, $stream, $y, $top, $bottom, $unicode, $characters);
                continue;
            }
            $height = $line['height'] ?? $line['size'] + 5;
            $positioned = isset($line['y']);
            if (!$positioned && $height > $top - $bottom) {
                throw new InvalidArgumentException('PDF text line does not fit between the header and footer.');
            }
            if (!$positioned && $y - $height < $bottom) {
                $pages[] = $stream;
                $stream = '';
                $y = $top;
            }
            $family = $line['font'] ?? 'mono';
            $text = self::pdfText($line['text'], $unicode, $characters[$family], $family, $line['bold']);
            if (isset($line['background'])) {
                $boxTop = $positioned ? $this->pageHeight - $line['y'] : $y;
                $stream .= 'q ' . self::color($line['background']) . ' rg '
                    . self::number($line['x'] - $line['padding']) . ' ' . self::number($boxTop - $height)
                    . ' ' . self::number($line['boxWidth']) . ' ' . self::number($height) . " re f Q\n";
            }
            $baseline = $positioned ? $this->pageHeight - $line['y'] - $line['size']
                : ($enhancedFlow ? $y - $line['size'] : $y);
            $baseline -= $line['padding'] ?? 0;
            $x = $line['x'] ?? $this->leftMargin;
            if (isset($line['align']) && $line['align'] !== 'left') {
                $textWidth = self::textWidth($line['text'], $line['size'], $family, $line['bold'], $unicode);
                $remaining = max(0, $line['width'] - $textWidth);
                $x += $line['align'] === 'center' ? $remaining / 2 : $remaining;
            }
            $color = isset($line['color']) ? 'q ' . self::color($line['color']) . ' rg ' : '';
            $stream .= $color . 'BT /' . self::fontResource($family, $line['bold']) . ' ' . $line['size']
                . ' Tf 1 0 0 1 ' . self::number($x) . ' ' . self::number($baseline) . ' Tm ' . $text . ' ET'
                . ($color !== '' ? ' Q' : '') . "\n";
            if (!$positioned) {
                $y -= $height;
            }
        }
        $pages[] = $stream;
        $pageCount = count($pages);
        foreach ($pages as $index => &$content) {
            $content .= $this->renderDecorations($index + 1, $pageCount, $unicode, $characters);
            if ($this->header !== null) {
                $content .= $this->renderRegion($this->header, $this->pageHeight - $this->topMargin, $index + 1, $pageCount, $unicode, $characters);
            }
            if ($this->footer !== null) {
                $content .= $this->renderRegion($this->footer, $this->bottomMargin + $this->footer['height'], $index + 1, $pageCount, $unicode, $characters);
            }
        }
        unset($content);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $fontObjects = 5 + count($pages) * 2;
        $fonts = '/F1 3 0 R /F2 4 0 R';
        $familyOffsets = [];
        if ($unicode) {
            $fonts = '';
            foreach (array_keys($families) as $family) {
                $id = $fontObjects + count($familyOffsets) * 10;
                $familyOffsets[$family] = $id;
                $fonts .= '/' . self::fontResource($family, false) . ' ' . $id . ' 0 R /'
                    . self::fontResource($family, true) . ' ' . ($id + 5) . ' 0 R ';
            }
        }
        $nextImage = $fontObjects + ($unicode ? count($familyOffsets) * 10 + 1 : 0);
        $imageResources = '';
        foreach ($this->images as $index => $image) {
            $imageResources .= '/Im' . $index . ' ' . $nextImage . ' 0 R ';
            $nextImage += $image['alpha'] === null ? 1 : 2;
        }
        foreach ($pages as $index => $content) {
            $id = 5 + $index * 2;
            $kids[] = $id . ' 0 R';
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
                . self::number($this->pageWidth) . ' ' . self::number($this->pageHeight) . ']'
                . ' /Resources << /Font << ' . $fonts . ' >>'
                . ($imageResources === '' ? '' : ' /XObject << ' . $imageResources . '>>')
                . ' >> /Contents ' . ($id + 1) . ' 0 R >>';
            $objects[$id + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Count ' . count($pages) . ' /Kids [' . implode(' ', $kids) . '] >>';
        if ($unicode) {
            $toUnicode = $fontObjects + count($familyOffsets) * 10;
            foreach ($familyOffsets as $family => $offset) {
                foreach ([false, true] as $bold) {
                    $font = PdfFont::load($bold, $family);
                    $id = $offset + ($bold ? 5 : 0);
                    $name = ['mono' => 'DejaVuSansMono', 'sans' => 'DejaVuSans', 'serif' => 'DejaVuSerif'][$family]
                        . ($bold ? '-Bold' : '');
                    $used = $characters[$family];
                    $map = str_repeat("\0", ($used === [] ? 1 : max(array_keys($used)) + 1) * 2);
                    $widths = '';
                    foreach ($used as $code => $_) {
                        $glyph = $font->glyph($code);
                        if ($glyph === 0) {
                            throw new InvalidArgumentException(sprintf('The PDF font does not support U+%04X.', $code));
                        }
                        $map[$code * 2] = chr($glyph >> 8);
                        $map[$code * 2 + 1] = chr($glyph & 255);
                        if ($family !== 'mono') {
                            $widths .= $code . ' [' . $font->advance($code) . '] ';
                        }
                    }
                    $objects[$id] = '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name
                        . ' /Encoding /Identity-H /DescendantFonts [' . ($id + 1) . ' 0 R] /ToUnicode ' . $toUnicode . ' 0 R >>';
                    $objects[$id + 1] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name
                        . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
                        . ' /FontDescriptor ' . ($id + 2) . ' 0 R /DW 602'
                        . ($widths === '' ? '' : ' /W [' . $widths . ']')
                        . ' /CIDToGIDMap ' . ($id + 4) . ' 0 R >>';
                    $bbox = $family === 'mono' ? ($bold ? '-447 -394 732 1041' : '-559 -375 718 1029') : '-1100 -500 2200 1300';
                    $objects[$id + 2] = '<< /Type /FontDescriptor /FontName /' . $name
                        . ' /Flags ' . ($family === 'mono' ? '33' : '32') . ' /FontBBox [' . $bbox . '] /ItalicAngle 0 /Ascent 928 /Descent -236'
                        . ' /CapHeight 729 /StemV ' . ($bold ? '120' : '80') . ' /FontFile2 ' . ($id + 3) . ' 0 R >>';
                    $fontData = $font->contents;
                    $objects[$id + 3] = '<< /Length ' . (strlen($fontData) + 1) . ' /Length1 ' . strlen($fontData)
                        . " >>\nstream\n" . $fontData . "\nendstream";
                    $objects[$id + 4] = '<< /Length ' . (strlen($map) + 2) . " >>\nstream\n" . $map . "\0\nendstream";
                }
            }
            $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
                . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
                . "/CMapName /OsoniUnicode def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
                . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\nendcmap\n"
                . "CMapName currentdict /CMap defineresource pop\nend\nend\n";
            $objects[$toUnicode] = '<< /Length ' . strlen($cmap) . " >>\nstream\n" . $cmap . 'endstream';
        }
        $imageId = $fontObjects + ($unicode ? count($familyOffsets) * 10 + 1 : 0);
        foreach ($this->images as $image) {
            $objects[$imageId] = '<< /Type /XObject /Subtype /Image /Width ' . $image['width']
                . ' /Height ' . $image['height'] . ' /ColorSpace /' . $image['colors']
                . ' /BitsPerComponent 8 /Filter /' . $image['filter']
                . ($image['alpha'] === null ? '' : ' /SMask ' . ($imageId + 1) . ' 0 R')
                . ' /Length ' . strlen($image['data']) . " >>\nstream\n" . $image['data'] . "\nendstream";
            $imageId++;
            if ($image['alpha'] !== null) {
                $objects[$imageId] = '<< /Type /XObject /Subtype /Image /Width ' . $image['width']
                    . ' /Height ' . $image['height'] . ' /ColorSpace /DeviceGray /BitsPerComponent 8'
                    . ' /Filter /FlateDecode /Length ' . strlen($image['alpha']) . " >>\nstream\n"
                    . $image['alpha'] . "\nendstream";
                $imageId++;
            }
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
        if ($this->lines !== [] || $this->decorations !== []) {
            throw new \LogicException('Configure PDF page geometry before adding content.');
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array{size: int, bold: bool, color: string, align: string, spacing: float, font: string} $defaults
     * @return array{size: int, bold: bool, color: string, align: string, spacing: float, font: string}
     */
    private static function textOptions(array $options, array $defaults): array
    {
        foreach (array_keys($options) as $key) {
            if (!array_key_exists($key, $defaults)) {
                throw new InvalidArgumentException('Unknown PDF text style: ' . $key);
            }
        }
        $style = array_replace($defaults, $options);
        if (!is_int($style['size']) || $style['size'] < 1 || $style['size'] > 144 || !is_bool($style['bold'])) {
            throw new InvalidArgumentException('PDF text size must be 1 to 144 points and bold must be a boolean.');
        }
        if (!is_string($style['color'])) {
            throw new InvalidArgumentException('PDF colors must use #RRGGBB notation.');
        }
        self::color($style['color']);
        if (!in_array($style['align'], ['left', 'center', 'right'], true)) {
            throw new InvalidArgumentException('PDF text alignment must be left, center, or right.');
        }
        if (!in_array($style['font'], ['mono', 'sans', 'serif'], true)) {
            throw new InvalidArgumentException('PDF font family must be mono, sans, or serif.');
        }
        $style['spacing'] = self::coordinate($style['spacing']);
        return $style;
    }

    private static function coordinate(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0) {
            throw new InvalidArgumentException('PDF coordinates and spacing must be finite nonnegative numbers.');
        }
        return (float) $value;
    }

    private static function positive(mixed $value): float
    {
        $number = self::coordinate($value);
        if ($number === 0.0) {
            throw new InvalidArgumentException('PDF dimensions must be positive.');
        }
        return $number;
    }

    private static function color(string $color): string
    {
        if (!preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
            throw new InvalidArgumentException('PDF colors must use #RRGGBB notation.');
        }
        return implode(' ', [
            self::number(hexdec(substr($color, 1, 2)) / 255),
            self::number(hexdec(substr($color, 3, 2)) / 255),
            self::number(hexdec(substr($color, 5, 2)) / 255),
        ]);
    }

    /** @return array{width: int, height: int, data: string, filter: string, colors: string, alpha: ?string} */
    private static function readImage(string $data): array
    {
        set_error_handler(static function (): never {
            throw new InvalidArgumentException('Cannot decode the PDF image.');
        });
        try {
            $info = getimagesizefromstring($data);
            if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 4_000_000) {
                throw new InvalidArgumentException('PDF images must have valid dimensions of at most 4 million pixels.');
            }
            if ($info[2] === IMAGETYPE_JPEG) {
                $channels = $info['channels'] ?? 3;
                if (($channels !== 1 && $channels !== 3) || ($info['bits'] ?? 8) !== 8) {
                    throw new InvalidArgumentException('PDF JPEG images must be 8-bit RGB or grayscale.');
                }
                return ['width' => $info[0], 'height' => $info[1], 'data' => $data, 'filter' => 'DCTDecode',
                    'colors' => $channels === 1 ? 'DeviceGray' : 'DeviceRGB', 'alpha' => null];
            }
            if ($info[2] !== IMAGETYPE_PNG) {
                throw new InvalidArgumentException('PDF images must be JPEG or PNG.');
            }
            if (!function_exists('imagecreatefromstring') || !function_exists('gzcompress')) {
                throw new RuntimeException('PNG images in PDFs require the native gd and zlib extensions.');
            }
            $bitmap = imagecreatefromstring($data);
            if ($bitmap === false) {
                throw new InvalidArgumentException('Cannot decode the PDF PNG image.');
            }
            $rgb = '';
            $alpha = '';
            $transparent = false;
            $trueColor = imageistruecolor($bitmap);
            $palette = [];
            for ($y = 0; $y < $info[1]; $y++) {
                for ($x = 0; $x < $info[0]; $x++) {
                    $pixel = imagecolorat($bitmap, $x, $y);
                    if ($trueColor) {
                        $red = ($pixel >> 16) & 255;
                        $green = ($pixel >> 8) & 255;
                        $blue = $pixel & 255;
                        $opacity = (int) round((127 - (($pixel >> 24) & 127)) * 255 / 127);
                    } else {
                        $entry = $palette[$pixel] ??= imagecolorsforindex($bitmap, $pixel);
                        $red = $entry['red'];
                        $green = $entry['green'];
                        $blue = $entry['blue'];
                        $opacity = (int) round((127 - $entry['alpha']) * 255 / 127);
                    }
                    $rgb .= chr($red) . chr($green) . chr($blue);
                    $alpha .= chr($opacity);
                    $transparent = $transparent || $opacity !== 255;
                }
            }
            $rgb = gzcompress($rgb);
            $mask = $transparent ? gzcompress($alpha) : null;
            if ($rgb === false || $mask === false) {
                throw new RuntimeException('Cannot compress the PDF image.');
            }
            return ['width' => $info[0], 'height' => $info[1], 'data' => $rgb,
                'filter' => 'FlateDecode', 'colors' => 'DeviceRGB', 'alpha' => $mask];
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<string> $headers @param iterable<list<string|int|float|bool|null>> $rows @param array<string, mixed> $options */
    private function layoutTable(array $headers, iterable $rows, array $options): self
    {
        $allowed = ['widths', 'align', 'padding', 'headerBackground', 'headerColor', 'repeatHeader', 'showHeader', 'size', 'bold', 'color', 'spacing', 'font'];
        foreach (array_keys($options) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('Unknown PDF table option: ' . $key);
            }
        }
        $count = count($headers);
        $weights = $options['widths'] ?? array_fill(0, $count, 1);
        $align = $options['align'] ?? array_fill(0, $count, 'left');
        if (!is_array($weights) || !array_is_list($weights) || count($weights) !== $count
            || !is_array($align) || !array_is_list($align) || count($align) !== $count) {
            throw new InvalidArgumentException('PDF table widths and alignments must match the column count.');
        }
        $sum = 0.0;
        foreach ($weights as $weight) {
            $sum += self::positive($weight);
        }
        if (!is_finite($sum)) {
            throw new InvalidArgumentException('PDF table widths must have a finite total.');
        }
        foreach ($align as $value) {
            if (!in_array($value, ['left', 'center', 'right'], true)) {
                throw new InvalidArgumentException('PDF table alignment must be left, center, or right.');
            }
        }
        $padding = self::coordinate($options['padding'] ?? 4);
        $style = self::textOptions(array_intersect_key($options, array_flip(['size', 'bold', 'color', 'spacing', 'font'])), $this->textStyle);
        $headerBackground = $options['headerBackground'] ?? '#E8E8E8';
        $headerColor = $options['headerColor'] ?? $style['color'];
        if (!is_string($headerBackground) || !is_string($headerColor)) {
            throw new InvalidArgumentException('PDF table colors must use #RRGGBB notation.');
        }
        self::color($headerBackground);
        self::color($headerColor);
        $repeat = $options['repeatHeader'] ?? true;
        $showHeader = $options['showHeader'] ?? true;
        if (!is_bool($repeat) || !is_bool($showHeader)) {
            throw new InvalidArgumentException('PDF table header options must be booleans.');
        }
        $widths = [];
        foreach ($weights as $weight) {
            $width = ($this->pageWidth - $this->leftMargin - $this->rightMargin) * $weight / $sum;
            if ($width <= 2 * $padding) {
                throw new InvalidArgumentException('PDF table columns are too narrow for their text and padding.');
            }
            $widths[] = $width;
        }
        $encodedHeaders = array_map(self::encode(...), $headers);
        $encodedRows = [];
        $allText = implode(' ', $encodedHeaders);
        foreach ($rows as $row) {
            Documents::row($row);
            if (count($row) !== $count) {
                throw new InvalidArgumentException('Table rows must match the number of headers.');
            }
            $values = [];
            foreach ($row as $value) {
                $values[] = self::encode(Documents::cell($value));
            }
            $allText .= ' ' . implode(' ', $values);
            $encodedRows[] = $values;
        }
        $this->lines[] = ['kind' => 'table', 'text' => $allText, 'headers' => $encodedHeaders, 'rows' => $encodedRows,
            'widths' => $widths, 'align' => $align, 'padding' => $padding,
            'style' => $style, 'headerBackground' => $headerBackground, 'headerColor' => $headerColor,
            'repeat' => $repeat && $showHeader, 'showHeader' => $showHeader];
        return $this;
    }

    /**
     * @param array<string, mixed> $table
     * @param list<string> $pages
     * @param array<string, array<int, bool>> $characters
     */
    private function renderTable(array $table, array &$pages, string &$stream, float &$y, float $top, float $bottom, bool $unicode, array &$characters): void
    {
        $lineHeight = $table['style']['size'] + $table['style']['spacing'];
        $padding = $table['padding'];
        $wrapRow = static function (array $row, bool $bold) use ($table): array {
            $cells = [];
            foreach ($row as $index => $value) {
                $cells[] = self::wrapWidth($value, $table['widths'][$index] - 2 * $table['padding'],
                    $table['style']['size'], $table['style']['font'], $bold);
            }
            return $cells;
        };
        $header = $wrapRow($table['headers'], true);
        $headerLines = max(array_map('count', $header));
        $headerHeight = $table['showHeader'] ? $headerLines * $lineHeight + 2 * $padding : 0;
        $minimumRow = $lineHeight + 2 * $padding;
        if ($headerHeight + ($table['rows'] === [] ? 0 : $minimumRow) > $top - $bottom) {
            throw new InvalidArgumentException('PDF table header leaves insufficient space for a row.');
        }
        $startPage = function () use (&$pages, &$stream, &$y, $top): void {
            $pages[] = $stream;
            $stream = '';
            $y = $top;
        };
        $drawHeader = function () use (&$stream, &$y, $table, $header, $headerLines, $unicode, &$characters): void {
            $this->drawTableRow($stream, $y, $table, $header, 0, $headerLines, true, $unicode, $characters);
        };
        if ($y - $headerHeight - ($table['rows'] === [] ? 0 : $minimumRow) < $bottom) {
            $startPage();
        }
        if ($table['showHeader']) {
            $drawHeader();
        }
        foreach ($table['rows'] as $row) {
            $cells = $wrapRow($row, $table['style']['bold']);
            $lines = max(array_map('count', $cells));
            $rowHeight = $lines * $lineHeight + 2 * $padding;
            $freshCapacity = $top - $bottom - ($table['repeat'] ? $headerHeight : 0);
            if ($rowHeight <= $freshCapacity && $y - $rowHeight < $bottom) {
                $startPage();
                if ($table['repeat']) {
                    $drawHeader();
                }
            }
            $offset = 0;
            while ($offset < $lines) {
                $fit = (int) floor(($y - $bottom - 2 * $padding + 0.00001) / $lineHeight);
                if ($fit < 1) {
                    $startPage();
                    if ($table['repeat']) {
                        $drawHeader();
                    }
                    continue;
                }
                $take = min($fit, $lines - $offset);
                $this->drawTableRow($stream, $y, $table, $cells, $offset, $take, false, $unicode, $characters);
                $offset += $take;
                if ($offset < $lines) {
                    $startPage();
                    if ($table['repeat']) {
                        $drawHeader();
                    }
                }
            }
        }
        $y -= 5;
    }

    /** @param array<string, mixed> $table @param list<list<string>> $cells @param array<string, array<int, bool>> $characters */
    private function drawTableRow(string &$stream, float &$y, array $table, array $cells, int $offset, int $count, bool $header, bool $unicode, array &$characters): void
    {
        $style = $table['style'];
        $lineHeight = $style['size'] + $style['spacing'];
        $height = $count * $lineHeight + 2 * $table['padding'];
        if ($header) {
            $stream .= 'q ' . self::color($table['headerBackground']) . ' rg ' . self::number($this->leftMargin)
                . ' ' . self::number($y - $height) . ' '
                . self::number(array_sum($table['widths'])) . ' ' . self::number($height) . " re f Q\n";
        }
        $x = $this->leftMargin;
        foreach ($cells as $column => $lines) {
            $width = $table['widths'][$column];
            for ($index = 0; $index < $count; $index++) {
                $text = $lines[$offset + $index] ?? '';
                $remaining = max(0, $width - 2 * $table['padding']
                    - self::textWidth($text, $style['size'], $style['font'], $header || $style['bold'], $unicode));
                $align = $table['align'][$column];
                $left = $x + $table['padding'] + ($align === 'right' ? $remaining : ($align === 'center' ? $remaining / 2 : 0));
                $baseline = $y - $table['padding'] - $style['size'] - $index * $lineHeight;
                $stream .= 'q ' . self::color($header ? $table['headerColor'] : $style['color']) . ' rg BT /'
                    . self::fontResource($style['font'], $header || $style['bold']) . ' ' . $style['size'] . ' Tf 1 0 0 1 '
                    . self::number($left) . ' ' . self::number($baseline) . ' Tm '
                    . self::pdfText($text, $unicode, $characters[$style['font']], $style['font'], $header || $style['bold']) . " ET Q\n";
            }
            $x += $width;
        }
        $y -= $height;
    }

    /**
     * @param string|list<string> $content
     * @param array<string, mixed> $style
     * @return array{columns: list<string>, height: float, style: array{size: int, bold: bool, color: string, align: string, spacing: float, font: string}}
     */
    private function runningRegion(string|array $content, float $height, array $style): array
    {
        $columns = is_string($content) ? [$content] : $content;
        if (!array_is_list($columns) || $columns === [] || count($columns) > 6) {
            throw new InvalidArgumentException('PDF headers and footers require one to six text columns.');
        }
        foreach ($columns as &$column) {
            if (!is_string($column)) {
                throw new InvalidArgumentException('PDF header and footer columns must be strings.');
            }
            $column = self::encode($column);
        }
        unset($column);
        $height = self::positive($height);
        $style = self::textOptions($style, $this->textStyle);
        if ($height < $style['size'] + $style['spacing']) {
            throw new InvalidArgumentException('PDF header or footer height is too small for its text.');
        }
        return ['columns' => $columns, 'height' => $height, 'style' => $style];
    }

    private function validateRegions(float $header, float $footer): void
    {
        if ($this->topMargin + $this->bottomMargin + $header + $footer + 23 > $this->pageHeight) {
            throw new InvalidArgumentException('PDF header and footer leave insufficient space for content.');
        }
    }

    /**
     * @param array{columns: list<string>, height: float, style: array{size: int, bold: bool, color: string, align: string, spacing: float, font: string}} $region
     * @param array<string, array<int, bool>> $characters
     */
    private function renderRegion(array $region, float $top, int $page, int $pageCount, bool $unicode, array &$characters): string
    {
        $stream = '';
        $count = count($region['columns']);
        $width = ($this->pageWidth - $this->leftMargin - $this->rightMargin) / $count;
        $style = $region['style'];
        foreach ($region['columns'] as $index => $column) {
            $column = str_replace(['{page}', '{pages}'], [(string) $page, (string) $pageCount], $column);
            $lines = self::wrapWidth($column, $width, $style['size'], $style['font'], $style['bold']);
            $lineHeight = $style['size'] + $style['spacing'];
            if (count($lines) * $lineHeight > $region['height']) {
                throw new InvalidArgumentException('PDF header or footer text does not fit its reserved height.');
            }
            $align = $count === 1 ? $style['align'] : ($index === 0 ? 'left' : ($index === $count - 1 ? 'right' : 'center'));
            foreach ($lines as $row => $line) {
                $remaining = max(0, $width - self::textWidth($line, $style['size'], $style['font'], $style['bold'], $unicode));
                $x = $this->leftMargin + $index * $width
                    + ($align === 'right' ? $remaining : ($align === 'center' ? $remaining / 2 : 0));
                $baseline = $top - $row * $lineHeight - $style['size'];
                $stream .= 'q ' . self::color($style['color']) . ' rg BT /' . self::fontResource($style['font'], $style['bold'])
                    . ' ' . $style['size'] . ' Tf 1 0 0 1 ' . self::number($x) . ' ' . self::number($baseline)
                    . ' Tm ' . self::pdfText($line, $unicode, $characters[$style['font']], $style['font'], $style['bold']) . " ET Q\n";
            }
        }
        return $stream;
    }

    private function validateGeometry(float $width, float $height, float $top, float $right, float $bottom, float $left): void
    {
        foreach ([$top, $right, $bottom, $left] as $margin) {
            if (!is_finite($margin) || $margin < 0) {
                throw new InvalidArgumentException('PDF margins must be finite nonnegative numbers of points.');
            }
        }
        if ($left + $right + 10.8 > $width
            || $top + $bottom + ($this->header['height'] ?? 0) + ($this->footer['height'] ?? 0) + 23 > $height) {
            throw new InvalidArgumentException('PDF margins leave insufficient space for content.');
        }
    }

    private static function number(float $number): string
    {
        return rtrim(rtrim(sprintf('%.4F', $number), '0'), '.');
    }

    private static function fontResource(string $family, bool $bold): string
    {
        return 'F' . (match ($family) { 'mono' => 1, 'sans' => 3, 'serif' => 5 } + (int) $bold);
    }

    /** @param array<int, bool> $characters */
    private static function pdfText(string $text, bool $unicode, array &$characters, string $family = 'mono', bool $bold = false): string
    {
        if (!$unicode) {
            $encoded = iconv('UTF-8', 'Windows-1252', $text);
            if ($encoded === false) {
                throw new RuntimeException('Cannot encode PDF text.');
            }
            return '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded) . ') Tj';
        }
        $chunks = [];
        $plain = [];
        preg_match_all('/\X/u', $text, $clusters);
        foreach ($clusters[0] as $cluster) {
            $parts = [];
            $actual = '';
            $baseWidth = 0;
            preg_match_all('/./us', $cluster, $matches);
            foreach ($matches[0] as $character) {
                $encoded = iconv('UTF-8', 'UTF-16BE', $character);
                if ($encoded === false || strlen($encoded) !== 2) {
                    throw new InvalidArgumentException('PDF text contains an unsupported character.');
                }
                $code = unpack('n', $encoded)[1];
                $characters[$code] = true;
                $mark = preg_match('/^\p{M}$/u', $character) === 1;
                if ($mark) {
                    $parts[] = (string) ($family === 'mono' ? 602 : $baseWidth);
                } elseif ($family !== 'mono') {
                    $baseWidth = PdfFont::load($bold, $family)->advance($code);
                }
                $actual .= strtoupper(bin2hex($encoded));
                $parts[] = '<' . strtoupper(bin2hex($encoded)) . '>';
                if ($mark && $family !== 'mono') {
                    $parts[] = (string) (PdfFont::load($bold, $family)->advance($code) - $baseWidth);
                }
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
        return implode(' ', $chunks);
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

    private static function textWidth(string $text, int $size, string $family, bool $bold, bool $unicode = true): float
    {
        preg_match_all('/\X/u', $text, $clusters);
        if ($family === 'mono') {
            return count($clusters[0]) * $size * ($unicode ? 0.602 : 0.6);
        }
        $font = PdfFont::load($bold, $family);
        $width = 0;
        preg_match_all('/./us', $text, $characters);
        foreach ($characters[0] as $character) {
            if (!preg_match('/^\p{M}$/u', $character)) {
                $encoded = iconv('UTF-8', 'UTF-16BE', $character);
                if ($encoded === false || strlen($encoded) !== 2) {
                    throw new InvalidArgumentException('PDF text contains an unsupported character.');
                }
                $width += $font->advance(unpack('n', $encoded)[1]);
            }
        }
        return $width * $size / 1000;
    }

    /** @return list<string> */
    private static function wrapWidth(string $text, float $width, int $size, string $family, bool $bold): array
    {
        $result = [];
        foreach (explode("\n", $text) as $paragraph) {
            preg_match_all('/\X/u', $paragraph, $matches);
            $clusters = $matches[0];
            $count = count($clusters);
            if ($count === 0) {
                $result[] = '';
                continue;
            }
            $start = 0;
            while ($start < $count) {
                $end = $start;
                $used = 0.0;
                $lastSpace = null;
                while ($end < $count) {
                    $next = self::textWidth($clusters[$end], $size, $family, $bold);
                    if ($used + $next > $width + 0.00001) {
                        break;
                    }
                    $used += $next;
                    if ($clusters[$end] === ' ') {
                        $lastSpace = $end;
                    }
                    $end++;
                }
                if ($end === $start) {
                    throw new InvalidArgumentException('PDF text box is too narrow for a character.');
                }
                $break = $end < $count && $clusters[$end] !== ' ' && $lastSpace !== null && $lastSpace > $start
                    ? $lastSpace : $end;
                $result[] = implode('', array_slice($clusters, $start, $break - $start));
                $start = $break < $count && $clusters[$break] === ' ' ? $break + 1 : $break;
            }
        }
        return $result;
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
