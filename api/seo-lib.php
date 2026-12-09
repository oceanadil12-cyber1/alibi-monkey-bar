<?php
/**
 * SEO & Marketing panel (/seo/): where its data lives and how it is saved.
 *
 * Everything the panel edits is one row of the seo_items table (setup.sql):
 *
 *   kind       item_key            what it holds
 *   page       about.html          one website page: meta title and description, URL slug,
 *                                  canonical, robots, Open Graph, heading changes, FAQs, schema
 *   blog       8 random hex chars  one blog post (built with the blog template)
 *   code       8 random hex chars  one custom code snippet (head / body start / footer / body end)
 *   settings   site                site address, redirects, robots.txt, blog settings, permissions
 *   settings   tracking            GA4, GTM, Search Console, Meta / TikTok / LinkedIn pixels...
 *   settings   schema              Organization and WebSite structured data
 *
 * Each row has a draft (what the team is working on) and a live copy (what visitors
 * get). "Save draft" changes only the draft; "Publish" copies the draft to live. Every
 * save, publish and restore is kept in seo_revisions, so any earlier version can be
 * previewed and restored.
 *
 * Visitors never wait for the database: publishing writes everything that is live to
 * one file (data_dir()/seo/live.json), and api/seo-render.php reads only that file.
 * If the database is down the site keeps showing what was last published.
 *
 * Private: blocked by api/.htaccess and .router.php.
 */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/db.php';

define('SEO_SITE_DIR', dirname(__DIR__));

/** Page files the panel never lists (they're not real pages of the site). */
const SEO_SKIP_FILES = ['404.html'];

/** Addresses a page or blog slug may not take: they're folders and files of the site itself. */
const SEO_RESERVED_SLUGS = ['admin', 'api', 'kds', 'seo', 'blog', 'dine-in', 'images', 'css', 'js', 'fonts', 'data', 'docs',
    'sitemap', 'robots', 'index', 'feed', 'wp-admin', 'wp-login', '404'];

/** Where a custom code snippet goes in the page. */
const SEO_CODE_LOCATIONS = [
    'head'       => ['Head', 'Inside <head>, before </head>: verification tags, analytics, pixels'],
    'body_start' => ['Body start', 'Right after <body>: GTM noscript, consent banners'],
    'footer'     => ['Footer', 'Right after the site footer'],
    'body_end'   => ['Body end', 'Just before </body>: chat widgets, conversion scripts that can load last'],
];

// ---------------------------------------------------------------------------
// Defaults: every saved record is merged over these, so new fields just work.
// ---------------------------------------------------------------------------

function seo_defaults(string $kind, string $key = ''): array
{
    if ($kind === 'page') {
        return [
            'title' => '', 'description' => '', 'slug' => '', 'canonical' => '',
            'index' => true, 'follow' => true,
            'og_title' => '', 'og_description' => '', 'og_image' => '',
            'headings' => [],      // heading key => ['level' => 1-6|0, 'text' => '' (blank = unchanged)]
            'faq' => [],           // [['q' => '', 'a' => ''], ...]: FAQPage schema
            'breadcrumb' => true,  // BreadcrumbList schema (Home > this page)
            'schema_custom' => '', // extra JSON-LD written by hand
            'notes' => '',         // team notes, never shown on the site
            'old_paths' => [],     // addresses this page had before: they redirect here (kept by seo_publish)
        ];
    }
    if ($kind === 'blog') {
        return [
            'title' => '', 'slug' => '', 'h1' => '', 'excerpt' => '',
            'meta_title' => '', 'meta_description' => '', 'canonical' => '', 'index' => true, 'follow' => true,
            'featured_image' => '', 'image_alt' => '',
            'author' => '', 'published_date' => '', 'updated_date' => '',
            'category' => '', 'tags' => '',
            'toc' => true,
            'intro' => '',
            'blocks' => [],        // [['type' => 'h2'|'h3'|'text'|'image'|'list'|'quote'|'video'|'html', ...], ...]
            'faq' => [], 'references' => [],
            'related' => [],       // item keys of other posts; empty = the latest ones
            'cta_on' => true, 'cta_heading' => '', 'cta_text' => '', 'cta_label' => '', 'cta_url' => '',
            'og_title' => '', 'og_description' => '', 'og_image' => '',
            'schema_type' => 'BlogPosting', 'schema_custom' => '',
            'old_paths' => [],     // earlier addresses ("blog/old-slug"): they redirect here
        ];
    }
    if ($kind === 'code') {
        return ['name' => '', 'code' => '', 'location' => 'head', 'scope' => 'all', 'targets' => [], 'enabled' => true, 'note' => ''];
    }
    if ($kind === 'settings' && $key === 'site') {
        return [
            'site_url' => '',          // blank = the address the site is visited on
            'site_name' => "Georgie's Alibi Monkey Bar",
            'title_suffix' => ' | Alibi Monkey Bar',
            'default_og_image' => 'images/hero-banner.webp',
            'twitter_site' => '',
            'auto_tags' => true,       // canonical, Open Graph and Twitter tags on every page
            'redirects' => [],         // [['from' => '/old', 'to' => '/new', 'code' => 301], ...]
            'robots_txt' => "User-agent: *\nDisallow: /api/\nDisallow: /admin/\nDisallow: /kds/\nDisallow: /seo/\n",
            'sitemap' => true,
            'marketing_code' => false, // may the Marketing role publish custom code?
            'safe_mode' => false,      // switch every custom code snippet off at once
            'blog_on' => true, 'blog_nav' => true,
            'blog_label' => 'Blog', 'blog_h1' => 'The Alibi Blog',
            'blog_meta_title' => 'Blog | Alibi Monkey Bar',
            'blog_meta_description' => 'News, events, food and nightlife stories from Georgie\'s Alibi Monkey Bar in Wilton Manors.',
            'blog_intro' => 'Stories, events and behind-the-scenes from Wilton Manors\' favorite bar.',
            'blog_image' => 'images/hero-banner.webp',
            'blog_per_page' => 9,
            'blog_author' => 'The Alibi Team',
            'cta_heading' => 'Come Experience *The Alibi*',
            'cta_text' => 'Great food, craft cocktails and live entertainment every night in the heart of Wilton Manors.',
            'cta_label' => 'Reserve A Table', 'cta_url' => 'contact.html#reserve',
            'template_page' => 'about.html',
        ];
    }
    if ($kind === 'settings' && $key === 'tracking') {
        return [
            'ga4' => '', 'gtm' => '', 'gsc' => '', 'bing' => '', 'pinterest' => '', 'fb_domain' => '',
            'meta_pixel' => '', 'tiktok' => '', 'linkedin' => '',
            'off' => [],                // keys saved but switched off
        ];
    }
    if ($kind === 'settings' && $key === 'schema') {
        return [
            'org_on' => true, 'org_type' => 'BarOrPub', 'org_where' => 'home',
            'org_name' => "Georgie's Alibi Monkey Bar", 'org_alt' => 'Alibi Monkey Bar',
            'org_url' => '', 'org_logo' => 'images/logo.webp', 'org_image' => 'images/hero-banner.webp',
            'org_phone' => '+1-954-565-2526', 'org_email' => '',
            'org_street' => '2266 Wilton Drive', 'org_city' => 'Wilton Manors', 'org_region' => 'FL', 'org_postal' => '33305', 'org_country' => 'US',
            'org_lat' => '', 'org_lng' => '',
            'org_price' => '$$', 'org_cuisine' => 'American',
            'org_hours' => "Mo-Su 11:00-02:00",
            'org_same_as' => '',
            'website_on' => true, 'website_name' => 'Alibi Monkey Bar',
            'breadcrumbs' => true,
            'custom' => '',
        ];
    }
    if ($kind === 'settings' && $key === 'schema_pages') {
        // Schema code pasted on the Schema page, one entry per piece:
        // ['id', 'page' => 'index.html' | 'all' | 'blog', 'code' => JSON-LD, 'on' => bool, 'by', 'at']
        return ['entries' => []];
    }
    return [];
}

