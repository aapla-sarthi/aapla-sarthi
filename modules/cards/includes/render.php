<?php
declare(strict_types=1);

// Only trusted templates and escaped values enter the worker. Never pass tokens on the command line.
function cards_render(string $mode, string $input): string
{
    $prefix = match ($mode) { 'pdf' => '%PDF-', 'qr' => '<svg' };
    $env = [];
    foreach (['PATH','SYSTEMROOT','USERPROFILE','HOME','LOCALAPPDATA','APPDATA','TEMP','TMP','PLAYWRIGHT_BROWSERS_PATH'] as $key) {
        if (getenv($key) !== false) {
            $env[$key] = getenv($key);
        }
    }
    $proc = proc_open(['python', '-B', __DIR__.'/render.py', $mode],
        [['pipe','rb'], ['pipe','wb'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null','a']],
        $pipes, __DIR__, $env, ['bypass_shell'=>true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Renderer unavailable');
    }
    $written = fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $data = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || $written !== strlen($input) || !$data || !str_starts_with($data, $prefix)) {
        throw new RuntimeException('Document rendering failed');
    }
    return $data;
}

function cards_verification_url(string $token): string
{
    $base = rtrim((string)env_value('APP_URL'), '/');
    $parts = parse_url($base);
    if (!$token || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
        || !filter_var($base, FILTER_VALIDATE_URL) || !(($parts['scheme'] ?? '') === 'https'
        || ($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost','127.0.0.1','[::1]'], true)))) {
        throw new RuntimeException('Missing token or trusted APP_URL');
    }
    return $base.'/modules/cards/verify.php?token='.rawurlencode($token);
}

function cards_inline_image(string $path): string
{
    $mime = getimagesize($path)['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
        throw new RuntimeException('Invalid image');
    }
    return 'data:'.$mime.';base64,'.base64_encode(file_get_contents($path));
}

function cards_download_pdf(string $html, string $name): void
{
    try {
        $bytes = cards_render('pdf', $html);
    } catch (Throwable $e) {
        http_response_code(503);
        exit('PDF rendering unavailable. Please use the print option or try again later.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^a-zA-Z0-9_-]/', '_', $name).'.pdf"');
    echo $bytes;
    exit;
}
