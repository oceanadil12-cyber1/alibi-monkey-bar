<?php
/**
 * Dashboard: how healthy the site's SEO is, what is waiting to be published, and the
 * latest changes.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/history.php'; // seo_item_url()

function seo_page_dashboard(): void
{
    $pageRows = [];
    foreach (seo_rows('page') as $r) $pageRows[$r['item_key']] = $r;
    $drafts = [];
    foreach ($pageRows as $f => $r) $drafts[$f] = seo_merge('page', '', seo_decode($r['draft_json']) ?? []);
    $titles = seo_titles($drafts);
    $health = '';
    $crit = $warn = 0;
    foreach (seo_pages() as $file => $info) {
        $issues = seo_check_page($file, $drafts[$file] ?? seo_defaults('page'), $titles);
        $c = count(array_filter($issues, fn($i) => $i[0] === 'crit'));
        $w = count(array_filter($issues, fn($i) => $i[0] === 'warn'));
        $crit += $c ? 1 : 0;
        $warn += !$c && $w ? 1 : 0;
        $first = $issues ? $issues[0][1] : '';
        foreach ($issues as $i) if ($i[0] === 'crit') { $first = $i[1]; break; }
        $health .= '<tr><td><a href="' . h(admin_url('pages', ['file' => $file])) . '"><b>' . h($info['label']) . '</b></a></td><td>' . seo_issue_counts($issues) . '</td><td class="small muted">' . h(snip($first, 90)) . '</td></tr>';
    }

    $waiting = [];
    foreach (['page', 'blog', 'code', 'settings'] as $kind) {
        foreach (seo_rows($kind) as $r) {
            $st = seo_status($r);
            if ($st === 'live') continue;
            $waiting[] = '<li><a href="' . h(seo_item_url($kind, $r['item_key'])) . '">' . h($r['title'] ?: $r['item_key']) . '</a> <small class="muted">' . h(SEO_KIND_LABELS[$kind]) . ' · ' . h(fmt_ago((int) strtotime($r['updated_at']))) . ($r['updated_by'] !== '' ? ' by ' . h($r['updated_by']) : '') . '</small> '
                . ($st === 'changed' ? badge('Changes', 'warn') : badge('Never published', 'info')) . '</li>';
        }
    }

    $blogs = seo_rows('blog');
    $liveBlogs = count(array_filter($blogs, fn($r) => $r['live_json'] !== null));
    $live = seo_live();
    $t = seo_setting($live, 'tracking');
    $activeTracking = 0;
    foreach (seo_tracking_fields() as $k => $f) if (isset($live['settings']['tracking']) && $t[$k] !== '' && !in_array($k, $t['off'], true)) $activeTracking++;
    $liveCode = count($live['code']);

    $stats = '<div class="stats">'
        . stat_tile('Pages with errors', (string) $crit, admin_url('pages'), $warn . ' more with warnings', 'alert', $crit ? 'crit' : '')
        . stat_tile('Blog posts live', (string) $liveBlogs, admin_url('blog'), (count($blogs) - $liveBlogs) . ' drafts', 'book')
        . stat_tile('Waiting to publish', (string) count($waiting), '#waiting', 'saved drafts', 'flag', $waiting ? 'warn' : '')
        . stat_tile('Tracking codes on', (string) $activeTracking, admin_url('tracking'), $liveCode . ' custom snippets live', 'chart')
        . '</div>';

    $recent = '';
    foreach (seo_revisions_all(8) as $r) {
        $recent .= '<li><a href="' . h(seo_item_url($r['kind'], $r['item_key'])) . '">' . h($r['title'] ?: $r['item_key']) . '</a> <small class="muted">' . h(ucfirst($r['action'])) . ' · ' . h(fmt_ago((int) strtotime($r['created_at']))) . ($r['username'] !== '' ? ' by ' . h($r['username']) : '') . '</small></li>';
    }

    $writable = is_dir(dirname(seo_live_file())) ? is_writable(dirname(seo_live_file())) : is_writable(data_dir()) || !is_dir(data_dir());
    $quick = '<div class="seo-quick">'
        . btn_link('Write a blog post', admin_url('blog', ['key' => 'new']), 'primary', 'plus')
        . btn_link('Edit a page\'s SEO', admin_url('pages'), '', 'list')
        . btn_link('Tracking codes', admin_url('tracking'), '', 'chart')
        . btn_link('Add custom code', admin_url('code', ['key' => 'new']), '', 'edit')
        . '</div>';

    $body = page_head('Hello, ' . ($_SESSION['seo_name'] ?? 'team'), 'Manage the website\'s SEO, blog and tracking here. Changes are drafts until you publish them.')
        . (!$writable ? '<div class="callout warn">' . icon('alert', 16) . '<span>The folder <code>api/data/seo/</code> can\'t be written to, so published changes may not reach the website. Ask the Software Team to check its permissions.</span></div>' : '')
        . $quick . $stats
        . '<div class="cols">'
        . card('SEO health of each page', '<div class="table"><table class="tbl"><thead><tr><th>Page</th><th>Checks</th><th>Most important</th></tr></thead><tbody>' . $health . '</tbody></table></div>')
        . '<div>'
        . card('Waiting to be published', $waiting ? '<ul class="seo-mini" id="waiting">' . implode('', $waiting) . '</ul>' : '<p class="muted small" id="waiting">Everything saved is published.</p>')
        . card('Latest changes', $recent !== '' ? '<ul class="seo-mini">' . $recent . '</ul>' : '<p class="muted small">Nothing yet.</p>', '<a class="btn sm ghost" href="' . h(admin_url('history')) . '">All</a>')
        . card('Useful links', '<ul class="seo-mini">'
            . '<li><a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a></li>'
            . '<li><a href="https://analytics.google.com/" target="_blank" rel="noopener">Google Analytics</a></li>'
            . '<li><a href="https://search.google.com/test/rich-results" target="_blank" rel="noopener">Rich Results Test</a></li>'
            . '<li><a href="https://pagespeed.web.dev/" target="_blank" rel="noopener">PageSpeed Insights</a></li>'
            . '<li><a href="' . h(SITE_BASE) . 'sitemap.xml" target="_blank" rel="noopener">Our sitemap.xml</a></li></ul>')
        . '</div></div>';
    seo_render('Dashboard', $body, 'dashboard');
}