/** $data over the defaults, keeping only known fields (with the right types). */
function seo_merge(string $kind, string $key, $data): array
{
    $d = seo_defaults($kind, $key);
    if (!is_array($data)) return $d;
    foreach ($d as $k => $v) {
        if (!array_key_exists($k, $data)) continue;
        $x = $data[$k];
        if (is_bool($v)) $d[$k] = (bool) $x;
        elseif (is_int($v)) $d[$k] = (int) $x;
        elseif (is_array($v)) $d[$k] = is_array($x) ? $x : [];
        else $d[$k] = is_scalar($x) ? (string) $x : '';
    }
    return $d;
}

// ---------------------------------------------------------------------------
// The site's pages
// ---------------------------------------------------------------------------

/** The .html pages at the site root: file => ['file', 'label', 'title', 'description']. */
function seo_pages(): array
{
    static $pages = null;
    if ($pages !== null) return $pages;
    $pages = [];
    $files = glob(SEO_SITE_DIR . '/*.html') ?: [];
    sort($files);
    foreach ($files as $path) {
        $file = basename($path);
        if (in_array($file, SEO_SKIP_FILES, true) || !preg_match('/^[a-z0-9-]+\.html$/', $file)) continue;
        $html = (string) @file_get_contents($path, false, null, 0, 6000);
        $title = preg_match('#<title>(.*?)</title>#is', $html, $m) ? seo_text($m[1]) : $file;
        $desc = preg_match('#<meta\s+name="description"\s+content="([^"]*)"#i', $html, $m) ? seo_text($m[1]) : '';
        $label = $file === 'index.html' ? 'Home' : trim(preg_replace('/\s*\|.*$/', '', $title));
        $pages[$file] = ['file' => $file, 'label' => $label !== '' ? $label : $file, 'title' => $title, 'description' => $desc];
    }
    // Home first, then the order of the site's menu.
    $order = ['index.html', 'events.html', 'menu.html', 'entertainment.html', 'performers.html', 'dancers.html', 'gallery.html', 'private-events.html', 'gift-cards.html', 'about.html', 'contact.html'];
    uksort($pages, function ($a, $b) use ($order) {
        $ia = array_search($a, $order, true);
        $ib = array_search($b, $order, true);
        return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib) ?: strcmp($a, $b);
    });
    return $pages;
}

function seo_page_exists(string $file): bool
{
    return isset(seo_pages()[$file]);
}

function seo_page_html(string $file): string
{
    return seo_page_exists($file) ? (string) @file_get_contents(SEO_SITE_DIR . '/' . $file) : '';
}

/** "about.html" → "about": the slug a page has when nobody changed it. */
function seo_default_slug(string $file): string
{
    return $file === 'index.html' ? '' : substr($file, 0, -5);
}

/** The address of a page, relative to the site's root: '' (home), 'about.html', or a new slug like 'our-story'. */
function seo_page_path(string $file, array $page): string
{
    if ($file === 'index.html') return '';
    $slug = $page['slug'] ?? '';
    return ($slug === '' || $slug === seo_default_slug($file)) ? $file : $slug;
}

/** Plain text from a bit of HTML: tags out, entities decoded, spaces collapsed. */
function seo_text(string $html): string
{
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function seo_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "Hello *World*" → "Hello <em>World</em>" (escaped): how the panel writes the site's gold accent words. */
function seo_inline(string $text): string
{
    return preg_replace('/\*([^*\n]+)\*/u', '<em>$1</em>', seo_h($text));
}

/** "a title like This!" → "a-title-like-this" */
function seo_slugify(string $s): string
{
    $s = mb_strtolower(trim($s));
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($t) && $t !== '') $s = $t;
    }
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim(substr(trim($s, '-'), 0, 80), '-');
}

// ---------------------------------------------------------------------------
// Headings
// ---------------------------------------------------------------------------

const SEO_HEADING_RE = '#<h([1-6])(\s[^>]*)?>(.*?)</h\1\s*>#is';

/**
 * Every heading in a page, in order: [['key', 'level', 'attrs', 'inner', 'text', 'edit', 'markup', 'line'], ...].
 * A heading's key comes from its level and words (plus a counter when the same heading
 * appears twice), so changes stay attached to it when the rest of the page changes.
 */
