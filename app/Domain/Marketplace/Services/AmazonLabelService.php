<?php

declare(strict_types=1);

namespace App\Domain\Marketplace\Services;

use App\Support\Barcode\Code128;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Amazon's product stickers as a PDF at the size of the label stock:
 * 50 × 25 mm, two side by side on each 100 × 25 mm row of the roll.
 *
 * One sticker does the work of two: Amazon's code (FNSKU) as a Code 128
 * barcode with "New" beside it, and under it the product's name with its
 * size, the MRP and the manufacturing and expiry months. Several products
 * print in one file, one after another, as a shipment needs them.
 */
class AmazonLabelService
{
    /** The most labels in one file. */
    public const int MOST = 2000;

    /** The most products in one file. */
    public const int LINES = 40;

    /**
     * @param  list<array{code: string, name: string, mrp: string|float|int, made: ?CarbonImmutable, expiry: ?CarbonImmutable, copies: int}>  $lines
     */
    public function pdf(array $lines): Document
    {
        if ($lines === []) {
            throw new InvalidArgumentException('Add at least one product to print.');
        }

        if (count($lines) > self::LINES) {
            throw new InvalidArgumentException('Print at most '.self::LINES.' products in one file.');
        }

        $labels = [];
        $total = 0;

        foreach ($lines as $line) {
            $name = trim($line['name']);
            $code = trim($line['code']);

            if ($line['copies'] < 1) {
                throw new InvalidArgumentException("Say how many labels to print for {$name}.");
            }

            if ($line['made'] !== null && $line['expiry'] !== null && $line['expiry']->lessThanOrEqualTo($line['made'])) {
                throw new InvalidArgumentException("The expiry date of {$name} must be after its manufacturing date.");
            }

            $total += $line['copies'];

            if ($total > self::MOST) {
                throw new InvalidArgumentException('Print at most '.self::MOST.' labels in one file.');
            }

            $labels[] = [
                'code' => $code,
                'name' => $name,
                // Drawn as boxes in the PDF itself: sharp at any printer's resolution.
                'bars' => Code128::bars($code, 45.0),
                'mrp' => self::money($line['mrp']),
                'made' => self::month($line['made']),
                'expiry' => self::month($line['expiry']),
                'copies' => $line['copies'],
            ];
        }

        // Each label in turn, by the index of its product: two to a row.
        $order = [];

        foreach ($labels as $i => $label) {
            array_push($order, ...array_fill(0, $label['copies'], $i));
        }

        $points = fn (float $mm): float => $mm * 72 / 25.4;

        return Pdf::loadView('pdf.amazon-labels', ['labels' => $labels, 'rows' => array_chunk($order, 2)])
            ->setPaper([0, 0, $points(100), $points(25)], 'portrait');
    }

    /**
     * How many stickers of each code Amazon's own label file holds, in the
     * order the file first shows them. Amazon's codes are ten characters:
     * X0… for a product labelled by the seller, B0… for one sold under its
     * listing number.
     *
     * @return array<string, int>
     */
    public function count(string $pdf): array
    {
        try {
            $text = (new Parser)->parseContent($pdf)->getText();
        } catch (Throwable) {
            throw new InvalidArgumentException('This file could not be read. Upload the label PDF exactly as Amazon gave it.');
        }

        preg_match_all('/(?<![A-Z0-9])[XB]0[A-Z0-9]{8}(?![A-Z0-9])/', $text, $found);

        if ($found[0] === []) {
            throw new InvalidArgumentException('No Amazon codes were found in this file. Upload the product label PDF Amazon gives for a shipment.');
        }

        return array_count_values($found[0]);
    }

    public static function money(string|float|int $mrp): string
    {
        return rtrim(rtrim(number_format((float) $mrp, 2, '.', ''), '0'), '.');
    }

    private static function month(?CarbonImmutable $date): string
    {
        return $date === null ? '—' : strtoupper($date->format('M Y'));
    }
}
