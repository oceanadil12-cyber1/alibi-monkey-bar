<?php
/**
 * The SEO & Marketing panel's shell: sign-in, who may do what, the page layout and
 * the form pieces every section uses. Loaded by seo/index.php only.
 *
 * It borrows the admin panel's helpers (admin/inc/ui.php: h(), icon(), card(), flash();
 * admin/inc/auth.php: the CSRF token; admin/inc/store.php: the activity log) and its
 * stylesheet, so both panels look and behave the same.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

const SEO_IDLE_SECONDS = 43200; // signed out after 12 hours without a click
const SEO_PANEL_ROLES = ['admin', 'developer', 'marketing'];

/** [page, label, icon, who (''= everyone in the panel, 'tech' = Admin and Software Team)] */
const SEO_NAV = [
    ['Overview', [
        ['dashboard', 'Dashboard', 'home', ''],
    ]],
    ['Content', [
        ['pages', 'Pages & SEO', 'list', ''],
        ['blog', 'Blog posts', 'book', ''],
        ['media', 'Images', 'download', ''],
    ]],
    ['Marketing', [
        ['tracking', 'Tracking & analytics', 'chart', ''],
        ['code', 'Custom code', 'edit', ''],
        ['schema', 'Schema', 'sliders', ''],
    ]],
    ['System', [
        ['history', 'Change history', 'clock', ''],
        ['settings', 'Settings', 'lock', ''],
        ['help', 'How to use', 'info', ''],
    ]],
];

function seo_nav_pages(): array
{
    $out = [];
    foreach (SEO_NAV as [, $links]) foreach ($links as [$p]) $out[] = $p;
    return $out;
}

function seo_nav_label(string $page): string
{
    foreach (SEO_NAV as [, $links]) foreach ($links as [$p, $label]) if ($p === $page) return $label;
    return 'SEO';
}

// ---------------------------------------------------------------------------
// Sign-in
// ---------------------------------------------------------------------------

function seo_send_headers(bool $allowFrame = false): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: ' . ($allowFrame ? 'SAMEORIGIN' : 'DENY'));
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-src 'self' https://www.youtube-nocookie.com; frame-ancestors 'self'; base-uri 'none'");
}

function seo_session_start(): void
{
    $dir = data_dir() . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string) SEO_IDLE_SECONDS);
    ini_set('session.use_strict_mode', '1');
    session_name('alibi_seo');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => ADMIN_BASE, 'httponly' => true, 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/** Signed in (as Admin, Software Team or Marketing)? A click ($touch) keeps the session alive. */
function seo_signed_in(bool $touch = true): bool
{
    if (!team_session_valid('seo', SEO_IDLE_SECONDS, SEO_PANEL_ROLES)) return false;
    if ($touch) $_SESSION['seo_seen'] = time();
    return true;
}

function seo_role(): string
{
    return (string) ($_SESSION['seo_role'] ?? '');
}

function seo_role_label(string $role = ''): string
{
    $role = $role !== '' ? $role : seo_role();
    return TEAM_ROLES[$role][0] ?? $role;
}

/**
 * What the signed-in person may do:
 *   edit          pages, headings, blog, tracking codes, schema, custom code drafts (everyone here)
 *   technical     site address, redirects, robots.txt, safe mode, the blog template (Admin, Software Team)
 *   code_publish  publish custom code and HTML blocks (Admin, Software Team; Marketing when allowed in Settings)
 *   permissions   decide whether Marketing may publish code (Admin)
 */
function seo_can(string $what): bool
{
    $role = seo_role();
    if (!in_array($role, SEO_PANEL_ROLES, true)) return false;
    switch ($what) {
        case 'technical':
            return in_array($role, ['admin', 'developer'], true);
        case 'permissions':
            return $role === 'admin';
        case 'code_publish':
            if (in_array($role, ['admin', 'developer'], true)) return true;
            return !empty(seo_setting(seo_live(), 'site')['marketing_code']);
        default:
            return true;
    }
}