function seo_headings(string $html): array
{
    $out = [];
    $seen = [];
    $body = stripos($html, '<body');
    if (!preg_match_all(SEO_HEADING_RE, $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return [];
    foreach ($m as $h) {
        if ($body !== false && $h[0][1] < $body) continue;
        $level = (int) $h[1][0];
        $inner = $h[3][0];
        $key = seo_heading_key($level, $inner, $seen);
        // What the editor shows: <em>gold</em> becomes *gold*; other tags are kept only in the page.
        $edit = seo_text(preg_replace('#<em\b[^>]*>(.*?)</em>#is', '*$1*', preg_replace('#<br\s*/?>#i', ' ', $inner)));
        $out[] = [
            'key' => $key, 'level' => $level, 'attrs' => $h[2][0] ?? '', 'inner' => $inner,
            'text' => seo_text($inner), 'edit' => $edit,
            'markup' => (bool) preg_match('#<(?!/?em\b|br\b)[a-z]#i', $inner),
            'dynamic' => (bool) preg_match('/\bdata-count=/', $h[2][0] ?? ''),
            'line' => substr_count(substr($html, 0, $h[0][1]), "\n") + 1,
        ];
    }
    return $out;
}

function seo_heading_key(int $level, string $inner, array &$seen): string
{
    $base = $level . '|' . mb_strtolower(seo_text($inner));
    $seen[$base] = ($seen[$base] ?? 0) + 1;
    return substr(md5($base . '#' . $seen[$base]), 0, 10);
}

/** The page with its heading changes made: a new level, new words, or both. */
function seo_apply_headings(string $html, array $changes): string
{
    if (!$changes) return $html;
    $seen = [];
    $body = stripos($html, '<body');
    if ($body === false) $body = 0;
    $head = substr($html, 0, $body);
    return $head . preg_replace_callback(SEO_HEADING_RE, function ($h) use ($changes, &$seen) {
        $level = (int) $h[1];
        $key = seo_heading_key($level, $h[3], $seen);
        $c = $changes[$key] ?? null;
        if (!$c) return $h[0];
        $new = (int) ($c['level'] ?? 0);
        if ($new < 1 || $new > 6) $new = $level;
        $inner = trim((string) ($c['text'] ?? '')) !== '' ? seo_inline((string) $c['text']) : $h[3];
        return '<h' . $new . ($h[2] ?? '') . '>' . $inner . '</h' . $new . '>';
    }, substr($html, $body));
}

/** The heading outline after changes: [['level', 'text', 'changed'], ...] for checks and previews. */
function seo_outline(string $html, array $changes): array
{
    $out = [];
    foreach (seo_headings($html) as $h) {
        $c = $changes[$h['key']] ?? [];
        $level = (int) ($c['level'] ?? 0) ?: $h['level'];
        $text = trim((string) ($c['text'] ?? '')) !== '' ? seo_text(seo_inline((string) $c['text'])) : $h['text'];
        $out[] = ['level' => $level, 'text' => $text, 'changed' => $level !== $h['level'] || $text !== $h['text'], 'key' => $h['key']];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Database: items, drafts, publishing, revisions
// ---------------------------------------------------------------------------

function seo_actor(): string
{
    return function_exists('team_actor') ? team_actor() : '';
}

function seo_row(string $kind, string $key): ?array
{
    $stmt = db()->prepare('SELECT * FROM seo_items WHERE kind = ? AND item_key = ? LIMIT 1');
    $stmt->execute([$kind, $key]);
    return $stmt->fetch() ?: null;
}

function seo_row_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM seo_items WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** All rows of a kind that weren't deleted, newest change first. */
function seo_rows(string $kind): array
{
    $stmt = db()->prepare('SELECT * FROM seo_items WHERE kind = ? AND deleted_at IS NULL ORDER BY updated_at DESC, id DESC');
    $stmt->execute([$kind]);
    return $stmt->fetchAll();
}

function seo_json($v): string
{
    return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function seo_decode(?string $json): ?array
{
    if ($json === null || $json === '') return null;
    $v = json_decode($json, true);
    return is_array($v) ? $v : null;
}

/** The draft of an item, merged over the defaults (the defaults alone when nothing was saved yet). */
function seo_draft(string $kind, string $key): array
{
    $row = seo_row($kind, $key);
    return seo_merge($kind, $kind === 'settings' ? $key : '', $row ? seo_decode($row['draft_json']) : []);
}

/** 'new' (never published), 'live' (draft = live) or 'changed' (draft has unpublished changes). */
function seo_status(?array $row): string
{
    if (!$row || $row['live_json'] === null) return 'new';
    return seo_same(seo_decode($row['draft_json']), seo_decode($row['live_json'])) ? 'live' : 'changed';
}

function seo_same($a, $b): bool
{
    return seo_json(seo_sorted($a)) === seo_json(seo_sorted($b));
}

function seo_sorted($v)
{
    if (!is_array($v)) return $v;
    $assoc = array_keys($v) !== range(0, count($v) - 1);
    if ($assoc) ksort($v);
    return array_map('seo_sorted', $v);
}

/** The fields that differ between two versions, by name ("title, description, headings"). */
function seo_changed_fields($old, $new): array
{
    $old = is_array($old) ? $old : [];
    $new = is_array($new) ? $new : [];
    $out = [];
    foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $k) {
        if (!seo_same($old[$k] ?? null, $new[$k] ?? null)) $out[] = $k;
    }
    return $out;
}

function seo_revision(int $itemId, string $action, array $data, string $summary): void
{
    db_insert('seo_revisions', [
        'item_id' => $itemId, 'action' => $action, 'username' => mb_substr(seo_actor(), 0, 30),
        'summary' => mb_substr($summary, 0, 500), 'data_json' => seo_json($data),
    ]);
}

/**
 * Save a draft. Returns the row id. A save that changes nothing adds no revision.
 * $title is what lists show for the item (a blog's title, a snippet's name).
 */
function seo_save_draft(string $kind, string $key, array $data, string $title = ''): int
{
    $row = seo_row($kind, $key);
    $now = date('Y-m-d H:i:s');
    if (!$row) {
        $id = db_insert('seo_items', [
            'kind' => $kind, 'item_key' => $key, 'title' => mb_substr($title, 0, 255), 'draft_json' => seo_json($data),
            'updated_at' => $now, 'updated_by' => mb_substr(seo_actor(), 0, 30),
        ]);
        seo_revision($id, 'save', $data, 'Created');
        return $id;
    }
    $old = seo_decode($row['draft_json']);
    // Earlier addresses aren't in the editor's form: keep them with the record.
    if (($kind === 'page' || $kind === 'blog') && !isset($data['old_paths'])) {
        $live = seo_decode($row['live_json']);
        $data['old_paths'] = $live['old_paths'] ?? ($old['old_paths'] ?? []);
    }
    $changed = seo_changed_fields($old, $data);
    if ($row['deleted_at'] !== null) $changed[] = 'brought back';
    if (!$changed && $title === $row['title']) return (int) $row['id'];
    db_update('seo_items', [
        'draft_json' => seo_json($data), 'title' => mb_substr($title !== '' ? $title : $row['title'], 0, 255),
        'updated_at' => $now, 'updated_by' => mb_substr(seo_actor(), 0, 30), 'deleted_at' => null,
    ], ['id' => $row['id']]);
    if ($changed) seo_revision((int) $row['id'], 'save', $data, 'Changed: ' . implode(', ', $changed));
    return (int) $row['id'];
}

/** Publish an item's draft: it goes live, and the live file visitors read is rebuilt. */
function seo_publish(string $kind, string $key): bool
{
    $row = seo_row($kind, $key);
    if (!$row) return false;
    $draft = seo_decode($row['draft_json']) ?? [];
    $live = seo_decode($row['live_json']);
    $draft = seo_keep_old_paths($kind, $key, $live, $draft);
    $changed = array_values(array_diff(seo_changed_fields($live, $draft), ['old_paths']));
    db_update('seo_items', [
        'draft_json' => seo_json($draft),
        'live_json' => seo_json($draft), 'published_at' => date('Y-m-d H:i:s'), 'published_by' => mb_substr(seo_actor(), 0, 30),
    ], ['id' => $row['id']]);
    seo_revision((int) $row['id'], 'publish', $draft, $row['live_json'] === null ? 'First published' : ($changed ? 'Published: ' . implode(', ', $changed) : 'Published again (no changes)'));
    seo_live_rebuild();
    return true;
}

/**
 * A page or post whose address changes keeps its earlier addresses, so links and Google
 * results that point there still arrive (301). Carried over from the live version, so a
 * restored old draft can't lose them.
 */
function seo_keep_old_paths(string $kind, string $key, ?array $live, array $draft): array
{
    if ($kind !== 'page' && $kind !== 'blog') return $draft;
    $path = function (?array $d) use ($kind, $key): string {
        if ($d === null) return '';
        $d = seo_merge($kind, '', $d);
        if ($kind === 'page') return seo_page_path($key, $d);
        return $d['slug'] !== '' ? 'blog/' . $d['slug'] : '';
    };
    $old = $live !== null ? seo_merge($kind, '', $live)['old_paths'] : [];
    $old = array_merge($old, (array) ($draft['old_paths'] ?? []));
    $before = $path($live);
    $now = $path($draft);
    if ($before !== '' && $before !== $now) $old[] = $before;
    $old = array_values(array_unique(array_filter(array_map('strval', $old), fn($p) => $p !== '' && $p !== $now
        && ($kind !== 'page' || $p !== $key)))); // a page's own file name always works anyway
    $draft['old_paths'] = array_slice($old, -20);
    return $draft;
}

/** Take an item off the site (a blog post, a snippet): its draft stays. */
function seo_unpublish(string $kind, string $key): void
{
    $row = seo_row($kind, $key);
    if (!$row || $row['live_json'] === null) return;
    db_update('seo_items', ['live_json' => null], ['id' => $row['id']]);
    seo_revision((int) $row['id'], 'unpublish', seo_decode($row['draft_json']) ?? [], 'Taken off the website');
    seo_live_rebuild();
}

/** Throw the draft's changes away: back to what is live. */
function seo_discard(string $kind, string $key): void
{
    $row = seo_row($kind, $key);
    if (!$row || $row['live_json'] === null) return;
    db_update('seo_items', ['draft_json' => $row['live_json'], 'updated_at' => date('Y-m-d H:i:s'), 'updated_by' => mb_substr(seo_actor(), 0, 30)], ['id' => $row['id']]);
    seo_revision((int) $row['id'], 'discard', seo_decode($row['live_json']) ?? [], 'Draft changes thrown away');
}

/** Delete a blog post or snippet: off the site and out of the lists. Its history is kept. */
function seo_delete(string $kind, string $key): void
{
    $row = seo_row($kind, $key);
    if (!$row) return;
    db_update('seo_items', ['live_json' => null, 'deleted_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
    seo_revision((int) $row['id'], 'delete', seo_decode($row['draft_json']) ?? [], 'Deleted');
    seo_live_rebuild();
}

/** One revision with its item, or null. */
function seo_revision_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT r.*, i.kind, i.item_key, i.title FROM seo_revisions r JOIN seo_items i ON i.id = r.item_id WHERE r.id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** An item's revisions, newest first. */
function seo_revisions(int $itemId, int $limit = 100): array
{
    $stmt = db()->prepare('SELECT * FROM seo_revisions WHERE item_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
    $stmt->execute([$itemId]);
    return $stmt->fetchAll();
}

/** Every revision, newest first, with its item: the History page. */
function seo_revisions_all(int $limit = 200, string $kind = ''): array
{
    $sql = 'SELECT r.id, r.item_id, r.created_at, r.action, r.username, r.summary, i.kind, i.item_key, i.title, i.deleted_at
        FROM seo_revisions r JOIN seo_items i ON i.id = r.item_id' . ($kind !== '' ? ' WHERE i.kind = ?' : '') . ' ORDER BY r.id DESC LIMIT ' . max(1, $limit);
    $stmt = db()->prepare($sql);
    $stmt->execute($kind !== '' ? [$kind] : []);
    return $stmt->fetchAll();
}

/** Put an earlier version back as the draft (publish it to make it live). */
function seo_restore(int $revisionId): ?array
{
    $rev = seo_revision_get($revisionId);
    if (!$rev) return null;
    $data = seo_decode($rev['data_json']) ?? [];
    db_update('seo_items', [
        'draft_json' => seo_json($data), 'updated_at' => date('Y-m-d H:i:s'), 'updated_by' => mb_substr(seo_actor(), 0, 30), 'deleted_at' => null,
    ], ['id' => $rev['item_id']]);
    seo_revision((int) $rev['item_id'], 'restore', $data, 'Version from ' . date('M j, Y g:i A', strtotime($rev['created_at'])) . ' put back as the draft');
    return $rev;
}

// ---------------------------------------------------------------------------
// The live file: everything published, in one place, for the renderer
// ---------------------------------------------------------------------------

function seo_live_file(): string
{
    return data_dir() . '/seo/live.json';
}

/**
 * Everything that is published (or, with $drafts, everything as saved in the drafts:
 * the preview). Shape: ['pages' => [file => data], 'blogs' => [key => data],
 * 'code' => [key => data], 'settings' => ['site' => ..., 'tracking' => ..., 'schema' => ...],
 * 'published' => [kind/key => true]].
 */
function seo_snapshot_from_db(bool $drafts = false): array
{
    $snap = ['v' => time(), 'pages' => [], 'blogs' => [], 'code' => [], 'settings' => [], 'meta' => []];
    $rows = db()->query('SELECT kind, item_key, draft_json, live_json, published_at, updated_at FROM seo_items WHERE deleted_at IS NULL')->fetchAll();
    foreach ($rows as $r) {
        $json = $drafts ? $r['draft_json'] : $r['live_json'];
        if ($json === null) continue;
        $data = seo_decode($json);
        if ($data === null) continue;
        $kind = $r['kind'];
        $key = $r['item_key'];
        if ($kind === 'page' && seo_page_exists($key)) $snap['pages'][$key] = seo_merge('page', '', $data);
        elseif ($kind === 'blog') $snap['blogs'][$key] = seo_merge('blog', '', $data);
        elseif ($kind === 'code') $snap['code'][$key] = seo_merge('code', '', $data);
        elseif ($kind === 'settings' && in_array($key, ['site', 'tracking', 'schema', 'schema_pages'], true)) $snap['settings'][$key] = seo_merge('settings', $key, $data);
        $snap['meta'][$kind . '/' . $key] = ['published_at' => $r['published_at'], 'updated_at' => $r['updated_at']];
    }
    return $snap;
}

/** Write the live file (after every publish). False when it can't be written. */
function seo_live_rebuild(): bool
{
    $snap = seo_snapshot_from_db(false);
    $file = seo_live_file();
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0750, true);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $json = seo_json($snap);
    if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

/** What the site shows now: the live file, or (first visit after an upgrade) built from the database. */
function seo_live(): array
{
    static $snap = null;
    if ($snap !== null) return $snap;
    $file = seo_live_file();
    $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($data)) {
        try {
            if (db_configured()) {
                seo_live_rebuild();
                $data = seo_snapshot_from_db(false);
            }
        } catch (Throwable $e) {
            $data = null;
        }
    }
    $snap = is_array($data) ? $data : [];
    $snap += ['pages' => [], 'blogs' => [], 'code' => [], 'settings' => [], 'meta' => []];
    return $snap;
}

/** A settings group from a snapshot, merged over its defaults. */
function seo_setting(array $snap, string $key): array
{
    return seo_merge('settings', $key, $snap['settings'][$key] ?? []);
}

// ---------------------------------------------------------------------------
// Addresses
// ---------------------------------------------------------------------------

/** The site's full address without a trailing slash, e.g. "https://alibiwiltonmanor.com". */
function seo_site_url(array $site): string
{
    $url = rtrim(trim((string) ($site['site_url'] ?? '')), '/');
    if ($url !== '' && preg_match('#^https?://#i', $url)) return $url;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^a-z0-9.:\-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return ($https ? 'https://' : 'http://') . $host . rtrim(site_base(), '/');
}

/** A site path or image ("images/x.webp", "/blog/x", "https://...") as a full address. */
function seo_abs(string $siteUrl, string $path): string
{
    $path = trim($path);
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    if (strpos($path, '//') === 0) return 'https:' . $path;
    return $siteUrl . '/' . ltrim($path, '/');
}

/** Is this a link a page may use? Web addresses, site paths, mailto: and tel:. Never javascript: or data:. */
function seo_safe_url(string $url): bool
{
    $url = trim($url);
    if ($url === '') return false;
    if (preg_match('#^(https?:|mailto:|tel:)#i', $url)) return true;
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) return false; // any other scheme
    return !preg_match('#[\x00-\x1f]#', $url);
}

function seo_blog_slug_taken(string $slug, string $exceptKey, array $blogs): bool
{
    foreach ($blogs as $key => $b) {
        if ($key !== $exceptKey && ($b['slug'] ?? '') === $slug) return true;
    }
    return false;
}

/** Why a slug can't be used ('' when it's fine). $exceptFile is the page being changed. */
function seo_slug_problem(string $slug, string $exceptFile = ''): string
{
    if ($slug === '') return '';
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) return 'Use only lowercase letters, numbers and dashes (like "private-parties").';
    if (strlen($slug) > 80) return 'Keep the address under 80 characters.';
    if (in_array($slug, SEO_RESERVED_SLUGS, true)) return '"' . $slug . '" is used by the website itself. Pick another.';
    foreach (seo_pages() as $file => $p) {
        if ($file !== $exceptFile && seo_default_slug($file) === $slug) return 'Another page already lives at /' . $slug . '.';
    }
    if (file_exists(SEO_SITE_DIR . '/' . $slug) && !is_file(SEO_SITE_DIR . '/' . $slug . '.html')) return 'A folder or file of the website is already called "' . $slug . '".';
    return '';
}

// ---------------------------------------------------------------------------
// Tracking codes
// ---------------------------------------------------------------------------

/** key => [label, help, pattern, placeholder, group] */
function seo_tracking_fields(): array
{
    return [
        'ga4'        => ['Google Analytics 4', 'Measurement ID from GA4 → Admin → Data streams.', '/^G-[A-Z0-9]{4,15}$/', 'G-XXXXXXXXXX', 'Analytics'],
        'gtm'        => ['Google Tag Manager', 'Container ID. Adds the GTM script in the head and its noscript right after <body>.', '/^GTM-[A-Z0-9]{4,12}$/', 'GTM-XXXXXXX', 'Analytics'],
        'meta_pixel' => ['Facebook / Meta Pixel', 'Pixel (dataset) ID from Meta Events Manager. Sends PageView on every page.', '/^\d{8,20}$/', '1234567890123456', 'Ad pixels'],
        'tiktok'     => ['TikTok Pixel', 'Pixel ID from TikTok Events Manager. Sends a page view on every page.', '/^[A-Z0-9]{10,30}$/', 'CXXXXXXXXXXXXXXXXXXX', 'Ad pixels'],
        'linkedin'   => ['LinkedIn Insight Tag', 'Partner ID from LinkedIn Campaign Manager → Insight Tag.', '/^\d{4,12}$/', '1234567', 'Ad pixels'],
        'gsc'        => ['Google Search Console', 'The content="…" value of the HTML-tag verification (you can paste the whole <meta> tag).', '/^[A-Za-z0-9_\-]{10,100}$/', 'abc123…', 'Verification'],
        'bing'       => ['Bing Webmaster Tools', 'The msvalidate.01 value (or paste the whole <meta> tag).', '/^[A-Za-z0-9]{10,64}$/', '0123456789ABCDEF…', 'Verification'],
        'fb_domain'  => ['Facebook domain verification', 'The facebook-domain-verification value from Meta Business settings.', '/^[a-z0-9]{10,64}$/', 'abc123…', 'Verification'],
        'pinterest'  => ['Pinterest', 'The p:domain_verify value.', '/^[a-f0-9]{10,64}$/', '0123abcd…', 'Verification'],
    ];
}

/** A pasted value cleaned up: a whole <meta … content="X"> tag or a script with the ID → just the ID. */
function seo_tracking_clean(string $key, string $value): string
{
    $v = trim($value);
    if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $v, $m)) $v = $m[1];
    if ($key === 'ga4' && preg_match('/G-[A-Z0-9]{4,15}/i', $v, $m)) $v = strtoupper($m[0]);
    if ($key === 'gtm' && preg_match('/GTM-[A-Z0-9]{4,12}/i', $v, $m)) $v = strtoupper($m[0]);
    if ($key === 'meta_pixel' && preg_match("/fbq\(\s*'init'\s*,\s*'(\d+)'/", $v, $m)) $v = $m[1];
    if ($key === 'tiktok' && preg_match("/ttq\.load\(\s*'([A-Z0-9]+)'/i", $v, $m)) $v = $m[1];
    if ($key === 'linkedin' && preg_match('/partner_id\s*=\s*"(\d+)"/', $v, $m)) $v = $m[1];
    return trim($v);
}

/** The tags for the tracking codes: ['head' => html, 'body_start' => html, 'body_end' => html]. */
function seo_tracking_tags(array $t): array
{
    $on = function ($k) use ($t) {
        $v = trim((string) ($t[$k] ?? ''));
        return $v !== '' && !in_array($k, (array) ($t['off'] ?? []), true) && preg_match(seo_tracking_fields()[$k][2], $v) ? $v : '';
    };
    $out = ['head' => '', 'body_start' => '', 'body_end' => ''];
    $e = 'seo_h';

    foreach (['gsc' => 'google-site-verification', 'bing' => 'msvalidate.01', 'fb_domain' => 'facebook-domain-verification', 'pinterest' => 'p:domain_verify'] as $k => $name) {
        if ($v = $on($k)) $out['head'] .= '<meta name="' . $name . '" content="' . $e($v) . '">' . "\n";
    }
    if ($id = $on('gtm')) {
        $out['head'] .= "<!-- Google Tag Manager -->\n<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . $id . "');</script>\n";
        $out['body_start'] .= '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $id . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>' . "\n";
    }
    if ($id = $on('ga4')) {
        $out['head'] .= "<!-- Google Analytics 4 -->\n<script async src=\"https://www.googletagmanager.com/gtag/js?id=" . $id . "\"></script>\n<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . $id . "');</script>\n";
    }
    if ($id = $on('meta_pixel')) {
        $out['head'] .= "<!-- Meta Pixel -->\n<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','" . $id . "');fbq('track','PageView');</script>\n"
            . '<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id=' . $id . '&amp;ev=PageView&amp;noscript=1"></noscript>' . "\n";
    }
    if ($id = $on('tiktok')) {
        $out['head'] .= "<!-- TikTok Pixel -->\n<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=[\"page\",\"track\",\"identify\",\"instances\",\"debug\",\"on\",\"off\",\"once\",\"ready\",\"alias\",\"group\",\"enableCookie\",\"disableCookie\",\"holdConsent\",\"revokeConsent\",\"grantConsent\"],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var r=\"https://analytics.tiktok.com/i18n/pixel/events.js\",o=n&&n.partner;ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};n=document.createElement(\"script\");n.type=\"text/javascript\",n.async=!0,n.src=r+\"?sdkid=\"+e+\"&lib=\"+t;e=document.getElementsByTagName(\"script\")[0];e.parentNode.insertBefore(n,e)};ttq.load('" . $id . "');ttq.page();}(window,document,'ttq');</script>\n";
    }
    if ($id = $on('linkedin')) {
        $out['body_end'] .= "<!-- LinkedIn Insight Tag -->\n<script>_linkedin_partner_id=\"" . $id . "\";window._linkedin_data_partner_ids=window._linkedin_data_partner_ids||[];window._linkedin_data_partner_ids.push(_linkedin_partner_id);</script>\n<script>(function(l){if(!l){window.lintrk=function(a,b){window.lintrk.q.push([a,b])};window.lintrk.q=[]}var s=document.getElementsByTagName(\"script\")[0];var b=document.createElement(\"script\");b.type=\"text/javascript\";b.async=true;b.src=\"https://snap.licdn.com/li.lms-analytics/insight.min.js\";s.parentNode.insertBefore(b,s);})(window.lintrk);</script>\n"
            . '<noscript><img height="1" width="1" style="display:none;" alt="" src="https://px.ads.linkedin.com/collect/?pid=' . $id . '&amp;fmt=gif"></noscript>' . "\n";
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Custom code snippets
// ---------------------------------------------------------------------------

/** Where a snippet can be aimed: page files, plus "blog" for the blog list and every post. */
function seo_code_targets(): array
{
    $out = [];
    foreach (seo_pages() as $file => $p) $out[$file] = $p['label'] . ' (' . ($file === 'index.html' ? '/' : '/' . $file) . ')';
    $out['blog'] = 'Blog (list and every post)';
    return $out;
}

/** Does this snippet run on $target (a page file or "blog")? */
function seo_code_applies(array $c, string $target): bool
{
    if (empty($c['enabled']) || trim((string) $c['code']) === '') return false;
    $targets = (array) ($c['targets'] ?? []);
    if (($c['scope'] ?? 'all') === 'only') return in_array($target, $targets, true);
    if (($c['scope'] ?? 'all') === 'except') return !in_array($target, $targets, true);
    return true;
}

/** The snippets for a page, by location: ['head' => html, ...]. Empty in safe mode. */
function seo_code_for(array $snap, string $target): array
{
    $out = array_fill_keys(array_keys(SEO_CODE_LOCATIONS), '');
    if (!empty(seo_setting($snap, 'site')['safe_mode'])) return $out;
    foreach ($snap['code'] as $key => $c) {
        if (!seo_code_applies($c, $target)) continue;
        $loc = isset($out[$c['location']]) ? $c['location'] : 'head';
        $name = str_replace('--', '-', (string) $c['name']);
        $out[$loc] .= "<!-- SEO panel: " . $name . " -->\n" . trim((string) $c['code']) . "\n";
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Structured data
// ---------------------------------------------------------------------------

function seo_ld(array $data): string
{
    // < > & as <…: nothing typed into a field can end or confuse the script element.
    return '<script type="application/ld+json">' . (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

/** Hand-written JSON-LD (one object, a list, or several objects one after another) → script tags; '' if it isn't valid JSON. */
function seo_ld_custom(string $json): string
{
    $json = trim($json);
    if ($json === '') return '';
    $data = json_decode($json, true);
    if (!is_array($data)) return '';
    return seo_ld($data);
}

/** Is this hand-written JSON-LD valid? '' when fine, else the reason. */
function seo_json_problem(string $json): string
{
    $json = trim($json);
    if ($json === '') return '';
    json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) return 'The custom schema isn\'t valid JSON (' . json_last_error_msg() . '). Check commas, quotes and brackets.';
    $data = json_decode($json, true);
    if (!is_array($data)) return 'The custom schema must be a JSON object, like {"@context": "https://schema.org", "@type": "Event", …}.';
    return '';
}

/**
 * Schema code as the team pasted it (JSON, or one or more <script type="application/ld+json">
 * blocks) → [JSON to keep, problem or '']. Several blocks become one list.
 */
function seo_schema_clean(string $code): array
{
    [$json, $problem] = seo_schema_clean_raw($code);
    return [$json, str_replace('The custom schema ', 'The schema code ', $problem)];
}

function seo_schema_clean_raw(string $code): array
{
    $code = trim(preg_replace('/<!--.*?-->/s', '', str_replace("\r\n", "\n", $code)));
    if ($code === '') return ['', 'Paste the schema code first.'];
    if (stripos($code, '<script') !== false) {
        if (!preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $code, $m) || !$m[1]) return ['', 'The code has a <script> tag that isn\'t closed with </script>.'];
        $parts = array_values(array_filter(array_map('trim', $m[1]), fn($x) => $x !== ''));
        if (!$parts) return ['', 'The <script> tags are empty.'];
        foreach ($parts as $i => $part) {
            if ($p = seo_json_problem($part)) return ['', (count($parts) > 1 ? 'Block ' . ($i + 1) . ': ' : '') . $p];
        }
        $code = count($parts) === 1 ? $parts[0] : '[' . implode(",\n", $parts) . ']';
    }
    if ($p = seo_json_problem($code)) return ['', $p];
    $data = json_decode($code, true);
    if (!seo_schema_types($code)) return ['', 'This doesn\'t look like schema: it needs an "@type", like {"@context": "https://schema.org", "@type": "Event", …}.'];
    return [(string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ''];
}

/** The @type names in a piece of JSON-LD (objects, lists and @graph), e.g. ['Event', 'Offer']: top level only. */
function seo_schema_types(string $json): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) return [];
    $items = array_is_list($data) ? $data : (isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : [$data]);
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it) || !isset($it['@type'])) continue;
        foreach ((array) $it['@type'] as $t) if (is_string($t) && $t !== '') $out[] = $t;
    }
    return array_values(array_unique($out));
}

/** The pasted schema entries that go on a page ('index.html', 'blog', …): JSON strings. */
function seo_schema_entries_for(array $snap, string $target): array
{
    $out = [];
    foreach ((array) (seo_setting($snap, 'schema_pages')['entries'] ?? []) as $e) {
        if (!is_array($e) || empty($e['on']) || trim((string) ($e['code'] ?? '')) === '') continue;
        $page = (string) ($e['page'] ?? '');
        if ($page === 'all' || ($target !== '' && $page === $target)) $out[] = (string) $e['code'];
    }
    return $out;
}

/** Organization (as the chosen business type) and WebSite schema. */
function seo_schema_org(array $s, string $siteUrl): array
{
    $out = [];
    if (!empty($s['org_on'])) {
        $org = [
            '@context' => 'https://schema.org', '@type' => $s['org_type'] ?: 'Organization',
            '@id' => $siteUrl . '/#organization',
            'name' => $s['org_name'], 'url' => $s['org_url'] ?: $siteUrl . '/',
        ];
        if ($s['org_alt'] !== '') $org['alternateName'] = $s['org_alt'];
        if ($s['org_logo'] !== '') $org['logo'] = seo_abs($siteUrl, $s['org_logo']);
        if ($s['org_image'] !== '') $org['image'] = seo_abs($siteUrl, $s['org_image']);
        if ($s['org_phone'] !== '') $org['telephone'] = $s['org_phone'];
        if ($s['org_email'] !== '') $org['email'] = $s['org_email'];
        if ($s['org_street'] !== '' || $s['org_city'] !== '') {
            $org['address'] = array_filter([
                '@type' => 'PostalAddress', 'streetAddress' => $s['org_street'], 'addressLocality' => $s['org_city'],
                'addressRegion' => $s['org_region'], 'postalCode' => $s['org_postal'], 'addressCountry' => $s['org_country'],
            ]);
        }
        if (is_numeric($s['org_lat']) && is_numeric($s['org_lng'])) $org['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $s['org_lat'], 'longitude' => (float) $s['org_lng']];
        $local = !in_array($org['@type'], ['Organization', 'Corporation'], true);
        if ($local && $s['org_price'] !== '') $org['priceRange'] = $s['org_price'];
        if ($local && $s['org_cuisine'] !== '' && in_array($org['@type'], ['BarOrPub', 'Restaurant', 'NightClub', 'FoodEstablishment'], true)) $org['servesCuisine'] = $s['org_cuisine'];
        $hours = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $s['org_hours']))));
        if ($local && $hours) $org['openingHours'] = count($hours) === 1 ? $hours[0] : $hours;
        $same = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $s['org_same_as'])), 'seo_safe_url'));
        if ($same) $org['sameAs'] = $same;
        $out[] = $org;
    }
    if (!empty($s['website_on'])) {
        $out[] = ['@context' => 'https://schema.org', '@type' => 'WebSite', '@id' => $siteUrl . '/#website', 'name' => $s['website_name'] ?: $s['org_name'], 'url' => $siteUrl . '/',
            'publisher' => ['@id' => $siteUrl . '/#organization']];
    }
    return $out;
}

