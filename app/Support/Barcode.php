<?php

namespace App\Support;

use Picqer\Barcode\Renderers\PngRenderer;
use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

/**
 * Code 128 barcodes (picqer). SVG for the browser; PNG data-URI for dompdf (BUG-042).
 */
final class Barcode
{
    /**
     * Inline SVG for the web boarding pass / print page.
     */
    public static function svg(string $value, int $width = 320, int $height = 60): string
    {
        $barcode = (new TypeCode128)->getBarcode($value);

        return (new SvgRenderer)->render($barcode, $width, $height);
    }

    /**
     * Black-on-white PNG as a data URI for PDF views (dompdf does not render Picqer SVG bars).
     */
    public static function pngDataUri(string $value, int $width = 302, int $height = 60): string
    {
        $barcode = (new TypeCode128)->getBarcode($value);
        $png = (new PngRenderer)
            ->useGd()
            ->setForegroundColor([0, 0, 0])
            ->setBackgroundColor([255, 255, 255])
            ->render($barcode, $width, $height);

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