/** The sign-in page (or the redirect once the password is right). Ends the request. */
function seo_login(): void
{
    $error = '';
    $username = is_string($_POST['username'] ?? null) ? mb_substr(trim($_POST['username']), 0, 30) : '';
    if (is_post() && isset($_POST['password']) && is_string($_POST['password'])) {
        if (rate_limited('seo-login', 10, 900)) {
            $error = 'Too many attempts. Please wait a few minutes and try again.';
        } elseif (!($who = team_check_login($username, $_POST['password']))) {
            admin_log('seo.login.failed', '', [], strtolower($username) ?: TEAM_OWNER);
            $error = 'That username or password isn\'t right.';
        } elseif (!in_array($who['role'], SEO_PANEL_ROLES, true)) {
            admin_log('seo.login.failed', TEAM_ROLES[$who['role']][0] . ' account: no access to the SEO panel', [], $who['username']);
            $error = 'This account can\'t open the SEO panel. Ask an admin to give it the Marketing or Software Team role.';
        } else {
            session_regenerate_id(true);
            team_session_start_as('seo', $who);
            unset($_SESSION['csrf']);
            admin_log('seo.login');
            redirect(ADMIN_BASE . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''));
        }
    }
    seo_render_bare('Sign in',
        '<form class="login" method="post">'
        . '<div class="login-logo"><img src="' . h(SITE_BASE) . 'images/logo.webp?v=2" alt="Georgie\'s Alibi Monkey Bar" height="56"></div>'
        . '<h1>SEO &amp; Marketing</h1><p class="muted">For the Marketing and Software teams. Use your team account (made in Admin → Team accounts).</p>'
        . ($error !== '' ? '<div class="flash err" role="alert">' . icon('alert', 16) . '<span>' . h($error) . '</span></div>' : '')
        . '<label class="field"><span>Username</span><input type="text" name="username" value="' . h($username) . '" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="30" required' . ($username === '' ? ' autofocus' : '') . '></label>'
        . '<label class="field"><span>Password</span><input type="password" name="password" autocomplete="current-password" required' . ($username !== '' ? ' autofocus' : '') . '></label>'
        . '<button class="btn primary block" type="submit">' . icon('lock', 16) . '<span>Sign in</span></button>'
        . '</form>');
}

function seo_logout(): void
{
    admin_log('logout', 'SEO panel');
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    session_destroy();
    redirect(ADMIN_BASE);
}

// ---------------------------------------------------------------------------
// Layout
// ---------------------------------------------------------------------------

function seo_asset(string $file): string
{
    $path = __DIR__ . '/../assets/' . $file;
    return h(ADMIN_BASE . 'assets/' . $file . '?v=' . (is_file($path) ? filemtime($path) : 0));
}

function seo_admin_asset(string $file): string
{
    $path = __DIR__ . '/../../admin/assets/' . $file;
    return h(SITE_BASE . 'admin/assets/' . $file . '?v=' . (is_file($path) ? filemtime($path) : 0));
}

function seo_head(string $title): string
{
    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><meta name="color-scheme" content="dark"><meta name="theme-color" content="#0b0b0c">'
        . '<title>' . h($title) . '</title>'
        . '<link rel="icon" type="image/png" href="' . h(SITE_BASE) . 'images/favicon-32.png?v=2">'
        . '<link rel="stylesheet" href="' . seo_admin_asset('admin.css') . '">'
        . '<link rel="stylesheet" href="' . seo_asset('seo.css') . '"></head>';
}

function seo_render_bare(string $title, string $bodyHtml): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo seo_head($title . ' · Alibi SEO') . '<body class="bare"><main class="bare-main">' . $bodyHtml . '</main></body></html>';
    exit;
}

