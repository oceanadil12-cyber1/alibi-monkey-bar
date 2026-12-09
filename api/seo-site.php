<?php
/**
 * SEO & Marketing panel: how the public website is put together from what the panel
 * published. Used by api/seo-render.php (visitors) and by the panel's preview.
 *
 *   seo_render_page()   a page of the site (index.html, about.html...) with its meta title
 *                       and description, canonical, robots, Open Graph and Twitter tags,
 *                       heading changes, schema, tracking codes and custom code
 *   seo_render_blog()   /blog/ (the list) and /blog/{slug} (a post), built from the blog
 *                       template inside the site's own header and footer
 *   seo_sitemap()       /sitemap.xml
 *   seo_robots()        /robots.txt
 *   seo_serve()         answers a request (see .htaccess and .router.php)
 *
 * A page nobody changed in the panel comes out as its file, plus (when "automatic tags"
 * is on) a canonical link and social sharing tags. If anything goes wrong, the plain
 * file is sent: the website never breaks because of the panel.
 *
 * Private: blocked by api/.htaccess and .router.php.
 */
require_once __DIR__ . '/seo-lib.php';

// ---------------------------------------------------------------------------
// Small HTML helpers (that never treat inserted code as a regex replacement)
// ---------------------------------------------------------------------------

/** $add placed just before the first $needle (case-insensitive); at the end when there's none. */
function seo_put_before(string $html, string $needle, string $add, bool $last = false): string
{
    if ($add === '') return $html;
    $i = $last ? strripos($html, $needle) : stripos($html, $needle);
    return $i === false ? $html . $add : substr_replace($html, $add, $i, 0);
}

/** $add placed right after the opening tag that starts with $tagStart (e.g. "<body"). */
function seo_put_after_tag(string $html, string $tagStart, string $add): string
{
    if ($add === '') return $html;
    $i = stripos($html, $tagStart);
    if ($i === false) return $add . $html;
    $end = strpos($html, '>', $i);
    return $end === false ? $html : substr_replace($html, $add, $end + 1, 0);
}

/** $add placed right after the last $closing tag (e.g. "</footer>"); null when there's none. */
function seo_put_after_last(string $html, string $closing, string $add): ?string
{
    $i = strripos($html, $closing);
    return $i === false ? null : substr_replace($html, $add, $i + strlen($closing), 0);
}

/** Take out <meta> / <link> tags of the head matching $attrRe (e.g. 'property="og:'). */
function seo_strip_tags_like(string $html, string $attrRe): string
{
    $end = stripos($html, '</head>');
    if ($end === false) return $html;
    $head = preg_replace('#[ \t]*<(?:meta|link)\b[^>]*' . $attrRe . '[^>]*>\s*\n?#i', '', substr($html, 0, $end));
    return $head . substr($html, $end);
}

function seo_set_title(string $html, string $title): string
{
    $tag = '<title>' . seo_h($title) . '</title>';
    if (preg_match('#<title>.*?</title>#is', $html, $m, PREG_OFFSET_CAPTURE)) return substr_replace($html, $tag, $m[0][1], strlen($m[0][0]));
    return seo_put_before($html, '</head>', $tag . "\n");
}

