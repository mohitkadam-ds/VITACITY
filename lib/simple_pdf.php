<?php

class SimplePdfDocument
{
    private static function sanitize(string $value): string
    {
        $normalized = preg_replace('/[^\x20-\x7E]/', '?', $value);
        return trim((string) $normalized);
    }

    private static function escape(string $value): string
    {
        return str_replace(
            ['\\', '(', ')'],
            ['\\\\', '\(', '\)'],
            $value
        );
    }

    private static function addText(array &$content, float $x, float $y, int $size, string $text, string $font = 'F1'): void
    {
        $safeText = self::escape(self::sanitize($text));
        $content[] = 'BT';
        $content[] = sprintf('/%s %d Tf', $font, $size);
        $content[] = sprintf('1 0 0 1 %.2f %.2f Tm', $x, $y);
        $content[] = '(' . $safeText . ') Tj';
        $content[] = 'ET';
    }

    public static function renderReceipt(array $payload): string
    {
        $width = 595;
        $height = 842;
        $margin = 40;
        $content = [];

        $title = $payload['title'] ?? 'Parking Receipt';
        $subtitle = $payload['subtitle'] ?? 'Smart Parking Platform';
        $receiptNumber = $payload['receipt_number'] ?? 'NA';
        $issuedAt = $payload['issued_at'] ?? date('Y-m-d H:i:s');
        $amount = $payload['amount'] ?? '0.00';
        $currency = $payload['currency'] ?? 'INR';
        $sections = $payload['sections'] ?? [];

        $content[] = '0.85 0.85 0.85 RG';
        $content[] = '1 w';
        $content[] = sprintf('%.2f %.2f %.2f %.2f re S', $margin, $margin, $width - ($margin * 2), $height - ($margin * 2));

        $headerHeight = 90;
        $content[] = '0.94 0.96 1.00 rg';
        $content[] = sprintf('%.2f %.2f %.2f %.2f re f', $margin, $height - $margin - $headerHeight, $width - ($margin * 2), $headerHeight);

        $content[] = '0.18 0.38 0.70 rg';
        $content[] = sprintf('%.2f %.2f %.2f %.2f re f', $margin + 12, $height - $margin - 62, 32, 32);

        self::addText($content, $margin + 52, $height - $margin - 40, 20, 'VITACITY', 'F2');
        self::addText($content, $margin + 52, $height - $margin - 62, 10, $subtitle, 'F1');
        self::addText($content, $width - $margin - 180, $height - $margin - 34, 11, 'Receipt No: ' . $receiptNumber, 'F2');
        self::addText($content, $width - $margin - 180, $height - $margin - 54, 9, 'Issued: ' . $issuedAt, 'F1');

        $cursorY = $height - $margin - $headerHeight - 24;
        $labelX = $margin + 16;
        $valueX = $margin + 220;
        $lineHeight = 16;

        foreach ($sections as $section) {
            $sectionTitle = $section['title'] ?? '';
            if ($sectionTitle !== '') {
                self::addText($content, $labelX, $cursorY, 12, strtoupper($sectionTitle), 'F2');
                $cursorY -= 14;
                $content[] = '0.75 0.75 0.75 RG';
                $content[] = sprintf('%.2f %.2f %.2f %.2f re S', $labelX, $cursorY + 6, $width - ($margin * 2) - 32, 0.5);
                $cursorY -= 8;
            }

            $items = $section['items'] ?? [];
            foreach ($items as $item) {
                $label = $item['label'] ?? '';
                $value = $item['value'] ?? '';
                self::addText($content, $labelX, $cursorY, 10, $label, 'F1');
                self::addText($content, $valueX, $cursorY, 10, $value, 'F2');
                $cursorY -= $lineHeight;
            }

            $cursorY -= 10;
        }

        $highlightY = $margin + 90;
        $content[] = '0.99 0.95 0.80 rg';
        $content[] = sprintf('%.2f %.2f %.2f %.2f re f', $margin + 16, $highlightY, $width - ($margin * 2) - 32, 42);
        self::addText($content, $margin + 26, $highlightY + 26, 12, 'Amount Paid', 'F1');
        self::addText($content, $width - $margin - 200, $highlightY + 24, 18, $currency . ' ' . $amount, 'F2');

        self::addText($content, $margin + 16, $margin + 40, 9, 'Thank you for using VITACITY Smart Parking.', 'F1');
        self::addText($content, $margin + 16, $margin + 26, 8, 'For support: support@vitacity.local | +91 00000 00000', 'F1');

        $stream = implode("\n", $content);

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$width} {$height}] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>\nendobj\n",
            "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
            "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
            "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $object) {
            $offsets[] = strlen($pdf);
            $pdf .= $object;
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i < count($offsets); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

        return $pdf;
    }

    public static function render(array $lines, string $title = 'Document'): string
    {
        $content = [];
        $currentY = 800;
        $lineHeight = 16;

        $content[] = 'BT';
        $content[] = '/F1 18 Tf';
        $content[] = sprintf('50 %d Td', $currentY);
        $content[] = '(' . self::escape(self::sanitize($title)) . ') Tj';

        $currentY -= 28;
        $content[] = '/F1 11 Tf';

        foreach ($lines as $line) {
            $safeLine = self::escape(self::sanitize((string) $line));
            $content[] = sprintf('0 -%d Td', $lineHeight);
            $content[] = '(' . $safeLine . ') Tj';
        }

        $content[] = 'ET';
        $stream = implode("\n", $content);

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>\nendobj\n",
            "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
            "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $object) {
            $offsets[] = strlen($pdf);
            $pdf .= $object;
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i < count($offsets); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

        return $pdf;
    }
}