/** A finished panel page. Ends the request. */
function seo_render(string $title, string $bodyHtml, string $active = ''): void
{
    $nav = '';
    foreach (SEO_NAV as [$group, $links]) {
        $nav .= '<div class="nav-group"><p class="nav-label">' . h($group) . '</p>';
        foreach ($links as [$page, $label, $ico]) {
            $on = $page === $active;
            $nav .= '<a class="nav-link' . ($on ? ' on' : '') . '" href="' . h(admin_url($page)) . '"' . ($on ? ' aria-current="page"' : '') . '>'
                . icon($ico, 18) . '<span>' . h($label) . '</span></a>';
        }
        $nav .= '</div>';
    }
    $safe = !empty(seo_setting(seo_live(), 'site')['safe_mode']);

    header('Content-Type: text/html; charset=utf-8');
    echo seo_head($title . ' · Alibi SEO')
        . '<body class="seo" data-csrf="' . h(admin_csrf()) . '" data-base="' . h(ADMIN_BASE) . '" data-site="' . h(SITE_BASE) . '" data-title="' . h($title . ' · Alibi SEO') . '">'
        . '<a class="skip" href="#content">Skip to content</a>'
        . '<input type="checkbox" id="navtoggle" class="navtoggle" tabindex="-1" aria-hidden="true">'
        . '<div class="shell">'
        . '<aside class="side" id="side" aria-label="Main">'
        .   '<a class="side-brand" href="' . h(admin_url()) . '"><img src="' . h(SITE_BASE) . 'images/logo.webp?v=2" alt="" height="40">'
        .   '<span><b>SEO &amp; Marketing</b><small>Georgie\'s Alibi Monkey Bar</small></span></a>'
        .   '<nav class="side-nav">' . $nav . '</nav>'
        .   '<div class="side-foot">'
        .     '<p class="side-who">' . icon('lock', 14) . '<span>Signed in as <b>' . h((string) ($_SESSION['seo_user'] ?? '')) . '</b><small>' . h(seo_role_label()) . '</small></span></p>'
        .     (in_array(seo_role(), ['admin', 'developer'], true) ? '<a class="nav-link" href="' . h(SITE_BASE) . 'admin/" target="_blank" rel="noopener">' . icon('home', 18) . '<span>Admin panel</span></a>' : '')
        .     '<a class="nav-link" href="' . h(SITE_BASE) . '" target="_blank" rel="noopener">' . icon('external', 18) . '<span>View website</span></a>'
        .     form_open(admin_url(), 'signout') . '<input type="hidden" name="logout" value="1">'
        .       '<button class="nav-link" type="submit">' . icon('logout', 18) . '<span>Sign out</span></button></form>'
        .   '</div>'
        . '</aside>'
        . '<label class="scrim" for="navtoggle"></label>'
        . '<div class="main">'
        .   '<header class="topbar">'
        .     '<label class="burger" for="navtoggle" tabindex="0" role="button" aria-label="Open menu" aria-controls="side">' . icon('menu', 22) . '</label>'
        .     '<div class="crumbs"><span>Alibi SEO</span><span class="sep">/</span><b>' . h(seo_nav_label($active)) . '</b></div>'
        .     '<span class="grow"></span>'
        .     '<a class="btn sm ghost" href="' . h(admin_url('blog', ['key' => 'new'])) . '">' . icon('plus', 15) . '<span>New blog post</span></a>'
        .     '<a class="btn sm ghost" href="' . h(SITE_BASE) . '" target="_blank" rel="noopener">' . icon('external', 15) . '<span>View website</span></a>'
        .   '</header>'
        .   '<main class="content" id="content">'
        .     ($safe ? '<div class="callout warn seo-safe">' . icon('alert', 16) . '<span><b>Safe mode is on:</b> no custom code runs on the website. Tracking codes and SEO tags still work. Switch it off under Settings.</span></div>' : '')
        .     flash_html() . $bodyHtml . '</main>'
        . '</div></div>'
        . '<div class="tip" id="tip" role="tooltip" hidden></div><div class="toasts" id="toasts" aria-live="polite"></div>'
        . ($active !== 'blog' ? '' : '<dialog class="seo-media" id="seo-media"><div class="seo-media-head"><b>Choose an image</b><span class="grow"></span>'
        .   '<label class="btn sm">' . icon('download', 15) . '<span>Upload new</span><input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-media-upload hidden></label>'
        .   '<button class="btn sm ghost" type="button" data-media-close>' . icon('x', 15) . '<span>Close</span></button></div>'
        .   '<input type="search" class="seo-media-search" placeholder="Search images" data-media-search>'
        .   '<div class="seo-media-grid" data-media-grid><p class="muted">Loading…</p></div></dialog>')
        . '<script src="' . seo_admin_asset('admin.js') . '" defer></script>'
        . '<script src="' . seo_asset('seo.js') . '" defer></script>'
        . '</body></html>';
    exit;
}

