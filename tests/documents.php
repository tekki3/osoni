<?php
declare(strict_types=1);

use Osoni\Documents\DocumentFile;
use Osoni\Documents\Documents;
use Osoni\Request;
use Osoni\Router;

/** @return array<string, DOMDocument> */
function documentParts(DocumentFile $file): array
{
    global $temp;
    $path = $temp . '/package-' . bin2hex(random_bytes(6)) . '.' . $file->extension;
    $file->save($path);
    $zip = new ZipArchive();
    same(true, $zip->open($path, ZipArchive::CHECKCONS));
    try {
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $xml = $zip->getFromIndex($index);
            check(is_string($name) && is_string($xml));
            check(!str_contains($xml, '<!DOCTYPE') && !str_contains($xml, '<!ENTITY'));
            $document = new DOMDocument();
            check($document->loadXML($xml, LIBXML_NONET));
            $parts[$name] = $document;
        }
        return $parts;
    } finally {
        $zip->close();
        unlink($path);
    }
}

test('JSON document export preserves data types, Unicode, and explicit encoding failures', static function (): void {
    $data = ['name' => 'Café 日本語', 'active' => true, 'price' => 1.0, 'empty' => null, 'rows' => [1, 2]];
    $file = Documents::json($data);
    same('json', $file->extension);
    same('application/json', $file->mimeType);
    same($data, json_decode($file->contents, true, 512, JSON_THROW_ON_ERROR));
    check(str_contains($file->contents, '日本語'));
    same("null\n", Documents::json(null)->contents);
    raises(static fn () => Documents::json(["\xff"]), JsonException::class);
    raises(static fn () => Documents::json(INF), JsonException::class);
    $cycle = [];
    $cycle['self'] = &$cycle;
    raises(static fn () => Documents::json($cycle), JsonException::class);
});

test('CSV export round trips delimiters, quotes, backslashes, newlines, and scalar cells', static function (): void {
    $rows = [['name', 'notes', 'number', 'active', 'empty'], ['Café 日本語', "a,\"b\"\\c\nline", -2.5, true, null]];
    foreach ([',', ';', "\t", '|'] as $delimiter) {
        $file = Documents::csv((static function () use ($rows): Generator { yield from $rows; })(), $delimiter);
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $file->contents);
            rewind($stream);
            same($rows[0], fgetcsv($stream, null, $delimiter, '"', ''));
            same(['Café 日本語', "a,\"b\"\\c\nline", '-2.5', 'true', ''], fgetcsv($stream, null, $delimiter, '"', ''));
            same(false, fgetcsv($stream, null, $delimiter, '"', ''));
            check(str_ends_with($file->contents, "\r\n"));
        } finally {
            fclose($stream);
        }
    }
    same('', Documents::csv([])->contents);
    raises(static fn () => Documents::csv([['x']], ':'), InvalidArgumentException::class);
});

test('CSV formula protection covers formulas after whitespace and can be disabled explicitly', static function (): void {
    $row = ['=1+1', '+cmd', '-2', '@SUM(A1)', " \t=1", "\tvalue", "\rvalue", "\nvalue", 'normal', -2];
    $protected = Documents::csv([$row])->contents;
    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, $protected);
        rewind($stream);
        $actual = fgetcsv($stream, null, ',', '"', '');
        foreach (array_slice($row, 0, 8) as $index => $value) {
            same("'" . $value, $actual[$index]);
        }
        same('normal', $actual[8]);
        same('-2', $actual[9]);
    } finally {
        fclose($stream);
    }
    same("=1+1\r\n", Documents::csv([['=1+1']], protectFormulas: false)->contents);
});

test('XML export provides escaped nested elements and item lists without DTDs or attributes', static function (): void {
    $file = Documents::xml([
        'name' => "Café 日本語 <&> \"'\r\n",
        'rows' => [['active' => true, 'count' => 2], ['active' => false, 'count' => null]],
    ], 'report');
    $xml = new DOMDocument();
    check($xml->loadXML($file->contents, LIBXML_NONET));
    same('report', $xml->documentElement->nodeName);
    same("Café 日本語 <&> \"'\r\n", $xml->getElementsByTagName('name')->item(0)->textContent);
    same(2, $xml->getElementsByTagName('item')->length);
    same('true', $xml->getElementsByTagName('active')->item(0)->textContent);
    same('', $xml->getElementsByTagName('count')->item(1)->textContent);
    check(!str_contains($file->contents, '<!DOCTYPE'));
    foreach (['bad name', 'ns:name', '1root', 'xmlRoot', '<node>'] as $name) {
        raises(static fn () => Documents::xml([], $name), InvalidArgumentException::class);
        raises(static fn () => Documents::xml([$name => 'value']), InvalidArgumentException::class);
    }
    $deep = [];
    for ($index = 0; $index < 66; $index++) {
        $deep = ['nested' => $deep];
    }
    raises(static fn () => Documents::xml($deep), InvalidArgumentException::class);
});

