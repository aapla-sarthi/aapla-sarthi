<?php
/**
 * Aapla Sarthi - Awareness PDF and plan helpers (Team B - Member 4)
 *
 * Pure PHP PDF 1.4 generator with JPEG image embedding.
 * Requires no external Composer packages.
 */

declare(strict_types=1);

require_once __DIR__ . '/plans.php';
require_once __DIR__ . '/paid_dates.php';

if (!function_exists('cards_ensure_dir')) {
    function cards_ensure_dir(string $dir): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        return @mkdir($dir, 0755, true) || is_dir($dir);
    }
}

if (!function_exists('cards_pdf_escape')) {
    function cards_pdf_escape(string $text): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? $text;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    }
}

if (!function_exists('cards_image_to_jpeg_data')) {
    /**
     * Convert a local image (JPG/PNG/GIF/WEBP) to raw JPEG bytes + dimensions for PDF embedding.
     *
     * @return array{data: string, width: int, height: int}|null
     */
    function cards_image_to_jpeg_data(string $filePath): ?array
    {
        if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $info = @getimagesize($filePath);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return null;
        }

        $mime = (string) ($info['mime'] ?? '');

        // Direct JPEG read (works even without GD)
        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            $raw = @file_get_contents($filePath);
            if ($raw !== false && $raw !== '') {
                return [
                    'data'   => $raw,
                    'width'  => (int) $info[0],
                    'height' => (int) $info[1],
                ];
            }
        }

        // Convert PNG/GIF/WEBP to JPEG via GD if available
        if (!extension_loaded('gd')) {
            return null;
        }

        $img = null;
        if ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $img = @imagecreatefrompng($filePath);
        } elseif ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
            $img = @imagecreatefromgif($filePath);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $img = @imagecreatefromwebp($filePath);
        }

        if (!$img) {
            return null;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        $bg = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($bg, 255, 255, 255);
        imagefilledrectangle($bg, 0, 0, $w, $h, $white);
        imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);

        ob_start();
        imagejpeg($bg, null, 90);
        $jpegData = (string) ob_get_clean();

        imagedestroy($img);
        imagedestroy($bg);

        if ($jpegData === '') {
            return null;
        }

        return [
            'data'   => $jpegData,
            'width'  => $w,
            'height' => $h,
        ];
    }
}

if (!function_exists('cards_build_single_page_pdf')) {
    /**
     * Assemble a valid single-page PDF 1.4 document with optional embedded JPEG images.
     *
     * @param float $pageW  Page width in points
     * @param float $pageH  Page height in points
     * @param string $contentStream PDF drawing commands
     * @param array<string, array{data: string, width: int, height: int}> $images Map of XObject name (e.g. Im1) => JPEG data
     */
    function cards_build_single_page_pdf(float $pageW, float $pageH, string $contentStream, array $images = []): string
    {
        $objects = [];

        // 1: Catalog, 2: Pages, 3: Page, 4: Helvetica, 5: Helvetica-Bold, 6: Content
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';

        $xObjectEntries = [];
        $nextId = 7;
        foreach ($images as $name => $img) {
            $id = $nextId++;
            $len = strlen($img['data']);
            $objects[$id] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $img['width'],
                $img['height'],
                $len,
                $img['data']
            );
            $xObjectEntries[] = sprintf('/%s %d 0 R', $name, $id);
        }

        $xObjectDict = $xObjectEntries !== [] ? ' /XObject << ' . implode(' ', $xObjectEntries) . ' >>' : '';

        $objects[3] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>%s >> /Contents 6 0 R >>',
            $pageW,
            $pageH,
            $xObjectDict
        );
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[6] = sprintf(
            "<< /Length %d >>\nstream\n%s\nendstream",
            strlen($contentStream),
            $contentStream
        );

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}

if (!function_exists('cards_pdf_wrap_text')) {
    /**
     * Word-wrap text into lines of at most $maxChars characters for PDF output.
     *
     * @return array<int, string>
     */
    function cards_pdf_wrap_text(string $text, int $maxChars = 68): array
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($clean === '') {
            return [];
        }
        $wrapped = wordwrap($clean, $maxChars, "\n", true);
        return explode("\n", $wrapped);
    }
}

if (!function_exists('cards_build_multi_page_pdf')) {
    /**
     * Assemble a valid multi-page PDF 1.4 document with per-page embedded JPEG images.
     *
     * @param array<int, array{stream: string, images?: array<string, array{data: string, width: int, height: int}>}> $pages
     */
    function cards_build_multi_page_pdf(float $pageW, float $pageH, array $pages): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        $nextId = 5;
        $pageRefs = [];

        foreach ($pages as $page) {
            $images = $page['images'] ?? [];
            $stream = (string) ($page['stream'] ?? '');

            $xObjectEntries = [];
            foreach ($images as $name => $img) {
                $imgId = $nextId++;
                $len = strlen($img['data']);
                $objects[$imgId] = sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                    $img['width'],
                    $img['height'],
                    $len,
                    $img['data']
                );
                $xObjectEntries[] = sprintf('/%s %d 0 R', $name, $imgId);
            }

            $xObjectDict = $xObjectEntries !== [] ? ' /XObject << ' . implode(' ', $xObjectEntries) . ' >>' : '';

            $contentId = $nextId++;
            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream),
                $stream
            );

            $pageId = $nextId++;
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
                $pageW,
                $pageH,
                $xObjectDict,
                $contentId
            );
            $pageRefs[] = $pageId . ' 0 R';
        }

        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $pageRefs), count($pageRefs));
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $maxId = max(array_keys($objects));

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = $maxId + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
        return $pdf;
    }
}