// ---------------------------------------------------------------------------
// Form pieces
// ---------------------------------------------------------------------------

/**
 * A text box. $o: hint (HTML), placeholder, len [min, max] (shows a live counter),
 * max (maxlength), type, attrs (raw), id, wide, info (tooltip text), required, disabled.
 */
function seo_input(string $name, string $label, string $value, array $o = []): string
{
    $id = $o['id'] ?? 'f-' . preg_replace('/[^a-z0-9]+/i', '-', $name);
    $len = $o['len'] ?? null;
    return '<label class="field' . (!empty($o['wide']) ? ' wide' : '') . '"><span>' . h($label) . (!empty($o['info']) ? info_tip($o['info']) : '') . '</span>'
        . '<input' . ($id !== '' ? ' id="' . h($id) . '"' : '') . ' type="' . h($o['type'] ?? 'text') . '" name="' . h($name) . '" value="' . h($value) . '"'
        . (isset($o['placeholder']) ? ' placeholder="' . h($o['placeholder']) . '"' : '')
        . ' maxlength="' . (int) ($o['max'] ?? 300) . '"'
        . ($len ? ' data-len="' . (int) $len[0] . ',' . (int) $len[1] . '"' : '')
        . (!empty($o['required']) ? ' required' : '') . (!empty($o['disabled']) ? ' disabled' : '')
        . ($o['attrs'] ?? '') . '>'
        . ($len && $id !== '' ? '<small class="len" data-len-for="' . h($id) . '"></small>' : '')
        . (!empty($o['hint']) ? '<small class="muted">' . $o['hint'] . '</small>' : '')
        . '</label>';
}

function seo_textarea(string $name, string $label, string $value, array $o = []): string
{
    $id = $o['id'] ?? 'f-' . preg_replace('/[^a-z0-9]+/i', '-', $name);
    $len = $o['len'] ?? null;
    return '<label class="field' . (!empty($o['wide']) ? ' wide' : '') . '"><span>' . h($label) . (!empty($o['info']) ? info_tip($o['info']) : '') . '</span>'
        . '<textarea' . ($id !== '' ? ' id="' . h($id) . '"' : '') . ' name="' . h($name) . '" rows="' . (int) ($o['rows'] ?? 3) . '"'
        . (isset($o['placeholder']) ? ' placeholder="' . h($o['placeholder']) . '"' : '')
        . ' maxlength="' . (int) ($o['max'] ?? 5000) . '"'
        . ($len ? ' data-len="' . (int) $len[0] . ',' . (int) $len[1] . '"' : '')
        . (!empty($o['code']) ? ' class="code" spellcheck="false" autocapitalize="off" autocomplete="off"' : '')
        . (!empty($o['md']) ? ' data-md' : '')
        . (!empty($o['disabled']) ? ' disabled' : '') . ($o['attrs'] ?? '') . '>' . h($value) . '</textarea>'
        . ($len && $id !== '' ? '<small class="len" data-len-for="' . h($id) . '"></small>' : '')
        . (!empty($o['hint']) ? '<small class="muted">' . $o['hint'] . '</small>' : '')
        . '</label>';
}

/** An on/off switch with its label and hint. */
function seo_switch(string $name, string $label, bool $on, string $hint = '', bool $disabled = false): string
{
    return '<div class="seo-switch"><label class="switch"><input type="hidden" name="' . h($name) . '" value="0"' . ($disabled ? ' disabled' : '') . '>'
        . '<input type="checkbox" name="' . h($name) . '" value="1"' . ($on ? ' checked' : '') . ($disabled ? ' disabled' : '') . ' aria-label="' . h($label) . '"><span></span></label>'
        . '<div><b>' . h($label) . '</b>' . ($hint !== '' ? '<small class="muted">' . $hint . '</small>' : '') . '</div></div>';
}