test('Document exporters reject invalid UTF-8, illegal XML characters, and unsupported cell values', static function (): void {
    foreach (["\xff", "\0", "\x01", "\u{FFFE}", new stdClass(), ['nested'], INF, NAN] as $value) {
        raises(static fn () => Documents::csv([[$value]]), InvalidArgumentException::class);
        if (!is_array($value)) {
            raises(static fn () => Documents::xml(['value' => $value]), InvalidArgumentException::class);
        }
        raises(static fn () => Documents::excel()->sheet('Data', [[$value]]), InvalidArgumentException::class);
        raises(static fn () => Documents::word()->table(['Value'], [[$value]]), InvalidArgumentException::class);
        raises(static fn () => Documents::pdf()->table(['Value'], [[$value]]), InvalidArgumentException::class);
    }
    foreach ([['named' => 'value'], 'not a row'] as $row) {
        raises(static fn () => Documents::csv([$row]), InvalidArgumentException::class);
        raises(static fn () => Documents::excel()->sheet('Data', [$row]), InvalidArgumentException::class);
    }
});

test('Excel packages contain valid relationships, multiple worksheets, typed cells, and safe literal text', static function (): void {
    $file = Documents::excel()
        ->sheet('People & sales', [
            ['Name', 'Total', 'Active', 'Empty', 'Literal'],
            ['Café 日本語', 12.5, true, null, '=HYPERLINK("https://example.test")'],
            ['_x0041_', -1, false, '', "a\rb\nc"],
        ])
        ->sheet('Other', [[0, 1.0]])
        ->build();
    same('xlsx', $file->extension);
    same('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $file->mimeType);
    check(str_starts_with($file->contents, "PK\x03\x04"));
    $parts = documentParts($file);
    same(6, count($parts));
    $workbook = $parts['xl/workbook.xml'];
    $sheets = $workbook->getElementsByTagName('sheet');
    same(2, $sheets->length);
    same('People & sales', $sheets->item(0)->getAttribute('name'));
    same('rId2', $sheets->item(1)->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id'));
    $relations = $parts['xl/_rels/workbook.xml.rels']->getElementsByTagName('Relationship');
    same('worksheets/sheet2.xml', $relations->item(1)->getAttribute('Target'));
    $types = $parts['[Content_Types].xml']->getElementsByTagName('Override');
    same(3, $types->length);
    same('xl/workbook.xml', $parts['_rels/.rels']->getElementsByTagName('Relationship')->item(0)->getAttribute('Target'));
    $xpath = new DOMXPath($parts['xl/worksheets/sheet1.xml']);
    $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    same('Café 日本語', $xpath->evaluate('string(//s:c[@r="A2"]/s:is/s:t)'));
    same('n', $xpath->evaluate('string(//s:c[@r="B2"]/@t)'));
    same('12.5', $xpath->evaluate('string(//s:c[@r="B2"]/s:v)'));
    same('b', $xpath->evaluate('string(//s:c[@r="C2"]/@t)'));
    same('1', $xpath->evaluate('string(//s:c[@r="C2"]/s:v)'));
    same(0, $xpath->query('//s:c[@r="D2"]/*')->length);
    same('=HYPERLINK("https://example.test")', $xpath->evaluate('string(//s:c[@r="E2"]/s:is/s:t)'));
    same('_x005F_x0041_', $xpath->evaluate('string(//s:c[@r="A3"]/s:is/s:t)'));
    same("a\rb\nc", $xpath->evaluate('string(//s:c[@r="E3"]/s:is/s:t)'));
    same(0, $xpath->query('//s:f')->length);
});

test('Excel validates names, dimensions, text lengths, column references, and failed sheet additions', static function (): void {
    raises(static fn () => Documents::excel()->build(), LogicException::class);
    foreach (['', str_repeat('a', 32), 'Bad/Name', 'Bad\\Name', 'Bad:Name', 'Bad[Name]', 'Bad*Name', 'Bad?Name', "'Bad", "Bad'", str_repeat('😀', 16)] as $name) {
        raises(static fn () => Documents::excel()->sheet($name, []), InvalidArgumentException::class);
    }
    $book = Documents::excel()->sheet('Éxport', []);
    raises(static fn () => $book->sheet('éXPORT', []), InvalidArgumentException::class);
    raises(static fn () => $book->sheet('Invalid', [[new stdClass()]]), InvalidArgumentException::class);
    $book->sheet('Invalid', [['now valid']]);
    raises(static fn () => Documents::excel()->sheet('Data', [[str_repeat('x', 32768)]]), InvalidArgumentException::class);
    raises(static fn () => Documents::excel()->sheet('Data', [[str_repeat('😀', 16384)]]), InvalidArgumentException::class);
    raises(static fn () => Documents::excel()->sheet('Data', [array_fill(0, 16385, 0)]), InvalidArgumentException::class);
    $row = array_fill(0, 16384, null);
    $row[25] = 'Z';
    $row[26] = 'AA';
    $row[16383] = 'XFD';
    $parts = documentParts(Documents::excel()->sheet('Data', [$row])->build());
    $xpath = new DOMXPath($parts['xl/worksheets/sheet1.xml']);
    $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach (['Z', 'AA', 'XFD'] as $column) {
        same($column, $xpath->evaluate('string(//s:c[@r="' . $column . '1"]/s:is/s:t)'));
    }
    same(2, documentParts($book->build())['xl/workbook.xml']->getElementsByTagName('sheet')->length);
});

test('Word packages preserve Unicode, headings, paragraphs, tabs, line breaks, and tables', static function (): void {
    $file = Documents::word()->heading('Quarterly <report>', 1)->heading('Details', 3)
        ->paragraph("Café 日本語 & <text>\r\nNext\tcolumn")
        ->table(['Name', 'Amount'], [['Ada', 12.5], ['Lin', null]])->build();
    same('docx', $file->extension);
    same('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $file->mimeType);
    $parts = documentParts($file);
    same(3, count($parts));
    same('word/document.xml', $parts['_rels/.rels']->getElementsByTagName('Relationship')->item(0)->getAttribute('Target'));
    same('/word/document.xml', $parts['[Content_Types].xml']->getElementsByTagName('Override')->item(0)->getAttribute('PartName'));
    $xml = $parts['word/document.xml'];
    $namespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xpath = new DOMXPath($xml);
    $xpath->registerNamespace('w', $namespace);
    same('Quarterly <report>', $xpath->evaluate('string(/w:document/w:body/w:p[1]/w:r/w:t)'));
    same('2', $xpath->evaluate('string(/w:document/w:body/w:p[2]/w:pPr/w:outlineLvl/@w:val)'));
    same('Café 日本語 & <text>', $xpath->evaluate('string(/w:document/w:body/w:p[3]/w:r[1]/w:t)'));
    same(1, $xpath->query('//w:br')->length);
    same(1, $xpath->query('//w:tab')->length);
    same(3, $xpath->query('//w:tbl/w:tr')->length);
    same(1, $xpath->query('//w:tblHeader')->length);
    same('12.5', $xpath->evaluate('string(//w:tbl/w:tr[2]/w:tc[2]/w:p/w:r/w:t)'));
    documentParts(Documents::word()->build());
    raises(static fn () => Documents::word()->heading('Bad', 0), InvalidArgumentException::class);
    raises(static fn () => Documents::word()->heading('Bad', 7), InvalidArgumentException::class);
    raises(static fn () => Documents::word()->table([], []), InvalidArgumentException::class);
    raises(static fn () => Documents::word()->table(['One'], [['a', 'b']]), InvalidArgumentException::class);
});

test('PDF export has correct xref offsets, stream lengths, pagination, escaping, and font encodings', static function (): void {
    $document = Documents::pdf()->heading('Report (2026)')->paragraph("Café € \\ <text>\r\nNext\tcolumn")
        ->table(['Name', 'Amount'], [['Ada', 12.5], ['Lin', null]]);
    for ($index = 0; $index < 100; $index++) {
        $document->paragraph('Row ' . $index . ' ' . str_repeat('long ', 30));
    }
    $file = $document->build();
    same('pdf', $file->extension);
    same('application/pdf', $file->mimeType);
    check(str_starts_with($file->contents, '%PDF-1.4'));
    check(str_ends_with($file->contents, "%%EOF\n"));
    check(str_contains($file->contents, 'Report \\(2026\\)'));
    check(str_contains($file->contents, "Caf\xe9 \x80 \\\\ <text>"));
    preg_match('/\/Type \/Pages \/Count (\d+)/', $file->contents, $pages);
    check((int) $pages[1] > 1);
    preg_match('/startxref\n(\d+)\n%%EOF/', $file->contents, $start);
    $xref = substr($file->contents, (int) $start[1]);
    check(str_starts_with($xref, "xref\n"));
    preg_match('/xref\n0 (\d+)\n/', $xref, $size);
    $entries = explode("\n", $xref);
    for ($id = 1; $id < (int) $size[1]; $id++) {
        $offset = (int) substr($entries[$id + 2], 0, 10);
        check(str_starts_with(substr($file->contents, $offset), $id . " 0 obj\n"));
    }
    preg_match_all('/\/Length (\d+) >>\nstream\n/', $file->contents, $streams, PREG_OFFSET_CAPTURE);
    foreach ($streams[0] as $index => [$match, $offset]) {
        $end = $offset + strlen($match) + (int) $streams[1][$index][0];
        check(str_starts_with(substr($file->contents, $end), 'endstream'));
    }
    same($file->contents, $document->build()->contents);
    check(str_contains(Documents::pdf()->build()->contents, '/Count 1'));
    raises(static fn () => Documents::pdf()->paragraph('日本語'), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->paragraph("\x7f"), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->heading('Bad', 4), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->table([], []), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->table(['One'], [['a', 'b']]), InvalidArgumentException::class);
});

test('PDF A4 orientation and margins control wrapping and pagination', static function (): void {
    $pdf = Documents::pdf()->page('landscape')->margins(30, 50, 40, 60);
    for ($index = 0; $index < 50; $index++) {
        $pdf->paragraph('Row ' . $index);
    }
    $contents = $pdf->build()->contents;
    check(str_contains($contents, '/MediaBox [0 0 841.89 595.28]'));
    preg_match_all('/ 1 0 0 1 ([\d.]+) ([\d.]+) Tm/', $contents, $positions, PREG_SET_ORDER);
    check(count($positions) > 50);
    same(554.28, (float) $positions[0][2]);
    foreach ($positions as $position) {
        same(60.0, (float) $position[1]);
        check((float) $position[2] <= 565.28 && (float) $position[2] >= 40);
    }
    preg_match('/\/Type \/Pages \/Count (\d+)/', $contents, $pages);
    check((int) $pages[1] > 1);
    $narrow = Documents::pdf()->margins(42, 250, 42, 250)->paragraph(str_repeat('x', 30))->build()->contents;
    check(substr_count($narrow, ' Tj ET') >= 3);
    raises(static fn () => Documents::pdf()->page('square'), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->margins(0, INF, 0, 0), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->margins(500, 0, 400, 0), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->paragraph('text')->page('landscape'), LogicException::class);
    raises(static fn () => Documents::pdf()->margins(0, 290, 0, 290)->table(['a', 'b'], []), InvalidArgumentException::class);
});

test('PDF positioned text, colors, shapes, and explicit page breaks retain vector content', static function (): void {
    $pdf = Documents::pdf()->style(['size' => 12, 'color' => '#FF0000', 'bold' => true])
        ->text('Hi', ['x' => 40, 'y' => 50, 'width' => 100, 'align' => 'right'])
        ->line(40, 70, 200, 70, '#0000FF', 2)
        ->rectangle(40, 80, 40, 20, '#00FF00')
        ->text('Pad', ['x' => 40, 'y' => 100, 'width' => 100, 'size' => 10, 'spacing' => 2,
            'padding' => 3, 'background' => '#EEEEEE'])
        ->pageBreak()->text('Continued')->build()->contents;
    check(str_contains($pdf, '1 0 0 rg BT /F2 12 Tf 1 0 0 1 125.6 779.89 Tm (Hi)'));
    check(str_contains($pdf, '0 0 1 RG 2 w 40 771.89 m 200 771.89 l S'));
    check(str_contains($pdf, '0 1 0 rg 40 741.89 40 20 re f'));
    check(str_contains($pdf, '0.9333 0.9333 0.9333 rg 40 723.89 100 18 re f'));
    check(str_contains($pdf, '1 0 0 1 43 728.89 Tm (Pad)'));
    check(str_contains($pdf, '/Type /Pages /Count 2'));
    raises(static fn () => Documents::pdf()->style(['color' => 'red']), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->text('x', ['align' => 'justify']), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->text('x', ['x' => 590, 'width' => 20]), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->rectangle(0, 0, 0, 10, '#000000'), InvalidArgumentException::class);
});

test('PDF proportional font families use their real widths and remain searchable with legacy content', static function (): void {
    $pdf = Documents::pdf()->style(['font' => 'sans', 'size' => 10])
        ->text('Wi', ['x' => 20, 'y' => 30, 'width' => 100, 'align' => 'right'])
        ->text('iiiiii WWWWWW', ['width' => 40])
        ->text("Ελληνικά α\u{0301}", ['font' => 'serif', 'bold' => true])
        ->paragraph('Legacy content')->build()->contents;
    check(str_contains($pdf, '/BaseFont /DejaVuSans'));
    check(str_contains($pdf, '/BaseFont /DejaVuSerif-Bold'));
    check(str_contains($pdf, '/FontFile2'));
    check(str_contains($pdf, '/ToUnicode'));
    $font = Osoni\Documents\PdfFont::load(false, 'sans');
    $expectedX = 120 - ($font->advance(ord('W')) + $font->advance(ord('i'))) / 100;
    $expectedX = rtrim(rtrim(sprintf('%.4F', $expectedX), '0'), '.');
    check(str_contains($pdf, '/F3 10 Tf 1 0 0 1 ' . $expectedX . ' 801.89 Tm'));
    check(str_contains($pdf, '/F6 10 Tf'));
    check(str_contains($pdf, '/ActualText <FEFF03B10301>'));
    check(substr_count($pdf, '/F3 10 Tf') >= 3);
    preg_match('/\/F6 10 Tf 1 0 0 1 [\d.]+ ([\d.]+) Tm/', $pdf, $serif);
    preg_match('/\/F1 11 Tf 1 0 0 1 [\d.]+ ([\d.]+) Tm/', $pdf, $legacy);
    check((float) $serif[1] - (float) $legacy[1] >= 15);
    raises(static fn () => Documents::pdf()->style(['font' => 'unknown']), InvalidArgumentException::class);
});

test('PDF embeds aspect-preserving PNG images alongside Unicode fonts', static function (): void {
    $path = dirname(__DIR__) . '/public/assets/images/osoni-logo.png';
    if (!function_exists('imagecreatefromstring') || !function_exists('gzcompress')) {
        raises(static fn () => Documents::pdf()->image($path), RuntimeException::class);
        return;
    }
    $info = getimagesize($path);
    $pdf = Documents::pdf()->footer('Page {page}', 20)
        ->image($path, ['x' => 20, 'y' => 30, 'width' => 100, 'height' => 40])
        ->text('Καλημέρα')->table(['A'], [['B']], ['size' => 10])->build()->contents;
    check(str_contains($pdf, '/Subtype /Image'));
    check(str_contains($pdf, '/Subtype /Type0'));
    $scale = min(100 / $info[0], 40 / $info[1]);
    $expectedWidth = rtrim(rtrim(sprintf('%.4F', $info[0] * $scale), '0'), '.');
    $expectedHeight = rtrim(rtrim(sprintf('%.4F', $info[1] * $scale), '0'), '.');
    check(str_contains($pdf, 'q ' . $expectedWidth . ' 0 0 ' . $expectedHeight . ' '));
    preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $start);
    $xref = substr($pdf, (int) $start[1]);
    preg_match('/xref\n0 (\d+)\n/', $xref, $size);
    $entries = explode("\n", $xref);
    for ($id = 1; $id < (int) $size[1]; $id++) {
        $offset = (int) substr($entries[$id + 2], 0, 10);
        check(str_starts_with(substr($pdf, $offset), $id . " 0 obj\n"));
    }
    raises(static fn () => Documents::pdf()->image('not-a-file.png'), InvalidArgumentException::class);
});

test('PDF embeds JPEG and preserves PNG transparency', static function (): void {
    if (!function_exists('imagecreatefromstring') || !function_exists('gzcompress')) {
        return;
    }
    $png = tempnam(sys_get_temp_dir(), 'osoni-png-');
    $jpeg = tempnam(sys_get_temp_dir(), 'osoni-jpeg-');
    check(is_string($png) && is_string($jpeg));
    try {
        $image = imagecreatetruecolor(2, 1);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 127));
        imagesetpixel($image, 1, 0, imagecolorallocatealpha($image, 0, 255, 0, 0));
        check(imagepng($image, $png));
        check(imagejpeg($image, $jpeg));
        $pdf = Documents::pdf()->image($png, ['width' => 80])->image($jpeg, ['width' => 40])->build()->contents;
        check(str_contains($pdf, '/SMask '));
        preg_match('/\/SMask (\d+) 0 R/', $pdf, $mask);
        preg_match('/\n' . $mask[1] . ' 0 obj\n.*?stream\n(.*?)\nendstream/s', $pdf, $stream);
        same("\x00\xFF", gzuncompress($stream[1]));
        check(str_contains($pdf, '/Filter /DCTDecode'));
        check(str_contains($pdf, 'q 80 0 0 40 '));
        check(str_contains($pdf, 'q 40 0 0 20 '));
    } finally {
        unlink($png);
        unlink($jpeg);
    }
});

