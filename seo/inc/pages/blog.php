<?php
/**
 * Blog posts: the list, and the editor for one post. Every post follows the same
 * template (api/seo-site.php → seo_render_blog_post): banner with the H1, author and
 * dates, featured image, introduction, table of contents, sections (H2 / H3, text,
 * pictures, lists, quotes, videos, buttons), FAQs, references, share links, related
 * posts and a call to action, with BlogPosting, FAQ and breadcrumb schema.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

/** Section types: type => [button label, icon]. "html" only for people allowed to add code. */
const SEO_BLOCKS = [
    'h2' => ['H2 heading', 'list'], 'h3' => ['H3 subheading', 'list'], 'text' => ['Text', 'edit'],
    'image' => ['Image', 'download'], 'list' => ['Bullet list', 'list'], 'quote' => ['Quote', 'chat'],
    'video' => ['YouTube video', 'music'], 'cta' => ['Button', 'flag'], 'html' => ['HTML (code)', 'sliders'],
];

/** The post from the editor's form: [data, errors that stop publishing]. */
function seo_parse_blog(string $key): array
{
    $errors = [];
    $old = $key !== '' && $key !== 'new' ? seo_draft('blog', $key) : seo_defaults('blog');
    $b = seo_defaults('blog');
    foreach (['title' => 200, 'h1' => 200, 'meta_title' => 200, 'meta_description' => 400, 'excerpt' => 400, 'image_alt' => 300,
        'author' => 100, 'category' => 60, 'tags' => 300, 'og_title' => 200, 'og_description' => 400, 'cta_heading' => 200, 'cta_label' => 60] as $f => $max) {
        $b[$f] = seo_post_text($f, $max);
    }
    $b['slug'] = seo_slugify(seo_post_text('slug', 120)) ?: seo_slugify($b['title']);
    $b['intro'] = seo_post_text('intro', 5000, true);
    $b['cta_text'] = seo_post_text('cta_text', 600);
    $b['cta_url'] = seo_post_text('cta_url', 500);
    if ($b['cta_url'] !== '' && !seo_safe_url($b['cta_url'])) { $errors[] = 'The call-to-action button link isn\'t a valid address.'; $b['cta_url'] = ''; }
    $b['cta_on'] = seo_post_bool('cta_on');
    $b['toc'] = seo_post_bool('toc');
    $b['index'] = seo_post_bool('index');
    $b['follow'] = seo_post_bool('follow');
    $canonical = seo_post_text('canonical', 500);
    if ($canonical !== '' && !preg_match('#^https?://[^\s"<>]+$#i', $canonical)) $errors[] = 'The canonical URL must be a full address starting with https://';
    $b['canonical'] = $canonical;
    $b['featured_image'] = seo_clean_image(seo_post_text('featured_image', 500));
    $b['og_image'] = seo_clean_image(seo_post_text('og_image', 500));
    foreach (['published_date', 'updated_date'] as $f) {
        $d = seo_post_text($f, 10);
        $b[$f] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
    }
    $b['schema_type'] = in_array($_POST['schema_type'] ?? '', ['BlogPosting', 'Article', 'NewsArticle'], true) ? $_POST['schema_type'] : 'BlogPosting';
    $b['schema_custom'] = seo_post_text('schema_custom', 20000, true);
    if ($problem = seo_json_problem($b['schema_custom'])) $errors[] = $problem;
    $b['faq'] = seo_post_faq();

    $b['references'] = [];
    foreach ((array) ($_POST['refs'] ?? []) as $r) {
        if (!is_array($r)) continue;
        $url = trim(mb_substr((string) ($r['url'] ?? ''), 0, 500));
        $title = trim(mb_substr((string) ($r['title'] ?? ''), 0, 200));
        if ($url === '' && $title === '') continue;
        if (!seo_safe_url($url)) { $errors[] = 'Reference "' . ($title ?: $url) . '" needs a valid web address.'; continue; }
        $b['references'][] = ['title' => $title, 'url' => $url, 'nofollow' => !empty($r['nofollow'])];
    }
    $b['related'] = array_values(array_filter(array_map(fn($k) => preg_replace('/[^a-z0-9]/', '', (string) $k), (array) ($_POST['related'] ?? []))));

    // Sections. HTML blocks: only kept as they were, unless this person may add code.
    $mayHtml = seo_can('code_publish');
    $oldHtml = [];
    foreach ($old['blocks'] as $blk) if (($blk['type'] ?? '') === 'html') $oldHtml[] = (string) ($blk['html'] ?? '');
    $b['blocks'] = [];
    foreach ((array) ($_POST['blocks'] ?? []) as $blk) {
        if (!is_array($blk) || !isset(SEO_BLOCKS[$blk['type'] ?? ''])) continue;
        $type = $blk['type'];
        $t = fn($k, $max = 300) => trim(str_replace("\r\n", "\n", mb_substr((string) ($blk[$k] ?? ''), 0, $max)));
        switch ($type) {
            case 'h2': case 'h3': $row = ['type' => $type, 'text' => preg_replace('/\s+/u', ' ', $t('text', 200))]; break;
            case 'text': $row = ['type' => $type, 'text' => $t('text', 20000)]; break;
            case 'list': $row = ['type' => $type, 'items' => $t('items', 5000), 'ordered' => !empty($blk['ordered'])]; break;
            case 'quote': $row = ['type' => $type, 'text' => $t('text', 2000), 'cite' => $t('cite', 200)]; break;
            case 'image': $row = ['type' => $type, 'src' => seo_clean_image($t('src', 500)), 'alt' => $t('alt', 300), 'caption' => $t('caption', 300), 'link' => seo_safe_url($t('link', 500)) ? $t('link', 500) : '']; break;
            case 'video':
                $row = ['type' => $type, 'url' => $t('url', 300), 'caption' => $t('caption', 200)];
                if ($row['url'] !== '' && seo_youtube_id($row['url']) === '') $errors[] = 'The video "' . $row['url'] . '" isn\'t a YouTube link.';
                break;
            case 'cta': $row = ['type' => $type, 'text' => $t('text', 300), 'label' => $t('label', 60), 'url' => seo_safe_url($t('url', 500)) ? $t('url', 500) : '']; break;
            case 'html':
                $html = (string) ($blk['html'] ?? '');
                if (!$mayHtml && !in_array($html, $oldHtml, true)) { $errors[] = 'HTML sections can only be added or changed by the Software Team, so that one wasn\'t saved.'; continue 2; }
                $row = ['type' => $type, 'html' => mb_substr($html, 0, 50000)];
                break;
            default: continue 2;
        }
        $empty = implode('', array_map(fn($v) => is_string($v) ? $v : '', array_diff_key($row, ['type' => 1, 'ordered' => 1]))) === '';
        if (!$empty) $b['blocks'][] = $row;
        if (count($b['blocks']) >= 200) break;
    }
    return [$b, $errors];
}