/** A drop-down. $options = value => label. */
function seo_select(string $name, string $label, array $options, string $value, array $o = []): string
{
    $out = '<label class="field' . (!empty($o['sm']) ? ' sm' : '') . '"><span>' . h($label) . (!empty($o['info']) ? info_tip($o['info']) : '') . '</span><select name="' . h($name) . '"' . ($o['attrs'] ?? '') . (!empty($o['disabled']) ? ' disabled' : '') . '>';
    foreach ($options as $v => $l) $out .= '<option value="' . h((string) $v) . '"' . ((string) $v === $value ? ' selected' : '') . '>' . h($l) . '</option>';
    return $out . '</select>' . (!empty($o['hint']) ? '<small class="muted">' . $o['hint'] . '</small>' : '') . '</label>';
}

/** An image: the address box, Upload / Choose buttons, and a thumbnail. */
function seo_image_field(string $name, string $label, string $value, string $hint = '', string $placeholder = '', bool $library = false): string
{
    // $library: offer "Choose" (reuse a picture from the Images library). Blog posts only.
    $src = $value !== '' ? (preg_match('#^https?://#i', $value) ? $value : SITE_BASE . ltrim($value, '/')) : '';
    return '<div class="field wide seo-image" data-image-field><span>' . h($label) . '</span>'
        . '<div class="seo-image-row"><span class="seo-thumb" data-image-thumb>' . ($src !== '' ? '<img src="' . h($src) . '" alt="">' : icon('download', 20)) . '</span>'
        . '<div class="seo-image-ctl"><input type="text" name="' . h($name) . '" value="' . h($value) . '" maxlength="500" placeholder="' . h($placeholder !== '' ? $placeholder : 'images/blog/picture.webp or https://…') . '" data-image-input>'
        . '<div class="btns">' . ($library ? '<button class="btn sm" type="button" data-image-choose>' . icon('search', 15) . '<span>Choose from library</span></button>' : '')
        . '<label class="btn sm">' . icon('download', 15) . '<span>Upload</span><input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-image-upload hidden></label>'
        . '<button class="btn sm ghost" type="button" data-image-clear>' . icon('x', 15) . '<span>Clear</span></button></div></div></div>'
        . ($hint !== '' ? '<small class="muted">' . $hint . '</small>' : '') . '</div>';
}

/** "Old addresses that redirect here: /about-us" under a slug field (empty when there are none). */
function seo_old_paths_note(array $paths): string
{
    if (!$paths) return '';
    return '<br>Old addresses that redirect here: ' . implode(', ', array_map(fn($p) => '<code>/' . h((string) $p) . '</code>', $paths)) . '.';
}

/** The status of an item as a badge. */
function seo_status_badge(?array $row, string $none = 'Not edited'): string
{
    switch (seo_status($row)) {
        case 'live': return badge('Live', 'good');
        case 'changed': return badge('Unpublished changes', 'warn');
        default: return $row ? badge('Draft', 'info') : badge($none, 'muted');
    }
}

/** The checks as a list. */
function seo_issues_html(array $issues, bool $okLine = true): string
{
    if (!$issues) return $okLine ? '<p class="seo-ok">' . icon('check', 16) . '<span>No problems found.</span></p>' : '';
    $order = ['crit' => 0, 'warn' => 1, 'info' => 2];
    usort($issues, fn($a, $b) => $order[$a[0]] <=> $order[$b[0]]);
    $out = '<ul class="seo-issues">';
    foreach ($issues as [$tone, $msg]) $out .= '<li class="tone-' . h($tone) . '">' . tone_icon($tone) . '<span>' . h($msg) . '</span></li>';
    return $out . '</ul>';
}

