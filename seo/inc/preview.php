<?php
/**
 * Previews: the website as it will look, before anything goes live.
 *
 *   GET  ?preview=page&file=about.html         every saved draft
 *   GET  ?preview=page&file=about.html&live=1  what is live now
 *   POST ?preview=page&file=about.html         the editor's form as typed (not saved)
 *   ?preview=blog&key=…  ?preview=blog-list  ?preview=code&key=…  ?preview=settings&key=site|tracking|schema
 *   ?preview=rev&id=…                          an earlier version from the history
 *   ?preview=blog-sample  ?preview=blog-sample-list   the blog template's example posts
 *
 * Tracking codes never run in a preview (the team's visits would be counted), and the
 * page carries a "PREVIEW" banner and noindex.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

function seo_preview(string $type): void
{
    if (is_post() && !hash_equals(admin_csrf(), (string) ($_POST['csrf'] ?? ''))) {
        seo_preview_send('<p style="font:16px system-ui;padding:40px">This page had expired. Go back, reload the editor and try again.</p>');
    }
    // The blog template: example posts on the live site's look (nothing of the team's drafts).
    if ($type === 'blog-sample' || $type === 'blog-sample-list') {
        require_once __DIR__ . '/blog-sample.php';
        $snap = seo_live();
        $snap['blogs'] = seo_blog_samples();
        seo_preview_send($type === 'blog-sample'
            ? seo_render_blog_post('sample', $snap, ['preview' => 'sample'])
            : seo_render_blog_list($snap, 1, ['preview' => 'sample']));
    }
    $live = !empty($_GET['live']);
    $snap = $live ? seo_live() : seo_snapshot_from_db(true);
    $mode = $live ? 'live' : 'draft';
    $file = (string) ($_GET['file'] ?? 'index.html');
    if (!seo_page_exists($file)) $file = 'index.html';
    $key = preg_replace('/[^a-z0-9]/', '', (string) ($_GET['key'] ?? ''));

    if ($type === 'rev') {
        $rev = seo_revision_get((int) ($_GET['id'] ?? 0));
        if (!$rev) seo_preview_send('<p style="font:16px system-ui;padding:40px">That version wasn\'t found.</p>');
        $kind = $rev['kind'];
        $data = seo_merge($kind, $kind === 'settings' ? $rev['item_key'] : '', seo_decode($rev['data_json']) ?? []);
        $snap = seo_snap_with($snap, $kind, $rev['item_key'], $data);
        $mode = 'version';
        if ($kind === 'page') { $type = 'page'; $file = $rev['item_key']; }
        elseif ($kind === 'blog') { $type = 'blog'; $key = $rev['item_key']; }
        elseif ($kind === 'code') { $type = 'page'; $file = seo_preview_target($data); }
        else $type = 'page';
    } elseif (is_post()) {
        // The form as typed: the same parser the Save button uses.
        if ($type === 'page') {
            require_once __DIR__ . '/pages/pages.php';
            [$data] = seo_parse_page($file);
            $snap = seo_snap_with($snap, 'page', $file, $data);
        } elseif ($type === 'blog') {
            require_once __DIR__ . '/pages/blog.php';
            [$data] = seo_parse_blog($key);
            $snap = seo_snap_with($snap, 'blog', $key !== '' ? $key : 'preview', $data);
            if ($key === '') $key = 'preview';
        } elseif ($type === 'code') {
            require_once __DIR__ . '/pages/code.php';
            [$data] = seo_parse_code($key);
            $snap = seo_snap_with($snap, 'code', $key !== '' ? $key : 'preview', $data);
            $type = 'page';
            if (empty($_GET['file'])) $file = seo_preview_target($data);
        } elseif ($type === 'settings') {
            $which = (string) ($_GET['key'] ?? '');
            $parser = ['tracking' => 'tracking', 'schema' => 'schema', 'site' => 'settings'][$which] ?? '';
            if ($parser !== '') {
                require_once __DIR__ . '/pages/' . $parser . '.php';
                [$data] = call_user_func('seo_parse_' . $parser);
                $snap = seo_snap_with($snap, 'settings', $which, $data);
            }
            $type = !empty($_GET['blog']) ? 'blog-list' : 'page';
        }
    } else {
        if ($type === 'code' && isset($snap['code'][$key])) { $file = empty($_GET['file']) ? seo_preview_target($snap['code'][$key]) : $file; }
        if ($type === 'code' || $type === 'settings') $type = 'page';
    }

    if ($type === 'blog' && isset($snap['blogs'][$key])) {
        $html = seo_render_blog_post($key, $snap, ['preview' => $mode]);
    } elseif ($type === 'blog-list' || $file === 'blog' || $type === 'blog') {
        $html = seo_render_blog_list($snap, 1, ['preview' => $mode]);
    } else {
        $html = seo_render_page($file, $snap, ['preview' => $mode]);
    }
    seo_preview_send($html);
}

/** Which page to show for a snippet: the first one it runs on. */
function seo_preview_target(array $code): string
{
    $targets = (array) ($code['targets'] ?? []);
    if (($code['scope'] ?? 'all') === 'only' && $targets) return $targets[0] === 'blog' ? 'blog' : (string) $targets[0];
    foreach (array_keys(seo_pages()) as $f) if (seo_code_applies(['enabled' => true, 'code' => 'x'] + $code, $f)) return $f;
    return 'index.html';
}

function seo_preview_send(string $html): void
{
    // The previewed page runs the site's own scripts, so it can't have the panel's strict policy.
    header_remove('Content-Security-Policy');
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}
