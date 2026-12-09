<?php
/**
 * JSON for the panel's editor (seo.js): image uploads, the image library and the list
 * of the site's pages and posts for "Insert link". Signed in only (checked in index.php).
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

const SEO_UPLOAD_DIR = 'images/blog';
const SEO_UPLOAD_MAX = 8 * 1024 * 1024;

function seo_api(string $what): void
{
    if ($what === 'upload') seo_api_upload();
    if ($what === 'media') send_json(['ok' => true, 'images' => seo_media_list()]);
    if ($what === 'links') send_json(['ok' => true, 'links' => seo_link_list()]);
    send_json(['ok' => false, 'error' => 'Unknown request.'], 404);
}

/** Save an uploaded picture in images/blog/ (made smaller and turned into WebP when the server can). */
function seo_api_upload(): void
{
    if (!is_post()) fail('Use POST.', 405);
    // A file upload is multipart, not JSON, so require_same_site() doesn't fit: the CSRF
    // token below is the guard, plus the browser's Origin when it sends one.
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && strcasecmp((string) parse_url($origin, PHP_URL_HOST), preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) !== 0) {
        fail('Invalid request.', 403);
    }
    if (!hash_equals(admin_csrf(), (string) ($_POST['csrf'] ?? ''))) fail('This page had expired. Reload it and try again.', 403);
    if (rate_limited('seo-upload', 60, 3600)) fail('Too many uploads in a short time. Wait a little.', 429);
    $f = $_FILES['image'] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = is_array($f) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
        fail(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'That picture is too big for the server. Use one under ' . ini_get('upload_max_filesize') . '.' : 'No picture arrived. Try again.');
    }
    if ($f['size'] > SEO_UPLOAD_MAX) fail('That picture is over 8 MB. Make it smaller first.');
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($types[$info[2]])) fail('Only JPG, PNG, WebP or GIF pictures can be uploaded.');
    if ($info[0] > 12000 || $info[1] > 12000) fail('That picture is too large (over 12,000 pixels).');

    $dir = SEO_SITE_DIR . '/' . SEO_UPLOAD_DIR . '/' . date('Y');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) fail('The images folder can\'t be written to. Ask the Software Team to check the permissions of ' . SEO_UPLOAD_DIR . '/.', 500);
    $name = seo_slugify(pathinfo((string) $f['name'], PATHINFO_FILENAME)) ?: 'image';
    $name = substr($name, 0, 60) . '-' . bin2hex(random_bytes(3));

    $w = $info[0];
    $h = $info[1];
    $saved = '';
    // Smaller and WebP when GD can do it (not for GIFs, which may be animated).
    if ($info[2] !== IMAGETYPE_GIF && function_exists('imagewebp') && function_exists('imagecreatetruecolor')) {
        $load = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'][$info[2]];
        $src = function_exists($load) ? @$load($f['tmp_name']) : false;
        if ($src) {
            $max = 1600;
            if ($w > $max) {
                $nh = (int) round($h * $max / $w);
                $dst = imagecreatetruecolor($max, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $max, $nh, $w, $h);
                imagedestroy($src);
                $src = $dst;
                [$w, $h] = [$max, $nh];
            }
            $target = $dir . '/' . $name . '.webp';
            if (@imagewebp($src, $target, 82)) $saved = $target;
            imagedestroy($src);
        }
    }
    if ($saved === '') {
        $target = $dir . '/' . $name . '.' . $types[$info[2]];
        if (!@move_uploaded_file($f['tmp_name'], $target)) fail('The picture couldn\'t be saved. Try again.', 500);
        $saved = $target;
    }
    @chmod($saved, 0644);
    $url = SEO_UPLOAD_DIR . '/' . date('Y') . '/' . basename($saved);
    admin_log('seo.upload', $url);
    send_json(['ok' => true, 'url' => $url, 'src' => SITE_BASE . $url, 'width' => $w, 'height' => $h]);
}

/**
 * Every picture the blog posts use (featured, social and in-post images, drafts too):
 * address => titles of the posts that use it.
 */