function seo_page_blog(): void
{
    $key = preg_replace('/[^a-z0-9]/', '', (string) ($_GET['key'] ?? ''));
    if ($key !== '') seo_blog_edit($key);
    if (($_GET['view'] ?? '') === 'template') seo_blog_template();
    seo_blog_list();
}

/** A post's look on the website, framed: Desktop / Phone, scaled to fit (seo.js, data-pv). */
function seo_device_preview(string $src, string $iframeName, array $views = [], string $extraBar = ''): string
{
    $tabs = '';
    foreach ($views as $i => [$label, $url]) {
        $tabs .= '<button type="button" data-pv-src="' . h($url) . '"' . ($i === 0 ? ' class="on" aria-pressed="true"' : ' aria-pressed="false"') . '>' . h($label) . '</button>';
    }
    return '<div class="dv-bar">'
        . ($tabs !== '' ? '<div class="dv-seg" role="group" aria-label="What to show">' . $tabs . '</div>' : '')
        . $extraBar . '<span class="grow"></span>'
        . '<div class="dv-seg" role="group" aria-label="Screen size">'
        . '<button type="button" data-pv-device="desktop" class="on" aria-pressed="true">Desktop</button>'
        . '<button type="button" data-pv-device="phone" aria-pressed="false">' . icon('phone', 14) . '<span>Phone</span></button></div>'
        . '</div>'
        . '<div class="dv-stage"><div class="dv-frame"><iframe name="' . h($iframeName) . '"' . ($src !== '' ? ' src="' . h($src) . '"' : '')
        . ' title="Preview of the post on the website"></iframe><div class="dv-loading" aria-hidden="true">Loading…</div></div></div>';
}

