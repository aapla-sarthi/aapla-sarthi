<?php
/**
 * Aapla Sarthi - Digital Card PDF & QR Code Helper (Team B - Member 4)
 *
 * Pure PHP PDF 1.4 generator with JPEG image embedding (member photo + QR code).
 * Requires no external Composer packages.
 */

declare(strict_types=1);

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

if (!function_exists('cards_generate_qr_image')) {
    /**
     * Generate and save a QR code PNG for a verification URL/token.
     * Uses qrserver API when online, with an offline GD deterministic matrix fallback.
     *
     * @return ?string Relative path from PROJECT_ROOT (e.g. assets/uploads/cards/qr/H-123.png)
     */
    function cards_generate_qr_image(string $qrPayload, string $safeFileStem): ?string
    {
        $relDir = 'assets/uploads/cards/qr';
        $absDir = PROJECT_ROOT . '/' . $relDir;
        if (!cards_ensure_dir($absDir)) {
            return null;
        }

        $fileName = $safeFileStem . '.png';
        $relPath  = $relDir . '/' . $fileName;
        $absPath  = $absDir . '/' . $fileName;

        // 1. Try fetching a standard scannable QR PNG
        $apiUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=240x240&margin=6&data=' . rawurlencode($qrPayload);
        $pngData = null;

        if (function_exists('curl_init')) {
            $ch = curl_init($apiUrl);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 5,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_FOLLOWLOCATION => true,
                ]);
                $resp = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if (is_string($resp) && $code === 200 && str_starts_with($resp, "\x89PNG")) {
                    $pngData = $resp;
                }
            }
        } elseif (ini_get('allow_url_fopen')) {
            $ctx = stream_context_create(['http' => ['timeout' => 4]]);
            $resp = @file_get_contents($apiUrl, false, $ctx);
            if (is_string($resp) && str_starts_with($resp, "\x89PNG")) {
                $pngData = $resp;
            }
        }

        if ($pngData !== null && @file_put_contents($absPath, $pngData) !== false) {
            return $relPath;
        }

        // 2. Offline fallback: generate a deterministic 21x21 verification matrix PNG via GD
        if (extension_loaded('gd') && function_exists('imagepng')) {
            $modules = 21;
            $scale   = 10;
            $pad     = 10;
            $size    = ($modules * $scale) + ($pad * 2);

            $im    = imagecreatetruecolor($size, $size);
            $white = imagecolorallocate($im, 255, 255, 255);
            $black = imagecolorallocate($im, 15, 23, 42);
            imagefilledrectangle($im, 0, 0, $size, $size, $white);

            $hash = hash('sha256', $qrPayload, true);
            $bits = '';
            for ($i = 0; $i < strlen($hash); $i++) {
                $bits .= str_pad(decbin(ord($hash[$i])), 8, '0', STR_PAD_LEFT);
            }

            $drawFinder = static function ($img, int $ox, int $oy, int $sc, int $pd, int $blk, int $wht): void {
                for ($r = 0; $r < 7; $r++) {
                    for ($c = 0; $c < 7; $c++) {
                        $isBorder = ($r === 0 || $r === 6 || $c === 0 || $c === 6);
                        $isCenter = ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4);
                        $col = ($isBorder || $isCenter) ? $blk : $wht;
                        $x1 = $pd + ($ox + $c) * $sc;
                        $y1 = $pd + ($oy + $r) * $sc;
                        imagefilledrectangle($img, $x1, $y1, $x1 + $sc - 1, $y1 + $sc - 1, $col);
                    }
                }
            };

            $bitIdx = 0;
            for ($r = 0; $r < $modules; $r++) {
                for ($c = 0; $c < $modules; $c++) {
                    $inFinder = ($r < 7 && $c < 7) || ($r < 7 && $c >= $modules - 7) || ($r >= $modules - 7 && $c < 7);
                    if ($inFinder) {
                        continue;
                    }
                    if ($bits[$bitIdx % strlen($bits)] === '1') {
                        $x1 = $pad + $c * $scale;
                        $y1 = $pad + $r * $scale;
                        imagefilledrectangle($im, $x1, $y1, $x1 + $scale - 1, $y1 + $scale - 1, $black);
                    }
                    $bitIdx++;
                }
            }

            $drawFinder($im, 0, 0, $scale, $pad, $black, $white);
            $drawFinder($im, $modules - 7, 0, $scale, $pad, $black, $white);
            $drawFinder($im, 0, $modules - 7, $scale, $pad, $black, $white);

            $ok = @imagepng($im, $absPath);
            imagedestroy($im);
            if ($ok) {
                return $relPath;
            }
        }

        return null;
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