function seo_set_description(string $html, string $desc): string
{
    $tag = '<meta name="description" content="' . seo_h($desc) . '">';
    if (preg_match('#<meta\s+name="description"[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) return substr_replace($html, $tag, $m[0][1], strlen($m[0][0]));
    return seo_put_before($html, '</head>', '  ' . $tag . "\n");
}

function seo_get_title(string $html): string
{
    return preg_match('#<title>(.*?)</title>#is', $html, $m) ? seo_text($m[1]) : '';
}

function seo_get_description(string $html): string
{
    return preg_match('#<meta\s+name="description"\s+content="([^"]*)"#i', $html, $m) ? seo_text($m[1]) : '';
}

// ---------------------------------------------------------------------------
// Everything every page gets: tags, schema, tracking, code, links
// ---------------------------------------------------------------------------

/**
 * Finish a page. $ctx:
 *   target       page file or 'blog' (which custom code applies)
 *   path         its address from the site root ('' = home, 'about.html', 'blog/x')
 *   title, description, canonical, index, follow
 *   og_title, og_description, og_image, og_type ('website' | 'article'), article_dates [published, modified]
 *   schema       list of schema arrays for this page; schema_custom: hand-written JSON-LD strings
 *   crumbs       [[name, path], ...] for BreadcrumbList (Home is added)
 *   blog_active  highlight the Blog link in the menu
 *   preview      a preview from the panel ('draft' | 'live' | 'version' | 'sample'): no tracking, a banner, noindex
 *   base         add <base href> (pages that don't sit at the site root, and previews)
 */
function seo_decorate(string $html, array $snap, array $ctx): string
{
    $site = seo_setting($snap, 'site');
    $siteUrl = seo_site_url($site);
    $base = site_base();
    $preview = (string) ($ctx['preview'] ?? '');
    $head = '';

    // Robots
    $index = $ctx['index'] ?? true;
    $follow = $ctx['follow'] ?? true;
    if ($preview !== '' || !$index || !$follow) {
        $html = seo_strip_tags_like($html, 'name="robots"');
        $head .= '<meta name="robots" content="' . ($preview !== '' ? 'noindex, nofollow' : ($index ? 'index' : 'noindex') . ', ' . ($follow ? 'follow' : 'nofollow')) . '">' . "\n";
    }

    // Canonical, Open Graph, Twitter
    $canonical = trim((string) ($ctx['canonical'] ?? ''));
    if ($canonical === '') $canonical = $siteUrl . '/' . ($ctx['path'] ?? '');
    $autoTags = !empty($site['auto_tags']);
    if ($autoTags || ($ctx['force_tags'] ?? false)) {
        $html = seo_strip_tags_like($html, 'rel="canonical"');
        $html = seo_strip_tags_like($html, 'property="og:');
        $html = seo_strip_tags_like($html, 'name="twitter:');
        $ogTitle = trim((string) ($ctx['og_title'] ?? '')) ?: (string) ($ctx['title'] ?? '');
        $ogDesc = trim((string) ($ctx['og_description'] ?? '')) ?: (string) ($ctx['description'] ?? '');
        $ogImage = trim((string) ($ctx['og_image'] ?? '')) ?: (string) $site['default_og_image'];
        $ogImage = $ogImage !== '' ? seo_abs($siteUrl, $ogImage) : '';
        $head .= '<link rel="canonical" href="' . seo_h($canonical) . '">' . "\n"
            . '<meta property="og:type" content="' . seo_h($ctx['og_type'] ?? 'website') . '">' . "\n"
            . '<meta property="og:site_name" content="' . seo_h($site['site_name']) . '">' . "\n"
            . '<meta property="og:title" content="' . seo_h($ogTitle) . '">' . "\n"
            . ($ogDesc !== '' ? '<meta property="og:description" content="' . seo_h($ogDesc) . '">' . "\n" : '')
            . '<meta property="og:url" content="' . seo_h($canonical) . '">' . "\n"
            . '<meta property="og:locale" content="en_US">' . "\n"
            . ($ogImage !== '' ? '<meta property="og:image" content="' . seo_h($ogImage) . '">' . "\n" : '')
            . (!empty($ctx['og_image_alt']) ? '<meta property="og:image:alt" content="' . seo_h($ctx['og_image_alt']) . '">' . "\n" : '')
            . '<meta name="twitter:card" content="' . ($ogImage !== '' ? 'summary_large_image' : 'summary') . '">' . "\n"
            . '<meta name="twitter:title" content="' . seo_h($ogTitle) . '">' . "\n"
            . ($ogDesc !== '' ? '<meta name="twitter:description" content="' . seo_h($ogDesc) . '">' . "\n" : '')
            . ($ogImage !== '' ? '<meta name="twitter:image" content="' . seo_h($ogImage) . '">' . "\n" : '')
            . (trim($site['twitter_site']) !== '' ? '<meta name="twitter:site" content="@' . seo_h(ltrim(trim($site['twitter_site']), '@')) . '">' . "\n" : '');
        if (!empty($ctx['article_dates'])) {
            [$pub, $mod] = $ctx['article_dates'];
            if ($pub) $head .= '<meta property="article:published_time" content="' . seo_h($pub) . '">' . "\n";
            if ($mod) $head .= '<meta property="article:modified_time" content="' . seo_h($mod) . '">' . "\n";
        }
    }

    // Structured data: the business and website (home or every page), breadcrumbs, the page's own.
    // The business details go out only once the team has checked and published them on the Schema page.
    $schema = seo_setting($snap, 'schema');
    if (isset($snap['settings']['schema']) && (($ctx['path'] ?? '') === '' || $schema['org_where'] === 'all')) {
        foreach (seo_schema_org($schema, $siteUrl) as $s) $head .= seo_ld($s);
        $head .= seo_ld_custom($schema['custom']);
    }
    if (!empty($schema['breadcrumbs']) && !empty($ctx['crumbs'])) {
        $crumbs = [['Home', $siteUrl . '/']];
        foreach ($ctx['crumbs'] as [$name, $p]) $crumbs[] = [$name, $p === null ? $canonical : $siteUrl . '/' . $p];
        $head .= seo_ld(seo_schema_breadcrumbs($crumbs));
    }
    foreach ((array) ($ctx['schema'] ?? []) as $s) $head .= seo_ld($s);
    foreach ((array) ($ctx['schema_custom'] ?? []) as $json) $head .= seo_ld_custom((string) $json);
    // Schema code pasted on the Schema page for this page (or for every page).
    foreach (seo_schema_entries_for($snap, (string) ($ctx['target'] ?? '')) as $json) $head .= seo_ld_custom($json);

    // Tracking codes and custom code (never in a preview's tracking: it would count the team's visits)
    $track = ['head' => '', 'body_start' => '', 'body_end' => ''];
    if ($preview === '' && isset($snap['settings']['tracking'])) $track = seo_tracking_tags(seo_setting($snap, 'tracking'));
    $code = seo_code_for($snap, (string) ($ctx['target'] ?? ''));

    $html = seo_put_before($html, '</head>', $head . $track['head'] . $code['head']);
    $start = $track['body_start'] . $code['body_start'];
    if ($preview !== '') $start = seo_preview_bar($preview) . $start;
    $html = seo_put_after_tag($html, '<body', $start !== '' ? "\n" . $start : '');
    if ($code['footer'] !== '') {
        $html = seo_put_after_last($html, '</footer>', "\n" . $code['footer']) ?? seo_put_before($html, '</body>', $code['footer'], true);
    }
    $html = seo_put_before($html, '</body>', $track['body_end'] . $code['body_end'], true);

    // The Blog link in the menu, and links to pages whose address was changed.
    if (!empty($site['blog_on']) && !empty($site['blog_nav']) && seo_public_blogs($snap)) {
        $html = seo_add_blog_links($html, $site['blog_label'] ?: 'Blog', !empty($ctx['blog_active']));
    }
    $html = seo_rewrite_page_links($html, $snap);

    if (!empty($ctx['base']) || $preview !== '') $html = seo_put_after_tag($html, '<head', "\n<base href=\"" . seo_h($base) . "\">");
    return $html;
}

/** "PREVIEW" banner at the top of a preview, so nobody mistakes it for the live site. */
function seo_preview_bar(string $mode): string
{
    $label = ['draft' => 'Preview of your saved drafts and unsaved changes — not live yet', 'live' => 'This is what is live on the website now', 'version' => 'Preview of an earlier version', 'sample' => 'Example: this is how the blog looks once posts are live'][$mode] ?? 'Preview';
    return '<div style="position:sticky;top:0;z-index:99999;padding:8px 14px;background:#c8a84e;color:#14140f;font:600 13px/1.3 Inter,system-ui,sans-serif;text-align:center;letter-spacing:.3px">'
        . 'PREVIEW · ' . seo_h($label) . '</div>';
}

/** The "Blog" link before "Contact" in the header menu, the phone menu and the footer. */
function seo_add_blog_links(string $html, string $label, bool $active): string
{
    $link = '<a href="blog/"' . ($active ? ' class="active"' : '') . '>' . seo_h($label) . '</a>';
    // Already in the menu (a page that links it by hand)? Leave the page as it is.
    if (preg_match('#<nav class="nav">(?:(?!</nav>).)*href="blog/"#s', $html)) return $html;
    $html = preg_replace_callback('#(<nav class="nav">)(.*?)(</nav>)#s', fn($m) => $m[1] . seo_put_before($m[2], '<a href="contact.html"', $link) . $m[3], $html, 1);
    $html = preg_replace_callback('#(<div class="mobile-nav">)(.*?)(</div>)#s', fn($m) => $m[1] . seo_put_before($m[2], '<a href="contact.html"', '<a href="blog/">' . seo_h($label) . '</a>') . $m[3], $html, 1);
    $html = preg_replace_callback('#(<footer\b.*?</footer>)#s', function ($m) use ($label) {
        $i = strpos($m[1], '<li><a href="contact.html">');
        return $i === false ? $m[1] : substr_replace($m[1], '<li><a href="blog/">' . seo_h($label) . '</a></li>', $i, 0);
    }, $html, 1);
    return $html;
}

/** Links to "about.html" become links to the page's new address when its slug was changed. */
function seo_rewrite_page_links(string $html, array $snap): string
{
    $map = [];
    foreach ($snap['pages'] as $file => $p) {
        $path = seo_page_path($file, seo_merge('page', '', $p));
        if ($path !== $file && $file !== 'index.html' && seo_page_exists($file)) $map[$file] = $path;
    }
    if (!$map) return $html;
    $re = '#(\shref=")(/?)(' . implode('|', array_map(fn($f) => preg_quote($f, '#'), array_keys($map))) . ')(?=["\#?])#';
    return preg_replace_callback($re, fn($m) => $m[1] . $m[2] . $map[$m[3]], $html);
}

// ---------------------------------------------------------------------------
// Pages
// ---------------------------------------------------------------------------

/** A page of the site as visitors get it. $opt: preview ('draft' | 'live' | 'version'). */
function seo_render_page(string $file, array $snap, array $opt = []): string
{
    $html = seo_page_html($file);
    if ($html === '') return '';
    $p = seo_merge('page', '', $snap['pages'][$file] ?? []);
    $info = seo_pages()[$file];

    $html = seo_apply_headings($html, $p['headings']);
    if ($p['title'] !== '') $html = seo_set_title($html, $p['title']);
    if ($p['description'] !== '') $html = seo_set_description($html, $p['description']);

    $schema = [];
    if ($faq = seo_schema_faq($p['faq'])) $schema[] = $faq;

    return seo_decorate($html, $snap, [
        'target' => $file,
        'path' => seo_page_path($file, $p),
        'title' => seo_get_title($html), 'description' => seo_get_description($html),
        'canonical' => $p['canonical'], 'index' => $p['index'], 'follow' => $p['follow'],
        'og_title' => $p['og_title'], 'og_description' => $p['og_description'], 'og_image' => $p['og_image'],
        'schema' => $schema, 'schema_custom' => [$p['schema_custom']],
        'crumbs' => $file !== 'index.html' && $p['breadcrumb'] ? [[$info['label'], null]] : [],
        'preview' => $opt['preview'] ?? '',
    ]);
}

// ---------------------------------------------------------------------------
// Blog
// ---------------------------------------------------------------------------

/** Posts visitors may see (published, and their date has come), newest first: key => data. */
function seo_public_blogs(array $snap, bool $includeFuture = false): array
{
    $today = date('Y-m-d');
    $out = [];
    foreach ($snap['blogs'] as $key => $b) {
        $b = seo_merge('blog', '', $b);
        if ($b['slug'] === '' || trim($b['title']) === '') continue;
        if (!$includeFuture && $b['published_date'] !== '' && substr($b['published_date'], 0, 10) > $today) continue;
        $out[$key] = $b;
    }
    uasort($out, fn($a, $b) => strcmp($b['published_date'], $a['published_date']) ?: strcmp($a['title'], $b['title']));
    return $out;
}

/** The site's header (everything above the page banner) and footer, from the template page. */
function seo_blog_shell(array $site): array
{
    $tpl = seo_page_html(seo_page_exists($site['template_page']) ? $site['template_page'] : 'about.html');
    if ($tpl === '') $tpl = seo_page_html('index.html');
    $cut = strpos($tpl, '<section class="page-banner"');
    if ($cut === false) $cut = strpos($tpl, '<section');
    $foot = stripos($tpl, '<footer');
    $top = substr($tpl, 0, $cut === false ? 0 : $cut);
    $bottom = $foot === false ? '</body></html>' : substr($tpl, $foot);
    $top = str_replace(' class="active"', '', $top);
    $top = preg_replace('#[ \t]*<link rel="preload" href="images/hero-banner\.webp"[^>]*>\n?#', '', $top);
    $css = SEO_SITE_DIR . '/css/blog.css';
    $top = seo_put_before($top, '</head>', '  <link rel="stylesheet" href="css/blog.css?v=' . (is_file($css) ? filemtime($css) : 1) . "\">\n");
    return [$top, $bottom];
}

function seo_fmt_date(string $ymd): string
{
    $ts = strtotime($ymd);
    return $ts ? date('F j, Y', $ts) : '';
}

/** "2027-01-05" → "2027-01-05T00:00:00-05:00" (for schema and article tags). */
function seo_iso_date(string $ymd): string
{
    $ts = strtotime($ymd);
    return $ts ? date('c', $ts) : '';
}

/** A post's address from the site root: "blog/slug". */
function seo_blog_path(array $b): string
{
    return 'blog/' . $b['slug'];
}

/** A post's picture as a card or banner (escaped URL). */
function seo_img_url(string $src): string
{
    return seo_h(preg_match('#^(https?:)?//#i', $src) ? $src : ltrim($src, '/'));
}

/** width="" height="" for a picture of the site, so the page doesn't jump while it loads. */
function seo_img_size(string $src): string
{
    if ($src === '' || preg_match('#^(https?:)?//#i', $src)) return '';
    $path = SEO_SITE_DIR . '/' . ltrim(parse_url($src, PHP_URL_PATH) ?: '', '/');
    $size = is_file($path) ? @getimagesize($path) : false;
    return $size ? ' width="' . (int) $size[0] . '" height="' . (int) $size[1] . '"' : '';
}

/** One post as a card, for the blog list and "Related posts". */
function seo_blog_card(array $b): string
{
    $img = $b['featured_image'] !== ''
        ? '<img loading="lazy" decoding="async" src="' . seo_img_url($b['featured_image']) . '" alt="' . seo_h($b['image_alt']) . '"' . seo_img_size($b['featured_image']) . '>'
        : '<span class="blog-card-noimg" aria-hidden="true"></span>';
    $excerpt = $b['excerpt'] !== '' ? $b['excerpt'] : ($b['meta_description'] !== '' ? $b['meta_description'] : seo_text(seo_md($b['intro'])));
    return '<article class="blog-card"><a href="' . seo_h(seo_blog_path($b)) . '" class="blog-card-link">'
        . '<span class="blog-card-img">' . $img . '</span>'
        . '<span class="blog-card-body">'
        . ($b['category'] !== '' ? '<span class="blog-card-cat">' . seo_h($b['category']) . '</span>' : '')
        . '<h3>' . seo_h($b['title']) . '</h3>'
        . ($b['published_date'] !== '' ? '<time datetime="' . seo_h(substr($b['published_date'], 0, 10)) . '">' . seo_h(seo_fmt_date($b['published_date'])) . '</time>' : '')
        . '<p>' . seo_h(mb_strimwidth($excerpt, 0, 170, '…')) . '</p>'
        . '<span class="blog-card-more">Read more &rarr;</span>'
        . '</span></a></article>';
}

/** The page banner used by the blog list and posts. $h1Html is HTML. */
function seo_blog_banner(string $image, string $label, string $h1Html, string $subHtml, array $crumbs): string
{
    $c = '<a href="./">Home</a>';
    foreach ($crumbs as [$name, $href]) $c .= ' <span>/</span> ' . ($href !== null ? '<a href="' . seo_h($href) . '">' . seo_h($name) . '</a>' : '<span>' . seo_h($name) . '</span>');
    return '<section class="page-banner blog-banner">'
        . '<div class="page-banner-bg" style="background-image: url(\'' . seo_img_url($image !== '' ? $image : 'images/hero-banner.webp') . '\');"></div>'
        . '<div class="page-banner-content">'
        . ($label !== '' ? '<span class="section-label">' . seo_h($label) . '</span>' : '')
        . '<h1>' . $h1Html . '</h1>'
        . ($subHtml !== '' ? '<p>' . $subHtml . '</p>' : '')
        . '<div class="breadcrumb">' . $c . '</div>'
        . '</div></section>' . "\n" . '<div class="pride-divider"></div>' . "\n";
}

/** The call-to-action box at the end of a post (and the blog list). */
function seo_blog_cta(string $heading, string $text, string $label, string $url): string
{
    if (trim($heading) === '' && trim($text) === '') return '';
    return '<section class="cta-section blog-cta"><div class="container">'
        . '<h2>' . seo_inline($heading) . '</h2>'
        . ($text !== '' ? '<p>' . seo_h($text) . '</p>' : '')
        . ($label !== '' && seo_safe_url($url) ? '<div class="cta-buttons"><a href="' . seo_h($url) . '" class="btn-primary">' . seo_h($label) . '</a></div>' : '')
        . '</div></section>';
}

/** /blog/ (page $pg of the list). */
function seo_render_blog_list(array $snap, int $pg = 1, array $opt = []): string
{
    $site = seo_setting($snap, 'site');
    [$top, $bottom] = seo_blog_shell($site);
    $posts = seo_public_blogs($snap);
    $per = max(1, (int) $site['blog_per_page']);
    $pages = max(1, (int) ceil(count($posts) / $per));
    $pg = max(1, min($pg, $pages));
    $show = array_slice($posts, ($pg - 1) * $per, $per, true);

    $body = seo_blog_banner($site['blog_image'], $site['blog_label'], seo_inline($site['blog_h1']), seo_h($site['blog_intro']), [[$site['blog_label'], null]]);
    $body .= '<section class="section blog-list"><div class="container">';
    if (!$show) {
        $body .= '<p class="blog-empty">New stories are coming soon. Check back shortly!</p>';
    } else {
        $body .= '<div class="blog-grid">' . implode('', array_map('seo_blog_card', $show)) . '</div>';
        if ($pages > 1) {
            $body .= '<nav class="blog-pager" aria-label="Blog pages">';
            for ($i = 1; $i <= $pages; $i++) {
                $body .= $i === $pg ? '<span aria-current="page">' . $i . '</span>' : '<a href="blog/' . ($i > 1 ? '?pg=' . $i : '') . '">' . $i . '</a>';
            }
            $body .= '</nav>';
        }
    }
    $body .= '</div></section>' . "\n";
    $body .= seo_blog_cta($site['cta_heading'], $site['cta_text'], $site['cta_label'], $site['cta_url']);

    $title = $site['blog_meta_title'] . ($pg > 1 ? ' – Page ' . $pg : '');
    $html = seo_set_description(seo_set_title($top, $title), $site['blog_meta_description']) . $body . "\n  " . $bottom;
    $items = [];
    $siteUrl = seo_site_url($site);
    foreach (array_values($show) as $i => $b) $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $siteUrl . '/' . seo_blog_path($b), 'name' => $b['title']];
    return seo_decorate($html, $snap, [
        'target' => 'blog', 'path' => 'blog/' . ($pg > 1 ? '?pg=' . $pg : ''),
        'title' => $title, 'description' => $site['blog_meta_description'],
        'og_image' => $site['blog_image'], 'crumbs' => [[$site['blog_label'], 'blog/']],
        'schema' => $items ? [['@context' => 'https://schema.org', '@type' => 'Blog', 'name' => $site['blog_h1'] ? seo_text(seo_inline($site['blog_h1'])) : 'Blog',
            'url' => $siteUrl . '/blog/', 'blogPost' => array_map(fn($b) => ['@type' => 'BlogPosting', 'headline' => $b['title'], 'url' => $siteUrl . '/' . seo_blog_path($b)], array_values($show))]] : [],
        'blog_active' => true, 'base' => true, 'preview' => $opt['preview'] ?? '',
        'index' => (bool) $posts, // an empty blog shouldn't be in Google
    ]);
}

/** A unique id for a heading inside a post (for the table of contents). */
function seo_anchor(string $text, array &$used): string
{
    $id = seo_slugify($text) ?: 'section';
    $try = $id;
    for ($n = 2; isset($used[$try]); $n++) $try = $id . '-' . $n;
    $used[$try] = true;
    return $try;
}

/** The article itself: table of contents, sections, FAQs, references. */
function seo_blog_article(array $b, string $selfPath, bool $allowHtml): string
{
    $used = [];
    $toc = [];
    $content = '';
    foreach ((array) $b['blocks'] as $blk) {
        $type = (string) ($blk['type'] ?? '');
        $text = (string) ($blk['text'] ?? '');
        switch ($type) {
            case 'h2':
            case 'h3':
                if (trim($text) === '') break;
                $id = seo_anchor(seo_text(seo_inline($text)), $used);
                $toc[] = [(int) $type[1], seo_text(seo_inline($text)), $id];
                $content .= '<' . $type . ' id="' . seo_h($id) . '">' . seo_inline($text) . '</' . $type . '>';
                break;
            case 'text':
                $content .= seo_md($text);
                break;
            case 'list':
                $items = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($blk['items'] ?? '')))));
                if (!$items) break;
                $tag = !empty($blk['ordered']) ? 'ol' : 'ul';
                $content .= '<' . $tag . '>' . implode('', array_map(fn($i) => '<li>' . seo_md_inline(preg_replace('/^([-*]|\d+[.)])\s+/', '', $i)) . '</li>', $items)) . '</' . $tag . '>';
                break;
            case 'image':
                $src = trim((string) ($blk['src'] ?? ''));
                if ($src === '' || !seo_safe_url($src)) break;
                $img = '<img loading="lazy" decoding="async" src="' . seo_img_url($src) . '" alt="' . seo_h($blk['alt'] ?? '') . '"' . seo_img_size($src) . '>';
                $link = trim((string) ($blk['link'] ?? ''));
                if ($link !== '' && seo_safe_url($link)) $img = '<a href="' . seo_h($link) . '">' . $img . '</a>';
                $content .= '<figure class="blog-figure">' . $img . (trim((string) ($blk['caption'] ?? '')) !== '' ? '<figcaption>' . seo_md_inline((string) $blk['caption']) . '</figcaption>' : '') . '</figure>';
                break;
            case 'quote':
                if (trim($text) === '') break;
                $content .= '<blockquote class="blog-quote">' . seo_md($text) . (trim((string) ($blk['cite'] ?? '')) !== '' ? '<cite>' . seo_h($blk['cite']) . '</cite>' : '') . '</blockquote>';
                break;
            case 'video':
                $id = seo_youtube_id((string) ($blk['url'] ?? ''));
                if ($id === '') break;
                $content .= '<figure class="blog-video"><div class="blog-video-frame"><iframe src="https://www.youtube-nocookie.com/embed/' . seo_h($id) . '" title="' . seo_h($blk['caption'] ?? 'Video') . '" loading="lazy" allow="accelerometer; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>'
                    . (trim((string) ($blk['caption'] ?? '')) !== '' ? '<figcaption>' . seo_h($blk['caption']) . '</figcaption>' : '') . '</figure>';
                break;
            case 'cta':
                if (trim((string) ($blk['label'] ?? '')) === '' || !seo_safe_url((string) ($blk['url'] ?? ''))) break;
                $content .= '<p class="blog-inline-cta">' . (trim($text) !== '' ? '<span>' . seo_md_inline($text) . '</span>' : '') . '<a class="btn-primary" href="' . seo_h($blk['url']) . '">' . seo_h($blk['label']) . '</a></p>';
                break;
            case 'html':
                if ($allowHtml) $content .= (string) ($blk['html'] ?? '');
                break;
        }
    }

    $out = '';
    if ($b['intro'] !== '') $out .= '<div class="blog-intro">' . seo_md($b['intro']) . '</div>';
    if ($b['toc'] && count($toc) >= 2) {
        $out .= '<nav class="blog-toc" aria-label="Table of contents"><p class="blog-toc-title">In this article</p><ol>';
        foreach ($toc as [$level, $label, $id]) $out .= '<li class="toc-h' . $level . '"><a href="' . seo_h($selfPath . '#' . $id) . '">' . seo_h($label) . '</a></li>';
        $out .= '</ol></nav>';
    }
    $out .= '<div class="blog-content">' . $content . '</div>';

    $faq = array_filter((array) $b['faq'], fn($f) => trim((string) ($f['q'] ?? '')) !== '' && trim((string) ($f['a'] ?? '')) !== '');
    if ($faq) {
        $id = seo_anchor('faq', $used);
        $out .= '<section class="blog-faq" aria-labelledby="' . $id . '"><h2 id="' . $id . '">Frequently Asked Questions</h2>';
        foreach ($faq as $f) $out .= '<details><summary>' . seo_h($f['q']) . '</summary><div>' . seo_md((string) $f['a']) . '</div></details>';
        $out .= '</section>';
    }
    $refs = array_filter((array) $b['references'], fn($r) => seo_safe_url((string) ($r['url'] ?? '')));
    if ($refs) {
        $out .= '<section class="blog-refs"><h2>References</h2><ol>';
        foreach ($refs as $r) {
            $label = trim((string) ($r['title'] ?? '')) !== '' ? $r['title'] : $r['url'];
            $out .= '<li><a href="' . seo_h($r['url']) . '" target="_blank" rel="noopener' . (!empty($r['nofollow']) ? ' nofollow' : '') . '">' . seo_h($label) . '</a></li>';
        }
        $out .= '</ol></section>';
    }
    return $out;
}