/** Blog posts → Blog template: an example post on the website's own look. */
function seo_blog_template(): void
{
    require_once __DIR__ . '/../blog-sample.php';
    $post = admin_url('', ['preview' => 'blog-sample']);
    $list = admin_url('', ['preview' => 'blog-sample-list']);
    $parts = '';
    foreach (seo_blog_template_parts() as $i => [$name, $what, $field]) {
        $parts .= '<li><span class="tpl-n">' . ($i + 1) . '</span><div><b>' . h($name) . '</b><p>' . $what . '</p><small>Filled in from: ' . h($field) . '</small></div></li>';
    }
    $body = page_head('Blog template', 'How a blog post looks on the website once it is live. This one is an example: every post you write gets the same design, you only fill in the fields.',
            btn_link('All posts', admin_url('blog'), 'ghost', 'left')
            . btn_link('Start a post from this template', admin_url('blog', ['key' => 'new', 'from' => 'sample']), 'primary', 'plus'))
        . '<section class="card dv dv-page" data-pv>'
        . seo_device_preview($post, 'seo-template', [['A blog post', $post], ['The blog page', $list]],
            '<a class="btn sm ghost" data-pv-open href="' . h($post) . '" target="_blank" rel="noopener">' . icon('external', 14) . '<span>Open full size</span></a>')
        . '</section>'
        . card('What each part is', '<ol class="tpl-parts">' . $parts . '</ol><p class="hint">Only the parts you fill in are shown: a post without FAQs simply has no FAQ section. The example isn\'t on the website; nothing here is published.</p>');
    seo_render('Blog template', $body, 'blog');
}

/** A post's state for lists: [label, tone]. */
function seo_blog_state(array $row): array
{
    $live = seo_decode($row['live_json']);
    if ($live === null) return ['Draft', 'info'];
    $b = seo_merge('blog', '', $live);
    if ($b['published_date'] !== '' && $b['published_date'] > date('Y-m-d')) return ['Scheduled ' . date('M j', strtotime($b['published_date'])), 'gold'];
    return seo_status($row) === 'changed' ? ['Live · unpublished changes', 'warn'] : ['Live', 'good'];
}

function seo_blog_list(): void
{
    $view = get_choice('view', ['all', 'live', 'drafts'], 'all');
    $rows = seo_rows('blog');
    $drafts = [];
    foreach ($rows as $r) $drafts[$r['item_key']] = seo_merge('blog', '', seo_decode($r['draft_json']) ?? []);
    $counts = ['all' => count($rows), 'live' => 0, 'drafts' => 0];
    foreach ($rows as $r) $counts[$r['live_json'] === null ? 'drafts' : 'live']++;
    $site = seo_setting(seo_live(), 'site');

    $list = '';
    foreach ($rows as $r) {
        if ($view === 'live' && $r['live_json'] === null) continue;
        if ($view === 'drafts' && $r['live_json'] !== null) continue;
        $b = $drafts[$r['item_key']];
        [$state, $tone] = seo_blog_state($r);
        $issues = seo_check_blog($r['item_key'], $b, $drafts);
        $edit = admin_url('blog', ['key' => $r['item_key']]);
        $thumb = $b['featured_image'] !== '' ? '<img src="' . h(preg_match('#^https?://#', $b['featured_image']) ? $b['featured_image'] : SITE_BASE . $b['featured_image']) . '" alt="">' : icon('book', 22);
        $list .= '<tr><td><div class="seo-postcell"><span class="seo-thumb sm">' . $thumb . '</span><span><a class="row-link" href="' . h($edit) . '"><b>' . h($b['title'] ?: 'Untitled post') . '</b></a>'
            . '<span class="cell-sub">/blog/' . h($b['slug']) . '</span></span></div></td>'
            . '<td>' . badge($state, $tone) . '</td>'
            . '<td class="small nowrap">' . h($b['published_date'] !== '' ? date('M j, Y', strtotime($b['published_date'])) : '—') . '<span class="cell-sub">' . h($b['author'] ?: $site['blog_author']) . '</span></td>'
            . '<td>' . seo_issue_counts($issues) . '</td>'
            . '<td class="small">' . h(fmt_ago((int) strtotime($r['updated_at']))) . '<span class="cell-sub">' . h($r['updated_by']) . '</span></td>'
            . '<td class="nowrap">' . btn_link('Edit', $edit, 'sm', 'edit')
            . ($r['live_json'] !== null ? ' ' . btn_link('View', SITE_BASE . 'blog/' . $b['slug'], 'sm ghost', 'external', ' target="_blank" rel="noopener"') : '') . '</td></tr>';
    }
    $body = page_head('Blog posts', 'Write a post with the blog template: fill in the fields, preview it, then publish. No code needed.',
            btn_link('Write a new post', admin_url('blog', ['key' => 'new']), 'primary', 'plus')
            . btn_link('Blog template', admin_url('blog', ['view' => 'template']), '', 'book')
            . btn_link('Blog page', SITE_BASE . 'blog/', 'ghost', 'external', ' target="_blank" rel="noopener"'))
        . tabs_html([
            ['label' => 'All', 'href' => admin_url('blog'), 'on' => $view === 'all', 'count' => $counts['all']],
            ['label' => 'Published', 'href' => admin_url('blog', ['view' => 'live']), 'on' => $view === 'live', 'count' => $counts['live']],
            ['label' => 'Drafts', 'href' => admin_url('blog', ['view' => 'drafts']), 'on' => $view === 'drafts', 'count' => $counts['drafts']],
        ])
        . ($list !== ''
            ? '<div class="table"><table class="tbl"><thead><tr><th>Post</th><th>Status</th><th>Date</th><th>Checks</th><th>Last change</th><th></th></tr></thead><tbody>' . $list . '</tbody></table></div>'
            : empty_state($rows ? 'Nothing here' : 'No blog posts yet', $rows ? '' : 'Click <b>Write a new post</b> to start, or open the <a href="' . h(admin_url('blog', ['view' => 'template'])) . '">blog template</a> to see how a post will look. The blog page and the menu link appear once the first post is published.', 'book'));
    if (empty($site['blog_on'])) $body = '<div class="callout warn">' . icon('alert', 16) . '<span>The blog is switched off under Settings, so posts aren\'t shown on the website.</span></div>' . $body;
    seo_render('Blog posts', $body, 'blog');
}

