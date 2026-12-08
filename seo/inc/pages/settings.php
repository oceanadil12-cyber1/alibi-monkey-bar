<?php
/**
 * Settings: the blog (everyone in the panel), and the technical part (Admin and
 * Software Team): the site's address, automatic tags, sitemap, robots.txt, redirects,
 * the blog template page, safe mode, and (Admin only) whether Marketing may publish code.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

const SEO_TECH_KEYS = ['site_url', 'auto_tags', 'redirects', 'robots_txt', 'sitemap', 'safe_mode', 'template_page', 'twitter_site'];

function seo_parse_settings(): array
{
    $errors = [];
    $old = seo_draft('settings', 'site');
    $s = $old;
    foreach (['site_name' => 120, 'title_suffix' => 60, 'blog_label' => 40, 'blog_h1' => 120, 'blog_meta_title' => 200, 'blog_meta_description' => 400,
        'blog_intro' => 400, 'blog_author' => 100, 'cta_heading' => 200, 'cta_text' => 600, 'cta_label' => 60] as $k => $max) {
        $s[$k] = seo_post_text($k, $max);
    }
    // seo_post_text trims: the suffix keeps the space it needs in front.
    if ($s['title_suffix'] !== '') $s['title_suffix'] = ' ' . $s['title_suffix'];
    $s['cta_url'] = seo_post_url('cta_url');
    $s['default_og_image'] = seo_clean_image(seo_post_text('default_og_image', 500));
    $s['blog_image'] = seo_clean_image(seo_post_text('blog_image', 500));
    $s['blog_per_page'] = max(3, min(48, (int) ($_POST['blog_per_page'] ?? 9)));
    $s['blog_on'] = seo_post_bool('blog_on');
    $s['blog_nav'] = seo_post_bool('blog_nav');

    if (seo_can('technical')) {
        $url = rtrim(seo_post_text('site_url', 200), '/');
        if ($url !== '' && !preg_match('#^https?://[a-z0-9.\-]+(:\d+)?(/[^\s]*)?$#i', $url)) { $errors[] = 'The site address must look like https://alibiwiltonmanor.com'; $url = $old['site_url']; }
        $s['site_url'] = $url;
        $s['twitter_site'] = ltrim(seo_post_text('twitter_site', 40), '@');
        $s['auto_tags'] = seo_post_bool('auto_tags');
        $s['sitemap'] = seo_post_bool('sitemap');
        $s['safe_mode'] = seo_post_bool('safe_mode');
        $s['robots_txt'] = seo_post_text('robots_txt', 5000, true);
        $tpl = (string) ($_POST['template_page'] ?? '');
        $s['template_page'] = seo_page_exists($tpl) ? $tpl : 'about.html';
        $s['redirects'] = [];
        foreach ((array) ($_POST['redirects'] ?? []) as $r) {
            if (!is_array($r)) continue;
            $from = trim(mb_substr((string) ($r['from'] ?? ''), 0, 300));
            $to = trim(mb_substr((string) ($r['to'] ?? ''), 0, 500));
            if ($from === '' && $to === '') continue;
            if ($from === '' || $to === '' || !seo_safe_url($to)) { $errors[] = 'Redirect "' . $from . '" needs both an old address and a valid new one.'; continue; }
            $from = '/' . ltrim(preg_match('#^https?://#i', $from) ? (string) parse_url($from, PHP_URL_PATH) : $from, '/');
            if (in_array(trim($from, '/'), ['', 'seo', 'admin', 'kds', 'api'], true)) { $errors[] = 'The address "' . $from . '" can\'t be redirected.'; continue; }
            $s['redirects'][] = ['from' => $from, 'to' => $to, 'code' => (int) ($r['code'] ?? 301) === 302 ? 302 : 301];
        }
    }
    if (seo_can('permissions')) $s['marketing_code'] = seo_post_bool('marketing_code');
    return [$s, $errors];
}

function seo_page_settings(): void
{
    $back = admin_url('settings');
    $row = seo_row('settings', 'site');
    $tab = get_choice('tab', ['edit', 'history'], 'edit');
    $tech = seo_can('technical');
    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        if ($do === 'discard') { seo_discard('settings', 'site'); seo_done('discard', 'Settings', $back); }
        $before = seo_draft('settings', 'site');
        [$s, $errors] = seo_parse_settings();
        seo_save_draft('settings', 'site', $s, 'Settings');
        foreach ($errors as $e) flash($e, 'err');
        $techChanged = array_intersect(seo_changed_fields($before, $s), array_merge(SEO_TECH_KEYS, ['marketing_code']));
        if ($do === 'publish') {
            if ($errors) { flash('Saved as a draft, but not published: fix the problems above first.', 'err'); redirect($back); }
            seo_publish('settings', 'site');
            if ($techChanged) admin_log('seo.settings', implode(', ', $techChanged));
            seo_done('publish', 'Settings', $back);
        }
        seo_done('save', 'Settings', $back);
    }
    $s = seo_draft('settings', 'site');
    $siteUrl = seo_site_url($s);
    $head = page_head('Settings', 'Blog settings for everyone; the technical part for the Software Team and admins. ' . seo_status_badge($row, 'Defaults'));
    $tabs = tabs_html([
        ['label' => 'Settings', 'href' => $back, 'on' => $tab === 'edit'],
        ['label' => 'Change history', 'href' => admin_url('settings', ['tab' => 'history']), 'on' => $tab === 'history'],
    ]);
    if ($tab === 'history') seo_render('Settings · History', $head . $tabs . card('Versions', seo_history_html($row, $back)), 'settings');

    $general = '<div class="form-grid">'
        . seo_input('site_name', 'Site name (for social sharing)', $s['site_name'], ['max' => 120])
        . seo_input('title_suffix', 'Title ending for blog posts', trim($s['title_suffix']), ['max' => 60, 'placeholder' => '| Alibi Monkey Bar', 'hint' => 'Added after a post\'s title when it has no meta title.'])
        . '</div>' . seo_image_field('default_og_image', 'Default social sharing image', $s['default_og_image'], 'Used by every page that has no image of its own. 1200 × 630 is best.');

    $blog = seo_switch('blog_on', 'Blog switched on', $s['blog_on'], 'Off hides /blog/ and every post from the website.')
        . seo_switch('blog_nav', 'Show "Blog" in the site menu', $s['blog_nav'], 'Added before "Contact" in the menu and footer once a post is published.')
        . '<div class="form-grid">'
        . seo_input('blog_label', 'Menu label', $s['blog_label'], ['max' => 40])
        . seo_input('blog_h1', 'Blog page H1', $s['blog_h1'], ['max' => 120, 'hint' => '<code>*word*</code> = gold accent.'])
        . seo_input('blog_author', 'Default author', $s['blog_author'], ['max' => 100])
        . seo_input('blog_per_page', 'Posts per page', (string) $s['blog_per_page'], ['type' => 'number', 'max' => 2, 'attrs' => ' min="3" max="48"'])
        . '</div>'
        . seo_input('blog_meta_title', 'Blog page meta title', $s['blog_meta_title'], ['max' => 200, 'wide' => true, 'len' => SEO_TITLE_LEN])
        . seo_textarea('blog_meta_description', 'Blog page meta description', $s['blog_meta_description'], ['max' => 400, 'rows' => 2, 'wide' => true, 'len' => SEO_DESC_LEN])
        . seo_textarea('blog_intro', 'Line under the H1', $s['blog_intro'], ['max' => 400, 'rows' => 2, 'wide' => true])
        . seo_image_field('blog_image', 'Blog page banner image', $s['blog_image'])
        . '<h3 class="seo-sub">Default call to action</h3><div class="form-grid">'
        . seo_input('cta_heading', 'Heading', $s['cta_heading'], ['max' => 200])
        . seo_input('cta_label', 'Button text', $s['cta_label'], ['max' => 60])
        . seo_input('cta_url', 'Button link', $s['cta_url'], ['max' => 500])
        . '</div>' . seo_textarea('cta_text', 'Text', $s['cta_text'], ['max' => 600, 'rows' => 2, 'wide' => true]);

    $dis = !$tech;
    $pages = [];
    foreach (seo_pages() as $f => $p) $pages[$f] = $p['label'] . ' (' . $f . ')';
    $technical = ($dis ? '<div class="callout">' . icon('lock', 16) . '<span>Only the Software Team and admins can change this part.</span></div>' : '')
        . '<div class="form-grid">'
        . seo_input('site_url', 'Site address', $s['site_url'], ['max' => 200, 'placeholder' => $siteUrl, 'disabled' => $dis,
            'hint' => 'Used for canonical links, social tags, schema and the sitemap. Blank = the address the site is visited on.'])
        . seo_input('twitter_site', 'X (Twitter) account', $s['twitter_site'], ['max' => 40, 'placeholder' => 'alibimonkeybar', 'disabled' => $dis])
        . seo_select('template_page', 'Blog template page', $pages, $s['template_page'], ['disabled' => $dis, 'hint' => 'Its header, menu and footer wrap the blog.'])
        . '</div><div class="seo-switches">'
        . seo_switch('auto_tags', 'Automatic tags on every page', $s['auto_tags'], 'Canonical link, Open Graph and Twitter tags for every page, even ones nobody edited.', $dis)
        . seo_switch('sitemap', 'sitemap.xml', $s['sitemap'], 'Built by itself from the pages and posts: <a href="' . h(SITE_BASE) . 'sitemap.xml" target="_blank" rel="noopener">/sitemap.xml</a>. Submit it in Search Console.', $dis)
        . '</div>'
        . seo_textarea('robots_txt', 'robots.txt', $s['robots_txt'], ['rows' => 7, 'max' => 5000, 'code' => true, 'wide' => true, 'disabled' => $dis,
            'hint' => 'The Sitemap line is added by itself. <a href="' . h(SITE_BASE) . 'robots.txt" target="_blank" rel="noopener">See the live file</a>.'])
        . '<h3 class="seo-sub">Redirects</h3><p class="muted small">Send an old address to a new one, e.g. a removed page or an old link printed on a flyer. 301 = moved for good (keeps Google ranking), 302 = for now.</p>'
        . ($dis ? '<ul class="seo-mini">' . implode('', array_map(fn($r) => '<li><code>' . h($r['from']) . '</code> → <code>' . h($r['to']) . '</code> (' . (int) $r['code'] . ')</li>', $s['redirects'])) . '</ul>'
            : seo_repeater('redirects', $s['redirects'], function ($i, $r) {
                return '<div class="form-grid">' . seo_input("redirects[$i][from]", 'Old address', (string) ($r['from'] ?? ''), ['max' => 300, 'placeholder' => '/old-page'])
                    . seo_input("redirects[$i][to]", 'New address', (string) ($r['to'] ?? ''), ['max' => 500, 'placeholder' => '/events.html or https://…'])
                    . seo_select("redirects[$i][code]", 'Type', ['301' => '301 permanent', '302' => '302 temporary'], (string) ($r['code'] ?? 301), ['sm' => true]) . '</div>';
            }, 'Add a redirect', 200));

    $security = seo_switch('safe_mode', 'Safe mode', $s['safe_mode'], 'Switches <b>all custom code</b> off at once (tracking codes and SEO tags keep working). Use it if a snippet breaks the website.', $dis)
        . seo_switch('marketing_code', 'Marketing may publish custom code', $s['marketing_code'], 'Off (recommended): Marketing writes snippets, and the Software Team or an admin reviews and publishes them. ' . (seo_can('permissions') ? '' : 'Only an admin can change this.'), !seo_can('permissions'))
        . '<p class="hint">Team accounts and their roles (Admin, Software Team, Marketing) are managed in the <a href="' . h(SITE_BASE) . 'admin/?page=users" target="_blank" rel="noopener">admin panel → Team accounts</a>.</p>';

    $main = card('General', $general) . card('Blog', $blog) . card('Technical', $technical) . card('Access & security', $security);
    $side = card('Publish', seo_row_meta($row, 'Nothing saved yet: the website uses these defaults.') . seo_actions(['status' => seo_status($row), 'publish' => true, 'preview' => admin_url('', ['preview' => 'settings', 'key' => 'site'])])
        . '<p class="hint">Settings take effect when published.</p>', '', 'seo-sticky');
    seo_render('Settings', $head . $tabs . form_open($back, 'seo-form') . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>', 'settings');
}