test('PDF styled tables repeat headers and keep flowing content above running footers', static function (): void {
    $rows = [];
    for ($index = 0; $index < 80; $index++) {
        $rows[] = ['Item ' . $index, str_repeat('wrapped words ', $index === 5 ? 500 : 5), (string) $index];
    }
    $pdf = Documents::pdf()->margins(30, 40, 30, 40)
        ->header(['Organization', 'Report'], 24, ['size' => 9, 'spacing' => 2])
        ->table(['Item', 'Details', 'Total'], $rows, [
            'widths' => [1, 4, 1], 'align' => ['left', 'left', 'right'], 'size' => 10,
            'padding' => 3, 'spacing' => 2, 'headerBackground' => '#123456', 'headerColor' => '#FFFFFF',
        ])
        ->footer(['Left', 'Middle', 'Page {page} of {pages}'], 24, ['size' => 9, 'spacing' => 2])
        ->build()->contents;
    preg_match('/\/Type \/Pages \/Count (\d+)/', $pdf, $match);
    $count = (int) $match[1];
    check($count > 2);
    same($count, substr_count($pdf, '(Item) Tj'));
    same($count, substr_count($pdf, '(Organization) Tj'));
    for ($page = 1; $page <= $count; $page++) {
        check(str_contains($pdf, '(Page ' . $page . ' of ' . $count . ') Tj'));
    }
    preg_match_all('/ 1 0 0 1 [\d.]+ ([\d.]+) Tm \((?:Item \d+|wrapped)/', $pdf, $positions);
    check(count($positions[1]) > 80);
    foreach ($positions[1] as $position) {
        check((float) $position >= 54);
    }
    raises(static fn () => Documents::pdf()->table(['A', 'B'], [['x', 'y']], ['widths' => [1]]), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->footer('too tall', 2), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->footer(str_repeat('x', 500), 20)->build(), InvalidArgumentException::class);
});

