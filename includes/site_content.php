<?php
/**
 * Admin-managed website content (Team A, reads Team G's tables)
 *
 *   as_get_banners()       → homepage banner slides   (Admin → Banners,      table `banners`)
 *   as_get_social_links()  → social media icons        (Admin → Social Media, table `social_links`)
 *
 * Both return [] when the database is not reachable or Admin has added nothing yet,
 * so the page can fall back to its built-in defaults. Only active rows inside their
 * start/end dates are returned, in Admin's display order.
 */

require_once __DIR__ . '/ad_slider.php';   // as_db(), as_e()

if (!function_exists('as_content_link')) {
    /**
     * Turns a link saved by Admin into one the page can use:
     * full http(s) address → as is; site path like /modules/cards/ → relative to the project root.
     * Anything else (javascript:, data:, //host) → ''.
     */
    function as_content_link(?string $url, string $basePath): string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }
        // A page of this website, written with or without the leading slash
        // (e.g. /modules/cards/index.php or modules/cards/index.php).
        if (preg_match('#^/?(?!/)[A-Za-z0-9][A-Za-z0-9/_\-.~%?=&\#+]*$#', $url)) {
            return $basePath . ltrim($url, '/');
        }
        return '';
    }
}

if (!function_exists('as_upload_path')) {
    /** Only files Admin uploaded under assets/uploads/ are shown. */
    function as_upload_path(?string $path, string $basePath): string
    {
        $p = ltrim(str_replace('\\', '/', (string) $path), '/');
        if ($p === '' || str_contains($p, '..') || !str_starts_with($p, 'assets/uploads/')) {
            return '';
        }
        return $basePath . $p;
    }
}

if (!function_exists('as_get_banners')) {
    /** @return list<array{image:string,title:string,text:string,button:string,url:string}> */
    function as_get_banners(?string $basePath = null): array
    {
        $pdo = as_db();
        if (!$pdo) {
            return [];
        }
        $basePath = $basePath ?? as_base_path();
        try {
            $rows = $pdo->query(
                'SELECT title, description, image_path, button_text, destination_url
                   FROM banners
                  WHERE is_active = 1
                    AND (start_date IS NULL OR start_date <= NOW())
                    AND (end_date   IS NULL OR end_date   >= NOW())
                  ORDER BY display_order ASC, id DESC
                  LIMIT 10'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ex) {
            error_log('[Team A] Could not load banners: ' . $ex->getMessage());
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $img = as_upload_path($r['image_path'] ?? '', $basePath);
            if ($img === '') {
                continue;
            }
            $url = as_content_link($r['destination_url'] ?? '', $basePath);
            $out[] = [
                'image'  => $img,
                'title'  => (string) ($r['title'] ?? ''),
                'text'   => (string) ($r['description'] ?? ''),
                'button' => $url !== '' ? (string) ($r['button_text'] ?? '') : '',
                'url'    => $url,
            ];
        }
        return $out;
    }
}

if (!function_exists('as_get_social_links')) {
    /**
     * @param string $location 'footer', 'header' or 'contact' (Admin → Social Media → "Shown in")
     * @return list<array{name:string,icon:string,url:string}>
     */
    function as_get_social_links(string $location = 'footer'): array
    {
        $pdo = as_db();
        if (!$pdo) {
            return [];
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT platform, url, icon_identifier
                   FROM social_links
                  WHERE is_active = 1 AND (display_location = ? OR display_location IS NULL)
                  ORDER BY display_order ASC, platform ASC'
            );
            $stmt->execute([$location]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ex) {
            error_log('[Team A] Could not load social links: ' . $ex->getMessage());
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $url = trim((string) ($r['url'] ?? ''));
            // Social pages open the real site directly, so only full https addresses.
            if (!preg_match('#^https://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            $out[] = [
                'name' => (string) ($r['platform'] ?? 'Link'),
                'icon' => strtolower((string) ($r['icon_identifier'] ?? 'other')),
                'url'  => $url,
            ];
        }
        return $out;
    }
}