function seo_schema_breadcrumbs(array $crumbs): array
{
    $items = [];
    foreach (array_values($crumbs) as $i => [$name, $url]) {
        $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
}

function seo_schema_faq(array $faq): ?array
{
    $q = [];
    foreach ($faq as $f) {
        $question = trim((string) ($f['q'] ?? ''));
        $answer = trim((string) ($f['a'] ?? ''));
        if ($question === '' || $answer === '') continue;
        $q[] = ['@type' => 'Question', 'name' => $question, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => seo_text(seo_md($answer))]];
    }
    return $q ? ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $q] : null;
}

// ---------------------------------------------------------------------------
// Simple text formatting for blog posts and FAQ answers
// ---------------------------------------------------------------------------

/**
 * A little Markdown: blank line = new paragraph, "- " lists, "1. " numbered lists,
 * **bold**, *italic*, [link text](address). Everything else is escaped.
 */
function seo_md(string $text): string
{
    $text = str_replace("\r\n", "\n", trim($text));
    if ($text === '') return '';
    $out = '';
    foreach (preg_split('/\n{2,}/', $text) as $para) {
        $lines = explode("\n", trim($para));
        if (preg_match('/^\s*[-*] /', $lines[0]) && count(preg_grep('/^\s*[-*] /', $lines)) === count($lines)) {
            $out .= '<ul>' . implode('', array_map(fn($l) => '<li>' . seo_md_inline(preg_replace('/^\s*[-*] /', '', $l)) . '</li>', $lines)) . '</ul>';
        } elseif (preg_match('/^\s*\d+[.)] /', $lines[0]) && count(preg_grep('/^\s*\d+[.)] /', $lines)) === count($lines)) {
            $out .= '<ol>' . implode('', array_map(fn($l) => '<li>' . seo_md_inline(preg_replace('/^\s*\d+[.)] /', '', $l)) . '</li>', $lines)) . '</ol>';
        } else {
            $out .= '<p>' . implode('<br>', array_map('seo_md_inline', $lines)) . '</p>';
        }
    }
    return $out;
}