test('PDF table rows move intact to the next page when they fit there', static function (): void {
    $pdf = Documents::pdf()->margins(30, 40, 30, 40)->footer('Footer', 20);
    for ($index = 0; $index < 44; $index++) {
        $pdf->text('Filler', ['size' => 11, 'spacing' => 5]);
    }
    $contents = $pdf->table(['Header'], [["Line A\nLine B\nLine C"]], [
        'size' => 10, 'spacing' => 2, 'padding' => 3,
    ])->build()->contents;
    preg_match_all('/\/Type \/Page \/Parent 2 0 R.*?\/Contents (\d+) 0 R/', $contents, $refs);
    same(2, count($refs[1]));
    foreach ($refs[1] as $index => $id) {
        preg_match('/\n' . $id . ' 0 obj\n<< \/Length \d+ >>\nstream\n(.*?)endstream/s', $contents, $stream);
        same(1, substr_count($stream[1], '(Header)'));
        foreach (['Line A', 'Line B', 'Line C'] as $line) {
            same($index, substr_count($stream[1], '(' . $line . ')'));
        }
    }
});

test('PDF columns flow across pages and text blocks can be kept together', static function (): void {
    $pdf = Documents::pdf()->margins(30, 40, 30, 40)
        ->footer('Page {page}', 20, ['size' => 9, 'spacing' => 2]);
    for ($index = 0; $index < 45; $index++) {
        $pdf->text('Filler', ['size' => 11, 'spacing' => 5]);
    }
    $pdf->text("Total A\nTotal B\nTotal C", ['keepTogether' => true])
        ->columns([str_repeat('alpha ', 1000), "Right block\nSecond line"], [
            'widths' => [3, 1], 'align' => ['left', 'right'], 'size' => 10, 'padding' => 2,
        ]);
    $contents = $pdf->build()->contents;
    preg_match('/\/Type \/Pages \/Count (\d+)/', $contents, $pages);
    check((int) $pages[1] > 2);
    preg_match_all('/\/Type \/Page \/Parent 2 0 R.*?\/Contents (\d+) 0 R/', $contents, $refs);
    $pageStreams = [];
    foreach ($refs[1] as $id) {
        preg_match('/\n' . $id . ' 0 obj\n<< \/Length \d+ >>\nstream\n(.*?)endstream/s', $contents, $match);
        $pageStreams[] = $match[1];
    }
    check(!str_contains($pageStreams[0], '(Total A)'));
    check(str_contains($pageStreams[1], '(Total A)'));
    check(str_contains($pageStreams[1], '(Total B)'));
    check(str_contains($pageStreams[1], '(Total C)'));
    check(str_contains($contents, '(Right block)'));
    raises(static fn () => Documents::pdf()->columns(['a', new stdClass()]), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->text('x', ['y' => 10, 'keepTogether' => true]), InvalidArgumentException::class);
});