/** How many problems of each kind: "2 errors · 1 warning". */
function seo_issue_counts(array $issues): string
{
    $c = ['crit' => 0, 'warn' => 0, 'info' => 0];
    foreach ($issues as [$t]) $c[$t]++;
    if (!$c['crit'] && !$c['warn']) return badge($c['info'] ? $c['info'] . ' tip' . ($c['info'] > 1 ? 's' : '') : 'Good', $c['info'] ? 'info' : 'good');
    return ($c['crit'] ? badge(plural_s($c['crit'], 'error', 'errors'), 'crit') . ' ' : '') . ($c['warn'] ? badge(plural_s($c['warn'], 'warning', 'warnings'), 'warn') : '');
}

/**
 * The editor's action bar. $o: status ('new'|'live'|'changed'), publish (bool: may publish),
 * publish_note (why not), preview (form action URL for the preview), unpublish, delete (labels or '').
 */
function seo_actions(array $o): string
{
    $status = $o['status'] ?? 'new';
    $out = '<div class="seo-actions">';
    if (!empty($o['preview'])) {
        $out .= '<button class="btn" type="submit" name="do" value="preview" formaction="' . h($o['preview']) . '" formtarget="_blank" data-no-dirty>' . icon('external', 16) . '<span>Preview</span></button>';
    }
    $out .= '<button class="btn" type="submit" name="do" value="save">' . icon('check', 16) . '<span>Save draft</span></button>';
    if (!empty($o['publish'])) {
        $out .= '<button class="btn primary" type="submit" name="do" value="publish"' . (!empty($o['publish_confirm']) ? ' data-confirm="' . h($o['publish_confirm']) . '"' : '') . '>' . icon('flag', 16) . '<span>Publish</span></button>';
    }
    $out .= '</div>';
    if (empty($o['publish']) && !empty($o['publish_note'])) $out .= '<p class="hint">' . $o['publish_note'] . '</p>';
    $extra = '';
    if ($status === 'changed') $extra .= '<button class="btn sm ghost" type="submit" name="do" value="discard" data-confirm="Throw away the changes that aren\'t published and go back to what is live?" formnovalidate>' . icon('refresh', 15) . '<span>Discard draft changes</span></button>';
    if (!empty($o['unpublish']) && $status !== 'new') $extra .= '<button class="btn sm ghost" type="submit" name="do" value="unpublish" data-confirm="' . h($o['unpublish']) . '" formnovalidate>' . icon('x', 15) . '<span>Take off the website</span></button>';
    if (!empty($o['delete'])) $extra .= '<button class="btn sm ghost danger" type="submit" name="do" value="delete" data-confirm="' . h($o['delete']) . '" formnovalidate>' . icon('trash', 15) . '<span>Delete</span></button>';
    if ($extra !== '') $out .= '<div class="seo-actions-more">' . $extra . '</div>';
    return $out;
}

/** "Last saved 5 min ago by maria · published Jan 3 by sam" */
function seo_row_meta(?array $row, string $none = 'Nothing saved yet: the page shows what is in its file.'): string
{
    if (!$row) return '<p class="muted small">' . h($none) . '</p>';
    $out = '<p class="muted small">Saved ' . h(fmt_ago((int) strtotime($row['updated_at']))) . ($row['updated_by'] !== '' ? ' by ' . h($row['updated_by']) : '');
    if ($row['published_at']) $out .= '<br>Published ' . h(fmt_ago((int) strtotime($row['published_at']))) . ($row['published_by'] !== '' ? ' by ' . h($row['published_by']) : '');
    return $out . '</p>';
}

/** The Google result preview, kept up to date by seo.js from the fields named. */
function seo_serp(string $url, string $title, string $desc, string $titleField, string $descField): string
{
    return '<div class="serp" data-serp data-title-from="' . h($titleField) . '" data-desc-from="' . h($descField) . '" data-title-fallback="' . h($title) . '" data-desc-fallback="' . h($desc) . '">'
        . '<p class="serp-label">Google preview</p>'
        . '<div class="serp-site"><span class="serp-ico"><img src="' . h(SITE_BASE) . 'images/favicon-32.png?v=2" alt="" width="18" height="18"></span><span><b>Alibi Monkey Bar</b><small>' . h($url) . '</small></span></div>'
        . '<p class="serp-title" data-serp-title>' . h($title) . '</p>'
        . '<p class="serp-desc" data-serp-desc>' . h($desc) . '</p></div>';
}