function seo_md_inline(string $s): string
{
    $s = seo_h($s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!seo_safe_url($url)) return $m[1];
        $ext = preg_match('#^https?://#i', $url) && !seo_is_own_url($url);
        return '<a href="' . seo_h($url) . '"' . ($ext ? ' target="_blank" rel="noopener"' : '') . '>' . $m[1] . '</a>';
    }, $s);
    $s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $s);
    return $s;
}

/** Does a full address point at this website? */
function seo_is_own_url(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $own = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $own = preg_replace('/:\d+$/', '', $own);
    $host = preg_replace('/^www\./', '', $host);
    return $host !== '' && ($host === preg_replace('/^www\./', '', $own) || $host === 'alibiwiltonmanor.com');
}

/** Words in a post, for "x min read". */
function seo_word_count(array $b): int
{
    $text = $b['intro'] . ' ';
    foreach ((array) $b['blocks'] as $blk) $text .= ' ' . ($blk['text'] ?? '') . ' ' . ($blk['items'] ?? '');
    return str_word_count(strip_tags($text));
}

// ---------------------------------------------------------------------------
// Checks: what the panel warns about
// ---------------------------------------------------------------------------

/** Length checks shared by pages and posts: [min good, max good]. */
const SEO_TITLE_LEN = [30, 60];
const SEO_DESC_LEN = [70, 160];