test('PDF repeats positioned decorations on every page without moving body text', static function (): void {
    $pdf = Documents::pdf()->header('Header', 40)->footer('Footer {page}', 20)
        ->repeatOnPages(static function (Osoni\Documents\PdfDocument $page): void {
            $page->line(42, 60, 200, 60, '#123456')
                ->rectangle(0, 830, 595, 10, '#123456')
                ->text('Σ {page} / {pages}', ['x' => 42, 'y' => 42, 'width' => 150, 'size' => 9]);
        });
    for ($index = 0; $index < 80; $index++) {
        $pdf->text('Body line');
    }
    $contents = $pdf->build()->contents;
    same($contents, $pdf->build()->contents);
    preg_match('/\/Type \/Pages \/Count (\d+)/', $contents, $pages);
    $count = (int) $pages[1];
    check($count > 1);
    same($count, substr_count($contents, ' 595 10 re f'));
    raises(static fn () => Documents::pdf()->repeatOnPages(static fn ($page) => $page->text('Not positioned')), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->repeatOnPages(static fn ($page) => $page->pageBreak()), InvalidArgumentException::class);
    if (function_exists('imagecreatefromstring') && function_exists('gzcompress')) {
        $logo = dirname(__DIR__) . '/public/assets/images/osoni-logo.png';
        $withLogo = Documents::pdf()->repeatOnPages(static fn ($page) => $page->image($logo, ['x' => 42, 'y' => 10, 'width' => 20]))
            ->text('First')->pageBreak()->text('Second')->build()->contents;
        same(2, substr_count($withLogo, '/Im0 Do'));
    }
});