function seo_youtube_id(string $url): string
{
    if (preg_match('#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m)) return $m[1];
    return '';
}

/** Share links (no scripts, no tracking): Facebook, X, LinkedIn, WhatsApp, email. */
function seo_share_links(string $url, string $title): string
{
    $u = rawurlencode($url);
    $t = rawurlencode($title);
    $links = [
        ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' . $u],
        ['X', 'https://twitter.com/intent/tweet?url=' . $u . '&text=' . $t],
        ['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' . $u],
        ['WhatsApp', 'https://wa.me/?text=' . $t . '%20' . $u],
        ['Email', 'mailto:?subject=' . $t . '&body=' . $u],
    ];
    $out = '<div class="blog-share"><span>Share this post</span>';
    foreach ($links as [$name, $href]) $out .= '<a href="' . seo_h($href) . '" target="_blank" rel="noopener nofollow">' . seo_h($name) . '</a>';
    return $out . '</div>';
}

/** /blog/{slug}: one post. $key = its item key. $opt: preview. */
function seo_render_blog_post(string $key, array $snap, array $opt = []): string
{
    $site = seo_setting($snap, 'site');
    $siteUrl = seo_site_url($site);
    $b = seo_merge('blog', '', $snap['blogs'][$key] ?? []);
    [$top, $bottom] = seo_blog_shell($site);
    $self = seo_blog_path($b);
    $url = $siteUrl . '/' . $self;
    $author = $b['author'] !== '' ? $b['author'] : $site['blog_author'];
    $words = seo_word_count($b);
    $meta = [];
    if ($author !== '') $meta[] = 'By ' . seo_h($author);
    if ($b['published_date'] !== '') $meta[] = '<time datetime="' . seo_h(substr($b['published_date'], 0, 10)) . '">' . seo_h(seo_fmt_date($b['published_date'])) . '</time>';
    if ($b['updated_date'] !== '' && $b['updated_date'] !== $b['published_date']) $meta[] = 'Updated <time datetime="' . seo_h(substr($b['updated_date'], 0, 10)) . '">' . seo_h(seo_fmt_date($b['updated_date'])) . '</time>';
    $meta[] = max(1, (int) round($words / 200)) . ' min read';

    $h1 = $b['h1'] !== '' ? $b['h1'] : $b['title'];
    $body = seo_blog_banner($b['featured_image'], $b['category'] !== '' ? $b['category'] : $site['blog_label'], seo_inline($h1), implode(' &middot; ', $meta),
        [[$site['blog_label'], 'blog/'], [mb_strimwidth($b['title'], 0, 50, '…'), null]]);
    $body .= '<section class="section blog-post"><div class="container blog-wrap"><article class="blog-article">';
    if ($b['featured_image'] !== '') {
        $body .= '<figure class="blog-hero"><img src="' . seo_img_url($b['featured_image']) . '" alt="' . seo_h($b['image_alt']) . '"' . seo_img_size($b['featured_image']) . ' fetchpriority="high"></figure>';
    }
    // HTML blocks are only accepted when saved by someone allowed to add code (seo/inc/pages/blog.php).
    $body .= seo_blog_article($b, $self, true);
    $tags = array_values(array_filter(array_map('trim', explode(',', $b['tags']))));
    if ($tags) $body .= '<p class="blog-tags">' . implode('', array_map(fn($t) => '<span>' . seo_h($t) . '</span>', $tags)) . '</p>';
    $body .= seo_share_links($url, $b['title']);
    $body .= '</article></div></section>' . "\n";

    // Related posts: the ones picked, else the newest others.
    $public = seo_public_blogs($snap);
    $related = [];
    foreach ((array) $b['related'] as $rk) if (isset($public[$rk]) && $rk !== $key) $related[$rk] = $public[$rk];
    if (!$related) $related = array_slice(array_diff_key($public, [$key => 1]), 0, 3, true);
    if ($related) {
        $body .= '<section class="section section-dark blog-related"><div class="container"><h2 class="section-title">Related <em>Posts</em></h2>'
            . '<div class="blog-grid">' . implode('', array_map('seo_blog_card', array_slice($related, 0, 3))) . '</div></div></section>' . "\n";
    }
    if ($b['cta_on']) {
        $body .= seo_blog_cta($b['cta_heading'] !== '' ? $b['cta_heading'] : $site['cta_heading'], $b['cta_text'] !== '' ? $b['cta_text'] : $site['cta_text'],
            $b['cta_label'] !== '' ? $b['cta_label'] : $site['cta_label'], $b['cta_url'] !== '' ? $b['cta_url'] : $site['cta_url']);
    }

    $title = $b['meta_title'] !== '' ? $b['meta_title'] : $b['title'] . $site['title_suffix'];
    $desc = $b['meta_description'] !== '' ? $b['meta_description'] : ($b['excerpt'] !== '' ? $b['excerpt'] : mb_strimwidth(seo_text(seo_md($b['intro'])), 0, 158, '…'));
    $html = seo_set_description(seo_set_title($top, $title), $desc) . $body . "\n  " . $bottom;

    $pub = seo_iso_date($b['published_date']);
    $mod = seo_iso_date($b['updated_date'] !== '' ? $b['updated_date'] : $b['published_date']);
    $article = [
        '@context' => 'https://schema.org', '@type' => in_array($b['schema_type'], ['BlogPosting', 'Article', 'NewsArticle'], true) ? $b['schema_type'] : 'BlogPosting',
        'headline' => mb_substr($b['title'], 0, 110), 'description' => $desc,
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $b['canonical'] !== '' ? $b['canonical'] : $url],
        'author' => ['@type' => $b['author'] !== '' ? 'Person' : 'Organization', 'name' => $author],
        'publisher' => ['@type' => 'Organization', 'name' => $site['site_name'], 'logo' => ['@type' => 'ImageObject', 'url' => seo_abs($siteUrl, 'images/logo.webp')]],
        'wordCount' => $words,
    ];
    if ($b['featured_image'] !== '') $article['image'] = [seo_abs($siteUrl, $b['featured_image'])];
    if ($pub) $article['datePublished'] = $pub;
    if ($mod) $article['dateModified'] = $mod;
    if ($b['category'] !== '') $article['articleSection'] = $b['category'];
    if ($tags) $article['keywords'] = implode(', ', $tags);
    $schema = [$article];
    if ($faq = seo_schema_faq($b['faq'])) $schema[] = $faq;

    return seo_decorate($html, $snap, [
        'target' => 'blog', 'path' => $self,
        'title' => $title, 'description' => $desc, 'canonical' => $b['canonical'], 'index' => $b['index'], 'follow' => $b['follow'],
        'og_title' => $b['og_title'] !== '' ? $b['og_title'] : $b['title'], 'og_description' => $b['og_description'] !== '' ? $b['og_description'] : $desc,
        'og_image' => $b['og_image'] !== '' ? $b['og_image'] : $b['featured_image'], 'og_image_alt' => $b['og_image'] === '' ? $b['image_alt'] : '',
        'og_type' => 'article', 'article_dates' => [$pub, $mod],
        'schema' => $schema, 'schema_custom' => [$b['schema_custom']],
        'crumbs' => [[$site['blog_label'], 'blog/'], [$b['title'], null]],
        'blog_active' => true, 'base' => true, 'preview' => $opt['preview'] ?? '',
    ]);
}

// ---------------------------------------------------------------------------
// sitemap.xml and robots.txt
// ---------------------------------------------------------------------------

function seo_sitemap(array $snap): string
{
    $site = seo_setting($snap, 'site');
    $siteUrl = seo_site_url($site);
    $urls = [];
    foreach (seo_pages() as $file => $info) {
        $p = seo_merge('page', '', $snap['pages'][$file] ?? []);
        if (!$p['index']) continue;
        $loc = $siteUrl . '/' . seo_page_path($file, $p);
        if ($p['canonical'] !== '' && rtrim($p['canonical'], '/') !== rtrim($loc, '/')) continue; // only the canonical address belongs here
        $mod = max((int) @filemtime(SEO_SITE_DIR . '/' . $file), (int) strtotime((string) ($snap['meta']['page/' . $file]['published_at'] ?? '')));
        $urls[] = [$loc, $mod, $file === 'index.html' ? '1.0' : '0.8'];
    }
    if (!empty($site['blog_on'])) {
        $posts = seo_public_blogs($snap);
        if ($posts) {
            $urls[] = [$siteUrl . '/blog/', max(array_map(fn($b) => (int) strtotime($b['updated_date'] ?: $b['published_date']), $posts)), '0.7'];
            foreach ($posts as $b) {
                if (!$b['index'] || ($b['canonical'] !== '' && !seo_is_own_url($b['canonical']))) continue;
                $urls[] = [$siteUrl . '/' . seo_blog_path($b), (int) strtotime($b['updated_date'] ?: $b['published_date']), '0.6'];
            }
        }
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as [$loc, $mod, $prio]) {
        $xml .= '  <url><loc>' . seo_h($loc) . '</loc>' . ($mod > 0 ? '<lastmod>' . date('Y-m-d', $mod) . '</lastmod>' : '') . '<priority>' . $prio . '</priority></url>' . "\n";
    }
    return $xml . '</urlset>' . "\n";
}

function seo_robots(array $snap): string
{
    $site = seo_setting($snap, 'site');
    $txt = rtrim(str_replace("\r\n", "\n", (string) $site['robots_txt'])) . "\n";
    if (!empty($site['sitemap']) && stripos($txt, 'sitemap:') === false) $txt .= "\nSitemap: " . seo_site_url($site) . "/sitemap.xml\n";
    return $txt;
}

// ---------------------------------------------------------------------------
// Answering a visitor's request
// ---------------------------------------------------------------------------

/** The requested address relative to the site's folder, without slashes at the ends: "about.html", "blog/x", "". */
function seo_request_path(): string
{
    $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    $base = site_base();
    if (strpos($path, $base) === 0) $path = substr($path, strlen($base));
    return trim($path, '/');
}

/** Send a page, with a 304 when the browser already has this exact version. Ends the request. */
function seo_send(string $body, string $type = 'text/html; charset=utf-8', int $status = 200): void
{
    $etag = '"' . substr(md5($body), 0, 20) . '"';
    header('Content-Type: ' . $type);
    header('Cache-Control: no-cache');
    header('ETag: ' . $etag);
    if ($status === 200 && trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    http_response_code($status);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $body;
    exit;
}

function seo_redirect(string $to, int $code = 301): void
{
    if (!preg_match('#^https?://#i', $to)) $to = site_base() . ltrim($to, '/');
    // Keep the visitor's query (?utm_source=…) unless the target sets its own.
    $query = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
    if ($query !== '' && strpos($to, '?') === false) $to .= '?' . $query;
    $to = preg_replace('/[\r\n]/', '', $to);
    if (strpos($to, '//') === 0) $to = '/' . ltrim($to, '/'); // never "//other-site"
    header('Cache-Control: no-cache');
    header('Location: ' . $to, true, in_array($code, [301, 302, 307, 308], true) ? $code : 301);
    exit;
}

/** The current address of the page or post that used to live at $path, or ''. */
function seo_moved_to(array $snap, string $path): string
{
    if ($path === '') return '';
    $path = strtolower($path);
    foreach ($snap['pages'] as $file => $p) {
        $p = seo_merge('page', '', $p);
        if (seo_page_exists($file) && in_array($path, array_map('strtolower', $p['old_paths']), true)) return seo_page_path($file, $p);
    }
    foreach (seo_public_blogs($snap) as $b) {
        if (in_array($path, array_map('strtolower', $b['old_paths']), true)) return 'blog/' . $b['slug'];
    }
    return '';
}

/** A redirect saved in Settings for this address, or null. */
function seo_find_redirect(array $site, string $path): ?array
{
    foreach ((array) $site['redirects'] as $r) {
        $from = trim((string) ($r['from'] ?? ''));
        if ($from === '') continue;
        if (preg_match('#^https?://#i', $from)) $from = (string) parse_url($from, PHP_URL_PATH);
        if (strcasecmp(trim($from, '/'), $path) === 0 && trim((string) ($r['to'] ?? '')) !== '') return $r;
    }
    return null;
}

/** The blog post whose slug this is: its key, or ''. */
function seo_blog_by_slug(array $snap, string $slug): string
{
    foreach (seo_public_blogs($snap) as $key => $b) if ($b['slug'] === $slug) return $key;
    return '';
}

/**
 * Answer the request. .htaccess (and .router.php) send here:
 *   ?seo_page=about.html     a page of the site
 *   ?seo_blog= / =slug       the blog list / a post
 *   ?seo_special=sitemap.xml | robots.txt
 *   ?seo_path=1              any other address: a page's new slug, a saved redirect, or "not found"
 */
function seo_serve(): void
{
    $page = is_string($_GET['seo_page'] ?? null) ? basename($_GET['seo_page']) : '';
    try {
        $snap = seo_live();
        $site = seo_setting($snap, 'site');
        $path = seo_request_path();

        $special = (string) ($_GET['seo_special'] ?? '');
        if ($special === 'sitemap.xml') {
            if (empty($site['sitemap'])) send_not_found();
            seo_send(seo_sitemap($snap), 'application/xml; charset=utf-8');
        }
        if ($special === 'robots.txt') seo_send(seo_robots($snap), 'text/plain; charset=utf-8');

        if ($r = seo_find_redirect($site, $path)) seo_redirect((string) $r['to'], (int) ($r['code'] ?? 301));

        if (isset($_GET['seo_blog'])) {
            $slug = is_string($_GET['seo_blog']) ? $_GET['seo_blog'] : '';
            if (empty($site['blog_on'])) send_not_found();
            if ($slug === '') seo_send(seo_render_blog_list($snap, max(1, (int) ($_GET['pg'] ?? 1))));
            $key = seo_blog_by_slug($snap, $slug);
            if ($key === '') {
                if (($to = seo_moved_to($snap, 'blog/' . $slug)) !== '') seo_redirect($to, 301);
                send_not_found();
            }
            seo_send(seo_render_blog_post($key, $snap));
        }

        if ($page !== '' && seo_page_exists($page)) {
            // A page whose address was changed: its old address moves there for good.
            $p = seo_merge('page', '', $snap['pages'][$page] ?? []);
            $own = seo_page_path($page, $p);
            if ($own !== $page && $page !== 'index.html' && strcasecmp($path, $own) !== 0) seo_redirect($own, 301);
            seo_send(seo_render_page($page, $snap));
        }
        if ($page === '404.html') send_not_found();

        // Any other address: is it a page's new slug?
        foreach ($snap['pages'] as $file => $p) {
            $own = seo_page_path($file, seo_merge('page', '', $p));
            if (seo_page_exists($file) && $file !== 'index.html' && strcasecmp($own, $path) === 0) {
                // "/about-us/" would break the page's relative links (css/, images/): one address only.
                $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
                if (substr($uri, -1) === '/' || $own !== $path) seo_redirect($own, 301);
                seo_send(seo_render_page($file, $snap));
            }
        }
        // An address a page or post had before its slug was changed.
        if (($to = seo_moved_to($snap, $path)) !== '') seo_redirect($to, 301);
        send_not_found();
    } catch (Throwable $e) {
        error_log('seo_serve: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        // Never a broken page: the plain file as it is.
        if ($page !== '' && is_file(SEO_SITE_DIR . '/' . $page) && preg_match('/^[a-z0-9-]+\.html$/', $page)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile(SEO_SITE_DIR . '/' . $page);
            exit;
        }
        if (($_GET['seo_special'] ?? '') === 'robots.txt' && is_file(SEO_SITE_DIR . '/robots.txt')) {
            header('Content-Type: text/plain; charset=utf-8');
            readfile(SEO_SITE_DIR . '/robots.txt');
            exit;
        }
        send_not_found();
    }
}