function seo_blog_edit(string $key): void
{
    $isNew = $key === 'new';
    $row = $isNew ? null : seo_row('blog', $key);
    if (!$isNew && (!$row || $row['deleted_at'] !== null)) { flash('That post wasn\'t found (it may have been deleted; see Change history).', 'err'); redirect(admin_url('blog')); }
    $back = $isNew ? admin_url('blog', ['key' => 'new']) : admin_url('blog', ['key' => $key]);
    $tab = get_choice('tab', ['edit', 'history'], 'edit');
    $site = seo_setting(seo_live(), 'site');

    $others = [];
    foreach (seo_rows('blog') as $r) if ($r['item_key'] !== $key) $others[$r['item_key']] = seo_merge('blog', '', seo_decode($r['draft_json']) ?? []);

    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        $name = $row ? '"' . ($row['title'] ?: 'Untitled post') . '"' : 'the post';
        if (!$isNew && $do === 'discard') { seo_discard('blog', $key); seo_done('discard', $name, $back); }
        if (!$isNew && $do === 'unpublish') { seo_unpublish('blog', $key); seo_done('unpublish', $name, $back); }
        if (!$isNew && $do === 'delete') { seo_delete('blog', $key); seo_done('delete', $name, admin_url('blog')); }

        [$b, $errors] = seo_parse_blog($key);
        if ($b['slug'] !== '' && seo_blog_slug_taken($b['slug'], $key, $others)) {
            $errors[] = 'Another post already uses /blog/' . $b['slug'] . ': the address was changed to keep them apart.';
            $b['slug'] .= '-' . substr(bin2hex(random_bytes(2)), 0, 3);
        }
        if ($isNew) $key = bin2hex(random_bytes(4));
        $back = admin_url('blog', ['key' => $key]);
        $name = '"' . ($b['title'] ?: 'Untitled post') . '"';

        if ($do === 'publish') {
            $live = $row ? seo_decode($row['live_json']) : null;
            if ($b['published_date'] === '') $b['published_date'] = date('Y-m-d');
            // Already live and the words changed: today becomes the "Updated" date (unless one was typed).
            if ($live !== null && $b['updated_date'] === (string) ($live['updated_date'] ?? '') && $b['published_date'] < date('Y-m-d')
                && array_intersect(seo_changed_fields($live, $b), ['title', 'h1', 'intro', 'blocks', 'faq'])) {
                $b['updated_date'] = date('Y-m-d');
            }
            $issues = seo_check_blog($key, $b, $others);
            foreach ($issues as [$tone, $msg]) if ($tone === 'crit') $errors[] = $msg;
        }
        seo_save_draft('blog', $key, $b, $b['title'] ?: 'Untitled post');
        if ($do === 'publish') {
            if ($errors) {
                foreach (array_unique($errors) as $e) flash($e, 'err');
                flash('Saved as a draft, but not published: fix the problems above first.', 'err');
                redirect($back);
            }
            seo_publish('blog', $key);
            $when = $b['published_date'] > date('Y-m-d') ? 'It will appear on ' . date('F j, Y', strtotime($b['published_date'])) . '.' : '';
            seo_done('publish', $name, $back, $when);
        }
        foreach (array_unique($errors) as $e) flash($e, 'err');
        seo_done('save', $name, $back);
    }

    $b = $isNew ? seo_defaults('blog') : seo_draft('blog', $key);
    $fromSample = $isNew && ($_GET['from'] ?? '') === 'sample';
    if ($fromSample) {
        // "Start a post from this template": the example's structure, to change into the real thing.
        require_once __DIR__ . '/../blog-sample.php';
        $b = seo_merge('blog', '', ['published_date' => '', 'related' => []] + seo_blog_samples()['sample']);
    }
    if ($isNew) $b['author'] = (string) ($_SESSION['seo_name'] ?? '') !== 'Owner' ? (string) ($_SESSION['seo_name'] ?? '') : '';
    $title = $isNew ? 'New blog post' : ($b['title'] ?: 'Untitled post');
    [$state, $tone] = $row ? seo_blog_state($row) : ['Not saved yet', 'muted'];
    $siteUrl = seo_site_url($site);

    $head = page_head($title, ($b['slug'] !== '' ? h('/blog/' . $b['slug']) . ' · ' : '') . badge($state, $tone),
        btn_link('All posts', admin_url('blog'), 'sm ghost', 'left')
        . ($row && $row['live_json'] !== null ? btn_link('View live post', SITE_BASE . 'blog/' . seo_merge('blog', '', seo_decode($row['live_json']))['slug'], 'sm ghost', 'external', ' target="_blank" rel="noopener"') : ''));
    if (!$isNew) {
        $head .= tabs_html([
            ['label' => 'Edit', 'href' => $back, 'on' => $tab === 'edit'],
            ['label' => 'Change history', 'href' => admin_url('blog', ['key' => $key, 'tab' => 'history']), 'on' => $tab === 'history'],
        ]);
        if ($tab === 'history') seo_render($title . ' · History', $head . card('Versions of this post', seo_history_html($row, $back)), 'blog');
    }

    // 1. The basics
    $basics = seo_input('title', 'Blog title', $b['title'], ['max' => 200, 'wide' => true, 'required' => true, 'len' => [20, 70], 'placeholder' => 'e.g. The Best Drag Brunch in Wilton Manors',
            'hint' => 'Shown on the blog list and in Google (unless a meta title is set below).'])
        . '<div class="form-grid">'
        . seo_input('slug', 'URL slug', $b['slug'], ['max' => 120, 'attrs' => ' data-slug-from="#f-title"' . ($b['slug'] === '' ? ' data-auto="1"' : ''), 'placeholder' => 'best-drag-brunch-wilton-manors',
            'hint' => '<code>' . h($siteUrl) . '/blog/<b data-slug-show>' . h($b['slug']) . '</b></code> — short, lowercase, with the main keyword. Changing it later is safe: the old address redirects here.'
                . seo_old_paths_note($b['old_paths'])])
        . seo_input('h1', 'H1 main heading', $b['h1'], ['max' => 200, 'placeholder' => 'Same as the title', 'hint' => 'The big heading on the post. <code>*word*</code> = gold accent.'])
        . '</div><div class="form-grid">'
        . seo_input('author', 'Author name', $b['author'], ['max' => 100, 'placeholder' => $site['blog_author']])
        . seo_input('category', 'Category', $b['category'], ['max' => 60, 'placeholder' => 'Events, Food & Drinks, News…'])
        . seo_input('published_date', 'Published date', $b['published_date'], ['type' => 'date', 'max' => 10, 'hint' => 'Blank = the day you publish. A future date schedules the post.'])
        . seo_input('updated_date', 'Updated date', $b['updated_date'], ['type' => 'date', 'max' => 10, 'hint' => 'Set automatically when a live post is changed.'])
        . '</div>'
        . seo_input('tags', 'Tags', $b['tags'], ['max' => 300, 'wide' => true, 'placeholder' => 'drag show, brunch, wilton manors', 'hint' => 'Separated by commas.'])
        . seo_textarea('excerpt', 'Short summary (excerpt)', $b['excerpt'], ['rows' => 2, 'max' => 400, 'wide' => true, 'len' => [70, 200], 'hint' => 'Shown on the blog list cards.']);

    $image = seo_image_field('featured_image', 'Featured image', $b['featured_image'], 'Shown at the top of the post, on the blog list and when shared. Landscape, at least 1200 px wide.', '', true)
        . seo_input('image_alt', 'Image alt text', $b['image_alt'], ['max' => 300, 'wide' => true, 'len' => [10, 125], 'placeholder' => 'Describe the picture: "Drag queen performing on stage at Alibi Monkey Bar"']);

    // 2. Content
    $blocksHtml = '';
    foreach (array_values($b['blocks']) as $i => $blk) $blocksHtml .= seo_block_row($i, $blk);
    $templates = '';
    $adders = '';
    $mayHtml = seo_can('code_publish');
    foreach (SEO_BLOCKS as $type => [$label, $ico]) {
        if ($type === 'html' && !$mayHtml) continue;
        $templates .= '<template data-block-tpl="' . $type . '">' . seo_block_row(0, ['type' => $type]) . '</template>';
        $adders .= '<button class="btn sm" type="button" data-block-add="' . $type . '">' . icon($ico, 14) . '<span>' . h($label) . '</span></button>';
    }
    $content = seo_textarea('intro', 'Introduction', $b['intro'], ['rows' => 5, 'max' => 5000, 'wide' => true, 'md' => true,
            'hint' => 'The opening paragraphs, before the table of contents. Use the main keyword in the first sentence.'])
        . seo_switch('toc', 'Table of contents', $b['toc'], 'Built from the H2 and H3 headings below (shown when there are at least two).')
        . seo_md_help()
        . '<div class="blocks" data-blocks data-repeater="blocks"><div data-rows>' . $blocksHtml . '</div>' . $templates
        . '<div class="blocks-add"><span class="muted small">Add a section:</span>' . $adders . '</div></div>';

    // 3. FAQs, references, related, CTA
    $refs = seo_repeater('refs', $b['references'], function ($i, $r) {
        return '<div class="form-grid">' . seo_input("refs[$i][title]", 'Source title', (string) ($r['title'] ?? ''), ['max' => 200, 'placeholder' => 'Wilton Manors Pride Guide'])
            . seo_input("refs[$i][url]", 'Address', (string) ($r['url'] ?? ''), ['max' => 500, 'type' => 'url', 'placeholder' => 'https://…'])
            . '<label class="check"><input type="checkbox" name="refs[' . $i . '][nofollow]" value="1"' . (!empty($r['nofollow']) ? ' checked' : '') . '> nofollow</label></div>';
    }, 'Add a reference', 30);

    $related = '';
    foreach ($others as $k => $o) {
        $related .= '<label class="check"><input type="checkbox" name="related[]" value="' . h($k) . '"' . (in_array($k, $b['related'], true) ? ' checked' : '') . '> ' . h($o['title'] ?: 'Untitled') . '</label>';
    }
    $related = $related !== '' ? '<div class="seo-checks">' . $related . '</div><p class="hint">None ticked = the three newest posts.</p>' : '<p class="muted small">Other posts will be listed here. Until then the newest posts are shown.</p>';

    $cta = seo_switch('cta_on', 'Show the call-to-action box', $b['cta_on'], 'At the end of the post. Blank fields use the defaults from Settings.')
        . '<div class="form-grid">'
        . seo_input('cta_heading', 'Heading', $b['cta_heading'], ['max' => 200, 'placeholder' => $site['cta_heading']])
        . seo_input('cta_label', 'Button text', $b['cta_label'], ['max' => 60, 'placeholder' => $site['cta_label']])
        . seo_input('cta_url', 'Button link', $b['cta_url'], ['max' => 500, 'placeholder' => $site['cta_url']])
        . '</div>' . seo_textarea('cta_text', 'Text', $b['cta_text'], ['rows' => 2, 'max' => 600, 'wide' => true, 'placeholder' => $site['cta_text']]);

    // 4. SEO and social
    $metaTitle = $b['meta_title'] !== '' ? $b['meta_title'] : ($b['title'] !== '' ? $b['title'] . $site['title_suffix'] : 'Your post title' . $site['title_suffix']);
    $seo = seo_serp($siteUrl . '/blog/' . ($b['slug'] ?: '…'), $metaTitle, $b['meta_description'] ?: ($b['excerpt'] ?: 'Your meta description…'), '#f-meta_title', '#f-meta_description')
        . seo_input('meta_title', 'Meta title', $b['meta_title'], ['max' => 200, 'wide' => true, 'len' => SEO_TITLE_LEN, 'placeholder' => 'Blank = title + "' . trim($site['title_suffix']) . '"'])
        . seo_textarea('meta_description', 'Meta description', $b['meta_description'], ['rows' => 3, 'max' => 400, 'wide' => true, 'len' => SEO_DESC_LEN, 'placeholder' => 'Blank = the summary'])
        . seo_input('canonical', 'Canonical URL', $b['canonical'], ['max' => 500, 'wide' => true, 'placeholder' => 'Blank = this post\'s own address', 'hint' => 'Only when the post was first published somewhere else.'])
        . '<div class="seo-switches">' . seo_switch('index', 'Index (show in Google)', $b['index']) . seo_switch('follow', 'Follow links', $b['follow']) . '</div>';

    $social = '<div class="seo-split"><div>'
        . seo_input('og_title', 'Social title', $b['og_title'], ['max' => 200, 'wide' => true, 'placeholder' => 'Blank = the post title'])
        . seo_textarea('og_description', 'Social description', $b['og_description'], ['rows' => 2, 'max' => 400, 'wide' => true, 'placeholder' => 'Blank = the meta description'])
        . seo_image_field('og_image', 'Social image', $b['og_image'], 'Blank = the featured image. Best 1200 × 630.', '', true)
        . '</div>' . seo_og_card(parse_url($siteUrl, PHP_URL_HOST) ?: 'alibiwiltonmanor.com', $b['og_title'] ?: ($b['title'] ?: 'Post title'), $b['og_description'] ?: ($b['meta_description'] ?: $b['excerpt']),
            $b['og_image'] ?: $b['featured_image'], ['#f-og_title', '#f-og_description', '[name="og_image"]']) . '</div>';

    $schema = seo_select('schema_type', 'Article schema type', ['BlogPosting' => 'BlogPosting (recommended)', 'Article' => 'Article', 'NewsArticle' => 'NewsArticle'], $b['schema_type'], ['sm' => true,
            'hint' => 'Added for you with the headline, image, author, dates and publisher. FAQ and breadcrumb schema are added too.'])
        . seo_textarea('schema_custom', 'Extra schema (JSON-LD, optional)', $b['schema_custom'], ['rows' => 6, 'max' => 20000, 'code' => true, 'wide' => true, 'placeholder' => '{ "@context": "https://schema.org", "@type": "Event", … }']);

    $issues = $isNew ? [] : seo_check_blog($key, $b, $others);
    $side = card('Publish', ($row ? seo_row_meta($row) : '<p class="muted small">Not saved yet.</p>')
        . '<button type="button" class="btn dv-open-btn" data-pv-toggle aria-expanded="false">' . icon('phone', 16) . '<span>Live preview</span></button>'
        . seo_actions([
            'status' => seo_status($row), 'publish' => true,
            'preview' => admin_url('', ['preview' => 'blog', 'key' => $isNew ? '' : $key]),
            'unpublish' => 'Take this post off the website? It stays here as a draft.',
            'delete' => $isNew ? '' : 'Delete this post? It goes off the website and out of this list. It can be restored from Change history.',
        ]), '', 'seo-sticky')
        . ($isNew ? '' : card('Checks', seo_issues_html($issues) . '<p class="hint">Updated when you save. A post can\'t be published without a title and a free address.</p>'))
        . card('Insert a link', '<p class="muted small">Click in a text box, pick a page or post, and a link is added where the cursor is.</p>'
            . '<select data-link-pick aria-label="Page to link to"><option value="">Choose a page or post…</option></select>'
            . '<p class="hint">Or write <code>[words](https://…)</code> yourself.</p>');

    $main = card('Post details', $basics)
        . card('Featured image', $image)
        . card('Content', $content)
        . card('FAQs', '<p class="muted small">Shown at the end of the post and added as FAQ schema.</p>' . seo_faq_editor($b['faq']))
        . card('External references', '<p class="muted small">Sources you quoted. Listed under the post, opening in a new tab.</p>' . $refs)
        . card('Related posts', $related)
        . card('Call to action', $cta)
        . card('SEO', $seo)
        . card('Social sharing', $social)
        . card('Schema', $schema);

    $previewUrl = admin_url('', ['preview' => 'blog', 'key' => $isNew ? '' : $key]);
    $note = $fromSample ? '<div class="callout">' . icon('info', 16) . '<span>This post starts from the example in the <a href="' . h(admin_url('blog', ['view' => 'template'])) . '">blog template</a>. Change the words and pictures to your own, then save or publish. Nothing is on the website yet.</span></div>' : '';
    // Live preview: the form as typed, sent to a frame beside the editor (seo.js, data-pv-live).
    $liveBtn = '<button type="submit" hidden name="do" value="preview" formaction="' . h($previewUrl) . '" formtarget="seo-live" formnovalidate data-no-dirty data-pv-submit tabindex="-1"></button>';
    $drawer = '<aside class="dv dv-drawer" data-pv data-pv-live hidden aria-label="Live preview">'
        . seo_device_preview('', 'seo-live', [], '<b class="dv-title">Live preview</b>')
        . '<p class="dv-note">Updates as you type. This shows your changes before they are saved; nothing goes live until you publish.</p>'
        . '<button type="button" class="btn-tiny dv-close" data-pv-toggle aria-label="Close the live preview" title="Close">&times;</button></aside>';
    $body = $head . $note . form_open($back, 'seo-form') . $liveBtn . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>' . $drawer;
    seo_render($title, $body, 'blog');
}