test('PDF embeds searchable Greek and Cyrillic text in headings, paragraphs, and wrapped tables', static function (): void {
    $document = Documents::pdf()
        ->heading('Έκθεση Привет')
        ->paragraph("Café € Ελληνικά Русский Україна α\u{0301}")
        ->table(['Όνομα', 'Имя'], [[str_repeat('α', 45), 'Жуков']]);
    for ($index = 0; $index < 60; $index++) {
        $document->paragraph('Σειρά ' . $index);
    }
    $pdf = $document->build()->contents;
    same($pdf, $document->build()->contents);
    check(str_contains($pdf, '/Subtype /Type0'));
    check(str_contains($pdf, '/FontFile2'));
    check(str_contains($pdf, '/ToUnicode'));
    preg_match('/\/Type \/Pages \/Count (\d+)/', $pdf, $pages);
    check((int) $pages[1] > 1);
    preg_match_all('/ Tm (.*?) ET/', $pdf, $lines);
    $decoded = [];
    foreach ($lines[1] as $line) {
        preg_match_all('/<([0-9A-F]{4})>/', $line, $codes);
        $decoded[] = iconv('UTF-16BE', 'UTF-8', hex2bin(implode('', $codes[1])));
    }
    check(in_array('Έκθεση Привет', $decoded, true));
    check(in_array("Café € Ελληνικά Русский Україна α\u{0301}", $decoded, true));
    check(str_contains(implode("\n", $decoded), str_repeat('α', 41)));
    check(str_contains(implode("\n", $decoded), 'Жуков'));
    check(str_contains($pdf, '602 <0301>'));
    preg_match_all('/\/CIDToGIDMap (\d+) 0 R/', $pdf, $maps);
    same(2, count($maps[1]));
    foreach ($maps[1] as $id) {
        $start = strpos($pdf, $id . " 0 obj\n<< /Length ");
        check($start !== false);
        $stream = strpos($pdf, "stream\n", $start) + strlen("stream\n");
        foreach ([0x0388, 0x0416, 0x0301] as $code) {
            check(substr($pdf, $stream + $code * 2, 2) !== "\0\0");
        }
    }
    preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $start);
    $xref = substr($pdf, (int) $start[1]);
    preg_match('/xref\n0 (\d+)\n/', $xref, $size);
    $entries = explode("\n", $xref);
    for ($id = 1; $id < (int) $size[1]; $id++) {
        $offset = (int) substr($entries[$id + 2], 0, 10);
        check(str_starts_with(substr($pdf, $offset), $id . " 0 obj\n"));
    }
    preg_match_all('/\/Length (\d+)(?: \/Length1 \d+)? >>\nstream\n/', $pdf, $streams, PREG_OFFSET_CAPTURE);
    foreach ($streams[0] as $index => [$match, $offset]) {
        $end = $offset + strlen($match) + (int) $streams[1][$index][0];
        check(str_starts_with(substr($pdf, $end), 'endstream'));
    }
    raises(static fn () => Documents::pdf()->paragraph("\u{052F}"), InvalidArgumentException::class);
    raises(static fn () => Documents::pdf()->paragraph("\u{0301}"), InvalidArgumentException::class);
});