function seo_blog_image_uses(): array
{
    $uses = [];
    foreach (seo_rows('blog') as $r) {
        foreach ([$r['draft_json'], $r['live_json']] as $json) {
            $b = seo_decode($json);
            if (!$b) continue;
            $title = trim((string) ($b['title'] ?? '')) ?: (string) $r['item_key'];
            $srcs = [$b['featured_image'] ?? '', $b['og_image'] ?? ''];
            foreach ((array) ($b['blocks'] ?? []) as $blk) {
                if (is_array($blk) && ($blk['type'] ?? '') === 'image') $srcs[] = $blk['src'] ?? '';
            }
            foreach ($srcs as $s) {
                $s = trim((string) $s);
                if ($s === '') continue;
                // The site's own full address counts as the same picture as its short path.
                $s = preg_match('#^https?://#i', $s) ? $s : ltrim($s, '/');
                if (SITE_BASE !== '' && SITE_BASE !== '/' && strpos($s, ltrim(SITE_BASE, '/')) === 0) $s = substr($s, strlen(ltrim(SITE_BASE, '/')));
                $uses[$s][$title] = true;
            }
        }
    }
    return array_map('array_keys', $uses);
}

/**
 * The image library: blog pictures first (uploads and every picture a post uses), then the
 * site's own photos. Each: url, src, name, group, time, upload (may be deleted), posts.
 */
function seo_media_list(): array
{
    $out = [];
    $add = function (string $pattern, string $group) use (&$out) {
        foreach (glob(SEO_SITE_DIR . '/' . $pattern, GLOB_BRACE) ?: [] as $path) {
            $rel = ltrim(str_replace('\\', '/', substr($path, strlen(SEO_SITE_DIR))), '/');
            if (isset($out[$rel])) continue;
            $out[$rel] = ['url' => $rel, 'src' => SITE_BASE . $rel, 'name' => basename($rel), 'group' => $group, 'time' => (int) @filemtime($path),
                'upload' => $group === 'Blog images', 'posts' => []];
        }
    };
    $add(SEO_UPLOAD_DIR . '/*/*.{webp,jpg,jpeg,png,gif}', 'Blog images');
    $add(SEO_UPLOAD_DIR . '/*.{webp,jpg,jpeg,png,gif}', 'Blog images');
    $add('images/site/*-1024.webp', 'Site photos');
    $add('images/*.webp', 'Site photos');
    $add('images/events/*.webp', 'Event posters');
    foreach (seo_blog_image_uses() as $url => $posts) {
        $url = (string) $url;
        if (!isset($out[$url])) {
            $web = (bool) preg_match('#^https?://#i', $url);
            $path = SEO_SITE_DIR . '/' . $url;
            if (!$web && (strpos($url, '..') !== false || !is_file($path) || !preg_match('/\.(webp|jpe?g|png|gif|avif|svg)$/i', $url))) continue;
            $out[$url] = ['url' => $url, 'src' => $web ? $url : SITE_BASE . $url, 'name' => basename((string) (parse_url($url, PHP_URL_PATH) ?: $url)) ?: $url,
                'group' => 'Blog images', 'time' => $web ? 0 : (int) @filemtime($path), 'upload' => false, 'posts' => []];
        }
        $out[$url]['group'] = 'Blog images';
        $out[$url]['posts'] = $posts;
    }
    $list = array_values($out);
    usort($list, fn($a, $b) => [$a['group'] !== 'Blog images', -$a['time']] <=> [$b['group'] !== 'Blog images', -$b['time']]);
    return array_slice($list, 0, 400);
}

/** Pages and posts to link to: [['label', 'path'], ...]. */
function seo_link_list(): array
{
    $live = seo_live();
    $out = [];
    foreach (seo_pages() as $file => $p) {
        $page = seo_merge('page', '', $live['pages'][$file] ?? []);
        $out[] = ['label' => $p['label'], 'path' => seo_page_path($file, $page) ?: './', 'group' => 'Pages'];
    }
    $out[] = ['label' => 'Reservations', 'path' => 'contact.html#reserve', 'group' => 'Pages'];
    $out[] = ['label' => 'Blog', 'path' => 'blog/', 'group' => 'Pages'];
    foreach (seo_rows('blog') as $r) {
        $b = seo_merge('blog', '', seo_decode($r['draft_json']) ?? []);
        if ($b['slug'] !== '') $out[] = ['label' => $b['title'] ?: $b['slug'], 'path' => 'blog/' . $b['slug'], 'group' => 'Blog posts' . ($r['live_json'] === null ? ' (drafts)' : '')];
    }
    return $out;
}
