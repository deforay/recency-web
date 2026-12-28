<?php

namespace Application\Service;

use Mpdf\Barcode;
use Mpdf\Barcode\BarcodeException;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;

/** Prints PDFs with mPDF. The PDF templates build the HTML. */
class PdfService
{
    /** Page number and page count, for a header or footer. */
    public const PAGE_OF_PAGES = '{PAGENO}/{nbpg}';

    /**
     * No ligatures: the font joins "fi" into one glyph, and a value copied from
     * the PDF then no longer matches.
     */
    private const BASE_CSS = 'body, div, p, span, table, thead, tbody, tr, td, th, h1, b, strong'
        . ' { font-feature-settings: "liga" 0, "clig" 0; }';

    /**
     * An A4 document. $orientation is P or L. $marginTop is the least space
     * above the body, in mm. A taller header pushes the body down.
     */
    public static function create(string $orientation, string $title, string $header, string $footer, int $marginTop): Mpdf
    {
        $tempDir = dirname(WEB_ROOT) . '/data/cache/mpdf';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => $orientation,
            'default_font' => 'dejavusanscondensed',
            'default_font_size' => 9,
            'tempDir' => $tempDir,
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => $marginTop,
            'setAutoTopMargin' => 'stretch',
            'margin_bottom' => 20,
            'margin_header' => 8,
            'margin_footer' => 8,
        ]);
        $pdf->SetCreator('HIV Recency Testing');
        $pdf->SetTitle($title);
        // CSS first: mPDF measures the header when it is set.
        $pdf->WriteHTML(self::BASE_CSS, HTMLParserMode::HEADER_CSS);
        $pdf->SetHTMLHeader($header);
        $pdf->SetHTMLFooter($footer);
        return $pdf;
    }

    /**
     * A stored value as text for the PDF. A value cannot add a tag, such as an
     * image that mPDF then downloads. An invisible character keeps mPDF from
     * replacing its own markers, such as {PAGENO}, inside a value.
     */
    public static function text(mixed $value): string
    {
        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace('{', "{\u{2060}", $text);
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** An <img> of a local image file, or '' when there is no such file. */
    public static function logo(string $folder, ?string $file, int $widthMm): string
    {
        $path = $folder . DIRECTORY_SEPARATOR . basename((string) $file);
        return trim((string) $file) !== '' && is_file($path)
            ? '<img src="' . htmlspecialchars($path, ENT_QUOTES) . '" style="width:' . $widthMm . 'mm;">'
            : '';
    }

    /**
     * An <img> of the Code 39 barcode of $code. Returns '' when Code 39 cannot
     * hold the text. It has capital letters only.
     */
    public static function barcode(?string $code, float $widthMm, float $heightMm): string
    {
        $code = strtoupper((string) $code);
        // mPDF works out the check character before it looks for unknown ones.
        if (preg_match('~^[0-9A-Z. $/+%-]+$~D', $code) !== 1) {
            return '';
        }
        try {
            $bars = (new Barcode())->getBarcodeArray($code, 'C39');
        } catch (BarcodeException) {
            return '';
        }
        $height = $bars['maxw'] * $heightMm / $widthMm;
        $path = '';
        $x = 0;
        foreach ($bars['bcode'] as ['t' => $dark, 'w' => $width]) {
            if ($dark) {
                $path .= "M{$x} 0h{$width}v{$height}h-{$width}z";
            }
            $x += $width;
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $bars['maxw'] . ' ' . $height . '">'
            . '<path d="' . $path . '" fill="#000"/></svg>';
        return '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" style="width:' . $widthMm
            . 'mm;height:' . $heightMm . 'mm;">';
    }
}