/** The little formatting guide above the sections. */
function seo_md_help(): string
{
    return '<details class="seo-help"><summary>' . icon('info', 14) . ' How to format text</summary><ul>'
        . '<li><code>**bold**</code> → <b>bold</b> &nbsp; <code>*italic*</code> → <i>italic</i></li>'
        . '<li><code>[our menu](menu.html)</code> → a link (internal pages: just the page name; other sites: the full https:// address)</li>'
        . '<li>An empty line starts a new paragraph. Lines starting with <code>- </code> make a list, <code>1. </code> a numbered list.</li></ul></details>';
}

/** One section of a post in the editor. */
function seo_block_row(int $i, array $blk): string
{
    $type = (string) ($blk['type'] ?? 'text');
    $n = "blocks[$i]";
    $v = fn($k) => (string) ($blk[$k] ?? '');
    [$label] = SEO_BLOCKS[$type] ?? ['Section'];
    switch ($type) {
        case 'h2': case 'h3':
            $f = seo_input($n . '[text]', $type === 'h2' ? 'H2 section heading' : 'H3 subheading', $v('text'), ['max' => 200, 'wide' => true, 'id' => '', 'placeholder' => $type === 'h2' ? 'e.g. What to Expect at Drag Brunch' : 'e.g. Bottomless Mimosas']);
            break;
        case 'text':
            $f = seo_textarea($n . '[text]', 'Text', $v('text'), ['rows' => 6, 'max' => 20000, 'wide' => true, 'md' => true, 'id' => '']);
            break;
        case 'list':
            $f = seo_textarea($n . '[items]', 'List items (one per line)', $v('items'), ['rows' => 5, 'max' => 5000, 'wide' => true, 'md' => true, 'id' => ''])
                . '<label class="check"><input type="checkbox" name="' . $n . '[ordered]" value="1"' . (!empty($blk['ordered']) ? ' checked' : '') . '> Numbered list</label>';
            break;
        case 'quote':
            $f = seo_textarea($n . '[text]', 'Quote', $v('text'), ['rows' => 3, 'max' => 2000, 'wide' => true, 'id' => ''])
                . seo_input($n . '[cite]', 'Who said it', $v('cite'), ['max' => 200, 'id' => '']);
            break;
        case 'image':
            $f = seo_image_field($n . '[src]', 'Image', $v('src'), '', '', true)
                . '<div class="form-grid">' . seo_input($n . '[alt]', 'Alt text (required)', $v('alt'), ['max' => 300, 'id' => '', 'placeholder' => 'What the picture shows'])
                . seo_input($n . '[caption]', 'Caption', $v('caption'), ['max' => 300, 'id' => ''])
                . seo_input($n . '[link]', 'Link (optional)', $v('link'), ['max' => 500, 'id' => '']) . '</div>';
            break;
        case 'video':
            $f = '<div class="form-grid">' . seo_input($n . '[url]', 'YouTube link', $v('url'), ['max' => 300, 'id' => '', 'placeholder' => 'https://www.youtube.com/watch?v=…'])
                . seo_input($n . '[caption]', 'Caption', $v('caption'), ['max' => 200, 'id' => '']) . '</div>';
            break;
        case 'cta':
            $f = '<div class="form-grid">' . seo_input($n . '[text]', 'Text before the button', $v('text'), ['max' => 300, 'id' => '', 'placeholder' => 'Ready to party?'])
                . seo_input($n . '[label]', 'Button text', $v('label'), ['max' => 60, 'id' => '', 'placeholder' => 'Book a table'])
                . seo_input($n . '[url]', 'Button link', $v('url'), ['max' => 500, 'id' => '', 'placeholder' => 'contact.html#reserve']) . '</div>';
            break;
        case 'html':
            $may = seo_can('code_publish');
            $f = seo_textarea($n . '[html]', 'HTML', $v('html'), ['rows' => 6, 'max' => 50000, 'wide' => true, 'code' => true, 'id' => '',
                'attrs' => $may ? '' : ' readonly', 'hint' => $may ? 'Raw HTML, placed as it is. Only the Software Team (and admins) can change it.' : 'Only the Software Team can change this section.']);
            break;
        default:
            return '';
    }
    return '<div class="rep-row block block-' . h($type) . '" data-row><input type="hidden" name="' . $n . '[type]" value="' . h($type) . '">'
        . '<div class="block-head"><b>' . h($label) . '</b><span class="grow"></span>'
        . '<button type="button" class="btn-tiny" data-rep-up aria-label="Move up" title="Move up">&uarr;</button>'
        . '<button type="button" class="btn-tiny" data-rep-down aria-label="Move down" title="Move down">&darr;</button>'
        . '<button type="button" class="btn-tiny danger" data-rep-remove aria-label="Remove" title="Remove">&times;</button></div>'
        . '<div class="rep-fields">' . $f . '</div></div>';
}