/**
 * Problems with a page's SEO, as it would be with $p (its draft, or what's live):
 * [['crit'|'warn'|'info', 'message'], ...]. $all = every page's effective title and description, to spot duplicates.
 */
function seo_check_page(string $file, array $p, array $all = []): array
{
    $info = seo_pages()[$file] ?? ['title' => '', 'description' => ''];
    $html = seo_page_html($file);
    $issues = [];
    $title = $p['title'] !== '' ? $p['title'] : $info['title'];
    $desc = $p['description'] !== '' ? $p['description'] : $info['description'];
    seo_check_len($issues, 'Meta title', $title, SEO_TITLE_LEN);
    seo_check_len($issues, 'Meta description', $desc, SEO_DESC_LEN);
    foreach ($all as $other => [$t, $d]) {
        if ($other === $file) continue;
        if ($t !== '' && mb_strtolower($t) === mb_strtolower($title)) $issues[] = ['warn', 'Same meta title as ' . (seo_pages()[$other]['label'] ?? $other) . '. Every page should have its own.'];
        if ($d !== '' && mb_strtolower($d) === mb_strtolower($desc)) $issues[] = ['warn', 'Same meta description as ' . (seo_pages()[$other]['label'] ?? $other) . '.'];
    }
    seo_check_outline($issues, seo_outline($html, $p['headings']));
    if (!$p['index']) $issues[] = ['warn', 'Set to noindex: Google will drop this page from search results.'];
    if (!$p['follow']) $issues[] = ['info', 'Set to nofollow: search engines won\'t follow the links on this page.'];
    if ($p['canonical'] !== '' && !preg_match('#^https?://#i', $p['canonical'])) $issues[] = ['warn', 'The canonical URL should be a full address starting with https://.'];
    if ($p['canonical'] !== '' && preg_match('#^https?://#i', $p['canonical']) && !seo_is_own_url($p['canonical'])) $issues[] = ['info', 'The canonical URL points at another website: this page won\'t rank on its own.'];
    if ($problem = seo_slug_problem($p['slug'] === seo_default_slug($file) ? '' : $p['slug'], $file)) $issues[] = ['crit', 'URL slug: ' . $problem];
    if ($problem = seo_json_problem($p['schema_custom'])) $issues[] = ['crit', $problem];
    $noAlt = seo_images_without_alt($html);
    if ($noAlt) $issues[] = ['info', plural_s($noAlt, 'image has', 'images have') . ' no alt text on this page (ask the Software Team to add it).'];
    foreach ($p['faq'] as $i => $f) {
        if (trim((string) ($f['q'] ?? '')) === '' xor trim((string) ($f['a'] ?? '')) === '') $issues[] = ['warn', 'FAQ ' . ($i + 1) . ' needs both a question and an answer.'];
    }
    return $issues;
}