if (!function_exists('cards_generate_awareness_pdf')) {
    /**
     * Generate the Free Health Awareness Card PDF and return its relative path.
     *
     * @param array<string, mixed> $record Row from health_awareness_registrations
     */
    function cards_generate_awareness_pdf(array $record): ?string
    {
        $relDir = 'assets/uploads/cards/awareness';
        $absDir = PROJECT_ROOT . '/' . $relDir;
        if (!cards_ensure_dir($absDir)) {
            return null;
        }

        $surveyCode = (string) ($record['survey_code'] ?? ('AWR-' . ($record['id'] ?? '0')));
        $safeStem   = preg_replace('/[^A-Za-z0-9_-]/', '_', $surveyCode) ?: 'awareness_card';
        $relPath    = $relDir . '/' . $safeStem . '.pdf';
        $absPath    = $absDir . '/' . $safeStem . '.pdf';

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

if (!function_exists('cards_generate_paid_card_pdf')) {
    /**
     * Generate the Paid Health / Gold Digital Card PDF with member photo and QR code.
     *
     * @param array<string, mixed> $card Combined member_cards + members row
     * @return array{pdf_path: ?string, qr_code_path: ?string}
     */
    function cards_generate_paid_card_pdf(array $card): array
    {
        $relDir = 'assets/uploads/cards/paid';
        $absDir = PROJECT_ROOT . '/' . $relDir;
        if (!cards_ensure_dir($absDir)) {
            return ['pdf_path' => null, 'qr_code_path' => null];
        }

        $cardNumber = (string) ($card['card_number'] ?? ('CARD-' . ($card['id'] ?? '0')));
        $safeStem   = preg_replace('/[^A-Za-z0-9_-]/', '_', $cardNumber) ?: 'digital_card';
        $cardType   = strtolower((string) ($card['card_type'] ?? 'health'));
        $isGold     = ($cardType === 'gold');

        // 1. Generate QR Code linked to verification_token
        $token      = (string) ($card['verification_token'] ?? '');
        $appUrl     = rtrim((string) app_config('url', ''), '/');
        $verifyLink = $appUrl !== ''
            ? $appUrl . '/modules/cards/verify.php?token=' . rawurlencode($token)
            : 'VERIFY:' . $token;

        $qrRelPath = cards_generate_qr_image($verifyLink, $safeStem);

        // 2. Prepare embedded images (Photo + QR)
        $images = [];

        $photoRel = ltrim((string) ($card['photograph_path'] ?? ''), '/');
        if ($photoRel !== '') {
            $photoAbs = PROJECT_ROOT . '/' . $photoRel;
            $photoJpg = cards_image_to_jpeg_data($photoAbs);
            if ($photoJpg !== null) {
                $images['ImPhoto'] = $photoJpg;
            }
        }

        if ($qrRelPath !== null) {
            $qrJpg = cards_image_to_jpeg_data(PROJECT_ROOT . '/' . $qrRelPath);
            if ($qrJpg !== null) {
                $images['ImQr'] = $qrJpg;
            }
        }

        // 3. Build PDF layout (440 x 275 pt)
        $w = 440.0;
        $h = 275.0;

        // Theme colors: Gold vs Health (Blue)
        $headerRgb = $isGold ? '0.72 0.52 0.04' : '0.07 0.32 0.62';
        $bgRgb     = $isGold ? '1.00 0.98 0.92' : '0.95 0.98 1.00';
        $titleText = $isGold ? 'GOLD PRIVILEGE DIGITAL CARD' : 'HEALTH CARE DIGITAL CARD';

        $stream  = "{$bgRgb} rg 0 0 440 275 re f\n";
        $stream .= "{$headerRgb} rg 0 215 440 60 re f\n";
        $stream .= "{$headerRgb} RG 1.8 w 6 6 428 263 re S\n";

        // Header Text
        $stream .= "1 1 1 rg\n";
        $stream .= "BT /F2 16 Tf 20 247 Td (" . cards_pdf_escape('AAPLA SARTHI') . ") Tj ET\n";
        $stream .= "BT /F1 10 Tf 20 228 Td (" . cards_pdf_escape($titleText) . ") Tj ET\n";
        $stream .= "BT /F2 11 Tf 290 240 Td (" . cards_pdf_escape($cardNumber) . ") Tj ET\n";

        // Member Photo Box (Left)
        $stream .= "0.85 0.88 0.92 RG 1 w 20 112 78 90 re S\n";
        if (isset($images['ImPhoto'])) {
            $stream .= "q 76 0 0 88 21 113 cm /ImPhoto Do Q\n";
        } else {
            $stream .= "0.45 0.50 0.56 rg BT /F1 8 Tf 38 154 Td (NO PHOTO) Tj ET\n";
        }

        // Member Details (Center)
        $stream .= "0.10 0.14 0.20 rg\n";
        $fullName   = (string) ($card['full_name'] ?? '-');
        $memberCode = (string) ($card['member_code'] ?? '-');
        $mobile     = (string) ($card['mobile'] ?? '-');
        $validFrom  = !empty($card['activation_date']) ? substr((string) $card['activation_date'], 0, 10) : '-';
        $validThru  = !empty($card['expiry_date']) ? (string) $card['expiry_date'] : '-';

        $fields = [
            ['Member Name:', substr($fullName, 0, 28)],
            ['Member Code:', $memberCode],
            ['Card Number:', $cardNumber],
            ['Mobile:', $mobile],
            ['Active From:', $validFrom],
            ['Valid Thru:', $validThru],
        ];

        $y = 190;
        foreach ($fields as [$lbl, $val]) {
            $stream .= "BT /F2 9 Tf 112 {$y} Td (" . cards_pdf_escape($lbl) . ") Tj ET\n";
            $stream .= "BT /F1 9 Tf 186 {$y} Td (" . cards_pdf_escape($val) . ") Tj ET\n";
            $y -= 18;
        }

        // QR Code Box (Right)
        $stream .= "0.85 0.88 0.92 RG 1 w 332 108 88 88 re S\n";
        if (isset($images['ImQr'])) {
            $stream .= "q 84 0 0 84 334 110 cm /ImQr Do Q\n";
        }
        $stream .= "0.30 0.35 0.40 rg BT /F1 7 Tf 342 96 Td (SCAN TO VERIFY) Tj ET\n";

        // Status & Footer Strip
        $stream .= "{$headerRgb} rg 6 6 428 24 re f\n";
        $stream .= "1 1 1 rg\n";
        $stream .= "BT /F1 8 Tf 20 15 Td (" . cards_pdf_escape('Status: ACTIVE | Token: ' . substr($token, 0, 16) . '...') . ") Tj ET\n";

        $pdfRelPath = $relDir . '/' . $safeStem . '.pdf';
        $pdfAbsPath = $absDir . '/' . $safeStem . '.pdf';

        $pdfBytes = cards_build_single_page_pdf($w, $h, $stream, $images);
        if (@file_put_contents($pdfAbsPath, $pdfBytes) === false) {
            return ['pdf_path' => null, 'qr_code_path' => $qrRelPath];
        }

        return [
            'pdf_path'     => $pdfRelPath,
            'qr_code_path' => $qrRelPath,
        ];
    }
}