/** The social card preview (Facebook / WhatsApp / X look). */
function seo_og_card(string $host, string $title, string $desc, string $image, array $fields): string
{
    $src = $image !== '' ? (preg_match('#^https?://#i', $image) ? $image : SITE_BASE . ltrim($image, '/')) : '';
    return '<div class="ogcard" data-og data-title-from="' . h($fields[0]) . '" data-desc-from="' . h($fields[1]) . '" data-image-from="' . h($fields[2]) . '"'
        . ' data-title-fallback="' . h($title) . '" data-desc-fallback="' . h($desc) . '" data-image-fallback="' . h($src) . '">'
        . '<p class="serp-label">Social sharing preview</p>'
        . '<div class="ogcard-img" data-og-img>' . ($src !== '' ? '<img src="' . h($src) . '" alt="">' : '') . '</div>'
        . '<div class="ogcard-body"><small>' . h(strtoupper($host)) . '</small><b data-og-title>' . h($title) . '</b><p data-og-desc>' . h($desc) . '</p></div></div>';
}

/** A repeating list of rows (FAQs, references, redirects): $rowFn($i, $data) gives a row's fields. */
function seo_repeater(string $base, array $rows, callable $rowFn, string $addLabel, int $max = 50): string
{
    $out = '<div class="rep" data-repeater="' . h($base) . '" data-max="' . $max . '"><div class="rep-rows" data-rows>';
    foreach (array_values($rows) as $i => $r) $out .= seo_rep_row($rowFn($i, $r));
    $out .= '</div><template>' . seo_rep_row($rowFn(0, [])) . '</template>'
        . '<button class="btn sm" type="button" data-rep-add>' . icon('plus', 15) . '<span>' . h($addLabel) . '</span></button></div>';
    return $out;
}

function seo_rep_row(string $fields): string
{
    return '<div class="rep-row" data-row><div class="rep-fields">' . $fields . '</div><div class="rep-tools">'
        . '<button type="button" class="btn-tiny" data-rep-up aria-label="Move up" title="Move up">&uarr;</button>'
        . '<button type="button" class="btn-tiny" data-rep-down aria-label="Move down" title="Move down">&darr;</button>'
        . '<button type="button" class="btn-tiny danger" data-rep-remove aria-label="Remove" title="Remove">&times;</button></div></div>';
}

/** The FAQ rows (pages and posts). */
function seo_faq_editor(array $faq): string
{
    return seo_repeater('faq', $faq, function ($i, $f) {
        return seo_input("faq[$i][q]", 'Question', (string) ($f['q'] ?? ''), ['max' => 300, 'wide' => true, 'placeholder' => 'Do you take reservations?'])
            . seo_textarea("faq[$i][a]", 'Answer', (string) ($f['a'] ?? ''), ['rows' => 3, 'max' => 3000, 'wide' => true, 'md' => true, 'placeholder' => 'Yes! Book online at …']);
    }, 'Add a question', 40);
}

/** FAQ rows from the form. */
function seo_post_faq(): array
{
    $out = [];
    foreach ((array) ($_POST['faq'] ?? []) as $f) {
        if (!is_array($f)) continue;
        $q = mb_substr(trim((string) ($f['q'] ?? '')), 0, 300);
        $a = mb_substr(trim(str_replace("\r\n", "\n", (string) ($f['a'] ?? ''))), 0, 3000);
        if ($q !== '' || $a !== '') $out[] = ['q' => $q, 'a' => $a];
    }
    return $out;
}

/** A text field from the form, with newlines kept as \n. */
function seo_post_text(string $key, int $max = 300, bool $multiline = false): string
{
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) return '';
    $v = str_replace("\r\n", "\n", $v);
    if (!$multiline) $v = preg_replace('/\s+/u', ' ', $v);
    return trim(mb_substr($v, 0, $max));
}

function seo_post_bool(string $key): bool
{
    $v = $_POST[$key] ?? '0';
    if (is_array($v)) $v = end($v);
    return (string) $v === '1';
}