if (!function_exists('cards_generate_awareness_pdf')) {
    /**
     * Generate the Free Health Awareness Card PDF and return its relative path.
     *
     * @param array<string, mixed> $record Row from health_awareness_registrations
     */
    function cards_generate_awareness_pdf(array $record): ?string
    {
        $relDir = 'storage/private_docs/awareness';
        $absDir = PROJECT_ROOT . '/' . $relDir;
        if (!cards_ensure_dir($absDir)) {
            return null;
        }
        $htaccess = $absDir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }

        $surveyCode = (string) ($record['survey_code'] ?? ('AWR-' . ($record['id'] ?? '0')));
        $safeStem   = preg_replace('/[^A-Za-z0-9_-]/', '_', $surveyCode) ?: 'awareness_card';
        $fileName   = $safeStem . '_' . bin2hex(random_bytes(8)) . '.pdf';
        $relPath    = $relDir . '/' . $fileName;
        $absPath    = $absDir . '/' . $fileName;

        // Landscape ID Card size (420 x 260 pt)
        $w = 420.0;
        $h = 260.0;

        $fullName   = (string) ($record['full_name'] ?? 'Member');
        $mobile     = (string) ($record['mobile'] ?? '-');
        $category   = (string) ($record['registration_category'] ?? 'General');
        $dob        = !empty($record['date_of_birth']) ? (string) $record['date_of_birth'] : '-';
        $address    = (string) ($record['short_address'] ?? '-');
        $regDate    = !empty($record['registered_at']) ? substr((string) $record['registered_at'], 0, 10) : date('Y-m-d');

        $stream  = "0.97 0.99 0.98 rg 0 0 420 260 re f\n"; // soft mint background
        $stream .= "0.06 0.46 0.43 rg 0 202 420 58 re f\n"; // teal header
        $stream .= "0.06 0.46 0.43 RG 1.5 w 6 6 408 248 re S\n"; // border

        // Header text
        $stream .= "1 1 1 rg\n";
        $stream .= "BT /F2 15 Tf 20 232 Td (" . cards_pdf_escape('AAPLA SARTHI') . ") Tj ET\n";
        $stream .= "BT /F1 10 Tf 20 214 Td (" . cards_pdf_escape('FREE HEALTH AWARENESS DIGITAL CARD') . ") Tj ET\n";

        // Survey code badge
        $stream .= "0.90 0.97 0.95 rg 265 212 135 28 re f\n";
        $stream .= "0.06 0.46 0.43 rg\n";
        $stream .= "BT /F2 9 Tf 274 222 Td (" . cards_pdf_escape('CODE: ' . $surveyCode) . ") Tj ET\n";

        // Body fields
        $stream .= "0.10 0.14 0.20 rg\n";
        $lines = [
            ['Name:', $fullName],
            ['Mobile:', $mobile],
            ['Category:', $category],
            ['Date of Birth:', $dob],
            ['Address:', substr($address, 0, 48)],
            ['Registered On:', $regDate],
        ];

        $y = 176;
        foreach ($lines as [$label, $val]) {
            $stream .= "BT /F2 10 Tf 22 {$y} Td (" . cards_pdf_escape($label) . ") Tj ET\n";
            $stream .= "BT /F1 10 Tf 115 {$y} Td (" . cards_pdf_escape($val) . ") Tj ET\n";
            $y -= 22;
        }

        // Footer strip
        $stream .= "0.06 0.46 0.43 rg 6 6 408 24 re f\n";
        $stream .= "1 1 1 rg\n";
        $stream .= "BT /F1 8 Tf 20 15 Td (" . cards_pdf_escape('Issued by Aapla Sarthi | Free Health Awareness Initiative') . ") Tj ET\n";

        $pdfBytes = cards_build_single_page_pdf($w, $h, $stream);
        if (@file_put_contents($absPath, $pdfBytes) === false) {
            return null;
        }

        return $relPath;
    }
}

if (!function_exists('cards_resolve_card_plan_details')) {
    /**
     * Resolve the Aapla Suvidha plan array for a card record.
     *
     * @return array<string, mixed>
     */
    function cards_resolve_card_plan_details(array $card, ?PDO $pdo = null): array
    {
        $plans = cards_get_plans($pdo);

        $rawPlanKey = strtolower(trim((string) ($card['plan_key'] ?? ($card['reg_plan_key'] ?? ($card['card_plan_key'] ?? '')))));
        if ($rawPlanKey !== '' && isset($plans[$rawPlanKey])) {
            return $plans[$rawPlanKey];
        }

        $cardNo = strtoupper(trim((string) ($card['card_number'] ?? '')));
        if (str_starts_with($cardNo, 'G-RSRT-') && isset($plans['resort_gold'])) {
            return $plans['resort_gold'];
        }
        if (str_starts_with($cardNo, 'G-BTYG-') && isset($plans['beauty_gold'])) {
            return $plans['beauty_gold'];
        }

        $cardType = strtolower(trim((string) ($card['card_type'] ?? 'health')));
        if (isset($card['amount']) && is_numeric($card['amount'])) {
            $amtFormatted = number_format((float) $card['amount'], 2, '.', '');
            foreach ($plans as $plan) {
                if ($plan['card_type'] === $cardType && number_format((float) $plan['price'], 2, '.', '') === $amtFormatted) {
                    return $plan;
                }
            }
        }

        $fallbackKey = cards_resolve_plan_key($cardType, $pdo);
        return $plans[$fallbackKey];
    }
}
