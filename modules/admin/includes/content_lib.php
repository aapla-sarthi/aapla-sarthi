<?php
/**
 * Shared helpers for website content managed by the admin:
 * banners, advertisements, gallery, announcements, FAQs, videos, social media links, tie-up logos.
 */

/**
 * Validates and stores an uploaded image under assets/uploads/<subdir>/.
 * Returns the path relative to the project root, or throws RuntimeException
 * with a user-facing message.
 */
function store_uploaded_image(array $file, string $subdir, int $maxMb = 2): string
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed. Please try again.');
    }
    if ($file['size'] > $maxMb * 1024 * 1024) {
        throw new RuntimeException("Image must be {$maxMb} MB or smaller.");
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException('Image must be a JPG, PNG or WEBP file.');
    }
    $relDir = 'assets/uploads/' . $subdir;
    $absDir = PROJECT_ROOT . '/' . $relDir;
    if (!is_dir($absDir) && !mkdir($absDir, 0755, true)) {
        throw new RuntimeException('Could not create the upload folder.');
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "{$absDir}/{$name}")) {
        throw new RuntimeException('Could not save the image.');
    }
    return "{$relDir}/{$name}";
}

/** Deletes an uploaded file, but only if it really is inside assets/uploads/. */
function delete_uploaded_file(?string $relPath): void
{
    if (!$relPath || !str_starts_with($relPath, 'assets/uploads/')) {
        return;
    }
    $base = realpath(PROJECT_ROOT . '/assets/uploads');
    $file = realpath(PROJECT_ROOT . '/' . $relPath);
    if ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) {
        @unlink($file);
    }
}

/** URL for an uploaded file, as seen from modules/admin/ pages. */
function upload_url(?string $relPath): ?string
{
    return $relPath ? '../../' . $relPath : null;
}

/**
 * Destination link check: a full http(s) address, or a path inside the
 * site such as /modules/cards/ (no javascript:, data: or //host links).
 */
function valid_link(string $url): bool
{
    if ($url === '') {
        return true;
    }
    if (preg_match('#^https?://#i', $url)) {
        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }
    return (bool) preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%?=&\#+]*$#', $url);
}

/** External https link (social media pages must open the real site directly). */
function valid_https_url(string $url): bool
{
    return str_starts_with(strtolower($url), 'https://') && (bool) filter_var($url, FILTER_VALIDATE_URL);
}

/** A YouTube video link, or an https link to an .mp4 file. */
function valid_video_url(string $url): bool
{
    if (!valid_https_url($url)) {
        return false;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === 'youtu.be') {
        return (bool) preg_match('#^/[\w-]{11}$#', (string) parse_url($url, PHP_URL_PATH));
    }
    if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return (is_string($q['v'] ?? null) && preg_match('/^[\w-]{11}$/', $q['v']))
            || preg_match('#^/(shorts|embed|live)/[\w-]{11}/?$#', (string) parse_url($url, PHP_URL_PATH));
    }
    return str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.mp4');
}

/** Converts date inputs (Y-m-d) to DATETIME values: start of day / end of day. */
function date_input_to_datetime(string $date, bool $endOfDay): ?string
{
    if ($date === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d) {
        throw new RuntimeException('Dates are not valid.');
    }
    return $d->format('Y-m-d') . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
}

function datetime_to_date_input(?string $dt): string
{
    return $dt ? substr($dt, 0, 10) : '';
}

/**
 * Whether a banner / advertisement is showing on the website right now.
 * Returns [badgeKey, label].
 */
function schedule_status(array $row): array
{
    $now = date('Y-m-d H:i:s');
    if (!(int) $row['is_active']) {
        return ['hidden', 'Inactive'];
    }
    if ($row['start_date'] && $row['start_date'] > $now) {
        return ['pending', 'Scheduled'];
    }
    if ($row['end_date'] && $row['end_date'] < $now) {
        return ['expired', 'Expired'];
    }
    return ['live', 'Live'];
}

function schedule_text(array $row): string
{
    $f = fn($d) => $d ? date('d M Y', strtotime($d)) : null;
    $start = $f($row['start_date']);
    $end = $f($row['end_date']);
    if (!$start && !$end) {
        return 'Always';
    }
    return ($start ?? 'Now') . ' to ' . ($end ?? 'no end date');
}
