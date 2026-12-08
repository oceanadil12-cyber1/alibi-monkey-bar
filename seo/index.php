<?php
/**
 * SEO & Marketing panel: /seo/
 *
 * Where the Marketing and Software teams manage the website's SEO without editing files:
 *   Pages & SEO           meta title and description, URL slug, canonical, robots, Open Graph,
 *                         headings (H1–H6), FAQs and schema of every page
 *   Blog posts            the blog, written with a fixed SEO template
 *   Images                uploads for posts and social sharing
 *   Tracking & analytics  GA4, GTM, Search Console, Meta / TikTok / LinkedIn pixels...
 *   Custom code           head / body start / footer / body end snippets, site-wide or per page
 *   Schema                Organization and WebSite structured data
 *   Change history        every version of everything, with preview and restore
 *   Settings              site address, redirects, robots.txt, blog, permissions, safe mode
 *
 * Everything is saved as a draft first, can be previewed, and goes live only when
 * published (api/seo-lib.php). Sign-in: the owner "admin", or a team account with the
 * Admin, Software Team or Marketing role (Admin → Team accounts).
 *
 *   /seo/?page=pages&file=about.html      a section (and an item in it)
 *   /seo/?preview=page&file=about.html    preview (GET: saved drafts; POST: the form as typed)
 *   /seo/?api=upload | media | links      JSON for the editor (signed in only)
 */
define('ADMIN', true);     // lets the admin panel's helpers load
define('SEO_PANEL', true);

// /seo without the trailing slash: go to /seo/ (the panel's links and its cookie belong to that folder).
$requested = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($requested !== '' && substr($requested, -1) !== '/' && substr($requested, -9) !== 'index.php') {
    header('Location: /' . ltrim($requested, '/\\') . '/' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
    exit;
}

require_once __DIR__ . '/../api/lib.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/team-users.php';
require_once __DIR__ . '/../api/seo-site.php';
require_once __DIR__ . '/../admin/inc/store.php';
require_once __DIR__ . '/../admin/inc/ui.php';
require_once __DIR__ . '/../admin/inc/auth.php';   // the CSRF token helpers

define('ADMIN_BASE', rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/seo/index.php'), '/\\') . '/');
define('SITE_BASE', rtrim(dirname(rtrim(ADMIN_BASE, '/')), '/\\') . '/');

require_once __DIR__ . '/inc/core.php';

$isPreview = isset($_GET['preview']);
seo_send_headers($isPreview);

if (!team_password_set()) {
    seo_render_bare('Switched off', '<div class="login"><h1>The panel is switched off</h1><p class="muted">Set <code>admin_password</code> in <code>api/config.php</code> first (see the admin panel).</p></div>');
}

seo_session_start();

try {
    db();
    if (db_missing_tables(db())) db_ensure_schema(db(), true);
} catch (Throwable $e) {
    if (isset($_GET['api'])) send_json(['ok' => false, 'error' => 'The database can\'t be reached right now.'], 503);
    seo_render_bare('Database', '<div class="login"><h1>The database can\'t be reached</h1><p class="muted">The SEO panel keeps everything in the website\'s database. Open the <a href="' . h(SITE_BASE) . 'admin/">admin panel</a> to connect it, then come back. The website itself keeps working.</p></div>');
}

// ----- JSON for the editor -----
if (isset($_GET['api'])) {
    if (!seo_signed_in(false)) send_json(['ok' => false, 'signedOut' => true], 401);
    require __DIR__ . '/inc/api.php';
    seo_api((string) $_GET['api']);
}

if (!seo_signed_in()) seo_login();

if (is_post() && isset($_POST['logout'])) {
    require_csrf();
    seo_logout();
}

// ----- Previews (open in a new tab) -----
if ($isPreview) {
    require __DIR__ . '/inc/preview.php';
    seo_preview((string) $_GET['preview']);
}

$page = get_choice('page', seo_nav_pages(), 'dashboard');
require __DIR__ . '/inc/pages/' . $page . '.php';
call_user_func('seo_page_' . $page);