function plural_s(int $n, string $one, string $many): string
{
    return $n . ' ' . ($n === 1 ? $one : $many);
}

function seo_check_len(array &$issues, string $what, string $value, array $range): void
{
    $n = mb_strlen(trim($value));
    if ($n === 0) $issues[] = ['crit', $what . ' is missing.'];
    elseif ($n < $range[0]) $issues[] = ['warn', $what . ' is short (' . $n . ' characters; aim for ' . $range[0] . '–' . $range[1] . ').'];
    elseif ($n > $range[1]) $issues[] = ['warn', $what . ' is long (' . $n . ' characters): Google cuts it off after about ' . $range[1] . '.'];
}

/** Heading checks: exactly one H1, and no jumps (an H2 followed by an H4). */
function seo_check_outline(array &$issues, array $outline): void
{
    $h1 = count(array_filter($outline, fn($h) => $h['level'] === 1));
    if ($h1 === 0) $issues[] = ['crit', 'No H1 heading. Each page needs exactly one H1 saying what it is about.'];
    if ($h1 > 1) $issues[] = ['warn', $h1 . ' H1 headings. Keep one H1 and make the others H2.'];
    $prev = 0;
    $jumps = [];
    foreach ($outline as $h) {
        if ($prev && $h['level'] > $prev + 1) $jumps[] = '"' . mb_strimwidth($h['text'], 0, 40, '…') . '" (H' . $prev . ' → H' . $h['level'] . ')';
        $prev = $h['level'];
    }
    if ($jumps) $issues[] = ['info', 'Heading levels skip a step at ' . implode(', ', array_slice($jumps, 0, 3)) . (count($jumps) > 3 ? ' and ' . (count($jumps) - 3) . ' more' : '') . '.'];
    $empty = count(array_filter($outline, fn($h) => $h['text'] === '' || $h['text'] === '0'));
    if ($empty) $issues[] = ['info', plural_s($empty, 'heading has', 'headings have') . ' no words of their own (filled in by a script or a number).'];
}