test('Document files save exclusively with private permissions and reject unsafe local paths', static function () use ($temp): void {
    $file = Documents::json(['name' => 'Ada']);
    $path = $temp . '/private report.json';
    $file->save($path);
    same($file->contents, file_get_contents($path));
    if (PHP_OS_FAMILY !== 'Windows') {
        same(0600, fileperms($path) & 0777);
    }
    raises(static fn () => $file->save($path), RuntimeException::class);
    same($file->contents, file_get_contents($path));
    $file->save(str_replace('/', '\\', $temp . '/backslash report.json'));
    same($file->contents, file_get_contents($temp . '/backslash report.json'));
    foreach (['', "bad\0.json", 'php://memory', 'https://example.test/out.json', 'C:relative.json', $temp . '/CON.json', $temp . '/bad?.json', $temp . '/bad.'] as $invalid) {
        raises(static fn () => $file->save($invalid), InvalidArgumentException::class);
    }
    raises(static fn () => new DocumentFile('', "text/plain\r\nX-Bad: 1", 'txt'), InvalidArgumentException::class);
    raises(static fn () => new DocumentFile('', 'text/plain', 'txt"'), InvalidArgumentException::class);
});

test('Document downloads use safe attachment headers, correct byte lengths, and ordinary web routes', static function (): void {
    $files = [
        Documents::json(['name' => 'Ada']),
        Documents::csv([['name'], ['Ada']]),
        Documents::xml(['name' => 'Ada']),
        Documents::pdf()->paragraph('Ada')->build(),
        Documents::excel()->sheet('Names', [['Ada']])->build(),
        Documents::word()->paragraph('Ada')->build(),
    ];
    foreach ($files as $file) {
        $response = $file->download('Café "' . $file->extension . '".' . $file->extension);
        same($file->contents, $response->body);
        same($file->mimeType, $response->headers['Content-Type']);
        same((string) strlen($file->contents), $response->headers['Content-Length']);
        check(str_contains($response->headers['Content-Disposition'], "filename*=UTF-8''Caf%C3%A9%20%22"));
        same('no-store', $response->headers['Cache-Control']);
        $router = new Router();
        $router->get('/report', static fn () => $response);
        same($response, $router->dispatch(new Request('GET', '/report')));
        same($response, $router->dispatch(new Request('HEAD', '/report')));
        foreach (['', '../report', 'folder/report', 'folder\\report', "bad\r\nX-Bad: 1", "\xff", '.', '..'] as $invalid) {
            raises(static fn () => $file->download($invalid), InvalidArgumentException::class);
        }
    }
});