/** A web address from the form ('' when it isn't safe to use). */
function seo_post_url(string $key, int $max = 500): string
{
    $v = seo_post_text($key, $max);
    return $v !== '' && seo_safe_url($v) ? $v : '';
}

/** An image path from the form: a site path or an https address. */
function seo_clean_image(string $v): string
{
    $v = trim($v);
    if ($v === '') return '';
    if (preg_match('#^https?://#i', $v)) return seo_safe_url($v) ? $v : '';
    $v = ltrim($v, '/');
    $base = ltrim(SITE_BASE, '/');
    if ($base !== '' && strpos($v, $base) === 0) $v = substr($v, strlen($base));
    return preg_match('#^[A-Za-z0-9._/\-]+\.(webp|jpe?g|png|gif|svg|avif)$#i', $v) && strpos($v, '..') === false ? $v : '';
}

/** Log, flash and come back after a save / publish. $what is the item's name. */
function seo_done(string $do, string $what, string $back, string $extra = ''): void
{
    $msgs = [
        'save' => 'Draft saved for ' . $what . '. It isn\'t on the website until you publish it.',
        'publish' => $what . ' is published: the website shows it now.',
        'discard' => 'Draft changes to ' . $what . ' were thrown away.',
        'unpublish' => $what . ' was taken off the website. The draft is kept.',
        'delete' => $what . ' was deleted. Its history is kept under Change history.',
        'restore' => 'The earlier version of ' . $what . ' is back as the draft. Preview it, then Publish.',
    ];
    admin_log('seo.' . $do, $what);
    flash(($msgs[$do] ?? 'Done.') . ($extra !== '' ? ' ' . $extra : ''));
    redirect($back);
}

/** Overlay one item's data on a snapshot (for previews). */
function seo_snap_with(array $snap, string $kind, string $key, array $data): array
{
    if ($kind === 'page') $snap['pages'][$key] = $data;
    elseif ($kind === 'blog') $snap['blogs'][$key] = $data;
    elseif ($kind === 'code') $snap['code'][$key] = $data;
    elseif ($kind === 'settings') $snap['settings'][$key] = $data;
    return $snap;
}

/** The revisions of one item as a table with Preview and Restore buttons. */
function seo_history_html(?array $row, string $back): string
{
    if (!$row) return empty_state('No history yet', 'Every save, publish and restore will be listed here.', 'clock');
    $revs = seo_revisions((int) $row['id']);
    $labels = ['save' => ['Saved draft', 'muted'], 'publish' => ['Published', 'good'], 'restore' => ['Restored', 'gold'], 'discard' => ['Draft discarded', 'muted'], 'unpublish' => ['Taken off site', 'warn'], 'delete' => ['Deleted', 'crit']];
    $out = '<div class="table"><table class="tbl"><thead><tr><th>When</th><th>What</th><th>Who</th><th>Changes</th><th></th></tr></thead><tbody>';
    foreach ($revs as $r) {
        [$label, $tone] = $labels[$r['action']] ?? [$r['action'], 'muted'];
        $out .= '<tr><td class="nowrap">' . h(date('M j, Y g:i A', strtotime($r['created_at']))) . '<span class="cell-sub">' . h(fmt_ago((int) strtotime($r['created_at']))) . '</span></td>'
            . '<td>' . badge($label, $tone) . '</td><td>' . h($r['username'] ?: '—') . '</td><td class="small">' . h($r['summary']) . '</td>'
            . '<td class="nowrap"><a class="btn sm ghost" href="' . h(admin_url('', ['preview' => 'rev', 'id' => $r['id']])) . '" target="_blank" rel="noopener">' . icon('external', 14) . '<span>Preview</span></a> '
            . form_open(admin_url('history'), 'inline') . '<input type="hidden" name="rev" value="' . (int) $r['id'] . '"><input type="hidden" name="back" value="' . h($back) . '">'
            . btn_submit('Restore', 'sm', 'do', 'restore', 'refresh', 'Put this version back as the draft? Nothing changes on the website until you publish.') . '</form></td></tr>';
    }
    return $out . '</tbody></table></div>';
}