function seo_images_without_alt(string $html): int
{
    preg_match_all('#<img\b[^>]*>#i', $html, $m);
    return count(array_filter($m[0], fn($tag) => !preg_match('/\salt\s*=/i', $tag)));
}

/** Problems with a blog post. */
function seo_check_blog(string $key, array $b, array $blogs = []): array
{
    $issues = [];
    if (trim($b['title']) === '') $issues[] = ['crit', 'The post needs a title.'];
    if ($b['slug'] === '') $issues[] = ['crit', 'The post needs a URL slug.'];
    elseif (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $b['slug'])) $issues[] = ['crit', 'The URL slug may only use lowercase letters, numbers and dashes.'];
    elseif (seo_blog_slug_taken($b['slug'], $key, $blogs)) $issues[] = ['crit', 'Another post already uses the address /blog/' . $b['slug'] . '.'];
    seo_check_len($issues, 'Meta title', $b['meta_title'] !== '' ? $b['meta_title'] : $b['title'], SEO_TITLE_LEN);
    seo_check_len($issues, 'Meta description', $b['meta_description'] !== '' ? $b['meta_description'] : $b['excerpt'], SEO_DESC_LEN);
    if ($b['featured_image'] === '') $issues[] = ['warn', 'No featured image: posts with a picture get far more clicks and shares.'];
    elseif (trim($b['image_alt']) === '') $issues[] = ['warn', 'The featured image needs alt text (describe the picture for search engines and screen readers).'];
    if ($b['published_date'] === '') $issues[] = ['info', 'No published date: today\'s date is used when you publish.'];
    $outline = [['level' => 1, 'text' => $b['h1'] !== '' ? $b['h1'] : $b['title']]];
    $words = seo_word_count($b);
    $links = 0;
    foreach ((array) $b['blocks'] as $i => $blk) {
        $type = $blk['type'] ?? '';
        if ($type === 'h2' || $type === 'h3') $outline[] = ['level' => (int) $type[1], 'text' => trim((string) ($blk['text'] ?? ''))];
        if ($type === 'image' && trim((string) ($blk['src'] ?? '')) !== '' && trim((string) ($blk['alt'] ?? '')) === '') $issues[] = ['warn', 'Image in section ' . ($i + 1) . ' has no alt text.'];
        if (in_array($type, ['text', 'list'], true)) $links += preg_match_all('/\]\((?!https?:\/\/)[^)]+\)/', ($blk['text'] ?? '') . ($blk['items'] ?? ''));
    }
    $links += preg_match_all('/\]\((?!https?:\/\/)[^)]+\)/', $b['intro']);
    if (count(array_filter($outline, fn($h) => $h['level'] === 2)) === 0) $issues[] = ['warn', 'Add at least one H2 subheading to break the post into sections.'];
    seo_check_outline($issues, $outline);
    if ($words < 300) $issues[] = ['info', 'The post has about ' . $words . ' words. Posts of 600+ words usually rank better.'];
    if ($links === 0) $issues[] = ['info', 'No internal links yet. Link to the menu, events or other posts (use "Insert link").'];
    if ($problem = seo_json_problem($b['schema_custom'])) $issues[] = ['crit', $problem];
    foreach ($b['faq'] as $i => $f) {
        if (trim((string) ($f['q'] ?? '')) === '' xor trim((string) ($f['a'] ?? '')) === '') $issues[] = ['warn', 'FAQ ' . ($i + 1) . ' needs both a question and an answer.'];
    }
    return $issues;
}

/** Each page's effective [title, description] (from $pages = file => data), to spot duplicates. */
function seo_titles(array $pages): array
{
    $out = [];
    foreach (seo_pages() as $file => $info) {
        $p = $pages[$file] ?? seo_defaults('page');
        $out[$file] = [$p['title'] !== '' ? $p['title'] : $info['title'], $p['description'] !== '' ? $p['description'] : $info['description']];
    }
    return $out;
}
