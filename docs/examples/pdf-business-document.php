<?php
declare(strict_types=1);

use Osoni\Documents\Documents;
use Osoni\Documents\PdfDocument;

require dirname(__DIR__, 2) . '/bootstrap.php';

$file = Documents::pdf()
    ->page('portrait')
    ->margins(36, 42, 36, 42)
    ->style(['font' => 'sans', 'size' => 10, 'color' => '#263445', 'spacing' => 4])
    ->header('NORTHSTAR STUDIO', 104, ['size' => 10, 'bold' => true, 'color' => '#245E80'])
    ->footer(['Northstar Studio', 'Example document', 'Page {page} of {pages}'], 30, ['size' => 9, 'color' => '#536574'])
    ->repeatOnPages(static function (PdfDocument $page): void {
        $page->rectangle(0, 826, 595.28, 15, '#245E80')
            ->text('SERVICE SUMMARY', ['x' => 42, 'y' => 61, 'width' => 340, 'size' => 22, 'bold' => true, 'color' => '#17364A'])
            ->image(dirname(__DIR__, 2) . '/public/assets/images/osoni-logo.png', ['x' => 442, 'y' => 48, 'width' => 110, 'height' => 55])
            ->line(42, 126, 553, 126, '#245E80', 2);
    })
    ->columns([
        "PREPARED FOR\nExample Organization\n100 Sample Street\nSpringfield",
        "DOCUMENT NO.  S-2026-001\nISSUED  30 NOV 2026\nREFERENCE  Sample project",
    ], ['widths' => [3, 2], 'align' => ['left', 'right'], 'padding' => 0, 'size' => 10])
    ->text('Project overview', ['size' => 14, 'bold' => true, 'color' => '#17364A', 'spacing' => 8])
    ->text('A sample summary of professional services and materials. All names and amounts are fictional.', ['spacing' => 12])
    ->table(['Description', 'Units', 'Amount'], [
        ['Planning and discovery', 4, '480.00'],
        ['Design and documentation', 8, '960.00'],
        ['Review and delivery', 3, '360.00'],
    ], [
        'widths' => [6, 1, 2],
        'align' => ['left', 'right', 'right'],
        'size' => 10,
        'padding' => 6,
        'spacing' => 4,
        'headerBackground' => '#245E80',
        'headerColor' => '#FFFFFF',
    ])
    ->text("Subtotal:  1,800.00\nAdjustment:      0.00\nTOTAL:     1,800.00", [
        'align' => 'right', 'bold' => true, 'keepTogether' => true, 'spacing' => 5,
    ])
    ->text('Thank you for reviewing this example.', ['spacing' => 8])
    ->build();

fwrite(STDOUT, $file->contents);