function documentHttp(string $base): void
{
    test('HTTP document downloads deliver all six file formats and omit bodies for HEAD', static function () use ($base): void {
        foreach (['json', 'csv', 'xml', 'pdf', 'xlsx', 'docx'] as $extension) {
            $response = http($base, '/__documents/' . $extension);
            same(200, $response['status']);
            $headers = implode("\n", $response['headers']);
            check(str_contains($headers, 'Content-Disposition: attachment;'));
            check(str_contains($headers, 'Content-Length: ' . strlen($response['body'])));
            check(str_contains($headers, 'X-Content-Type-Options: nosniff'));
            check(str_contains($headers, 'Cache-Control: no-store'));
            check(str_contains($headers, "filename*=UTF-8''report." . $extension));
            $head = http($base, '/__documents/' . $extension, 'HEAD');
            same(200, $head['status']);
            same('', $head['body']);
            match ($extension) {
                'json' => same(['name' => 'Ada'], json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)),
                'csv' => same("name\r\nAda\r\n", $response['body']),
                'xml' => check(str_contains($response['body'], '<name>Ada</name>')),
                'pdf' => check(str_starts_with($response['body'], '%PDF-1.4')),
                default => check(str_starts_with($response['body'], "PK\x03\x04")),
            };
        }
    });
}
