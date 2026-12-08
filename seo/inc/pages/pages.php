<?php
/**
 * Pages & SEO: every page of the website with its meta title and description, URL slug,
 * canonical, robots, Open Graph, headings (H1–H6), FAQs and schema.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

/** The page's data from the editor's form: [data, errors that stop publishing]. */
function seo_parse_page(string $file): array
{
    $errors = [];
    $old = seo_draft('page', $file);
    $p = seo_defaults('page');
    $p['title'] = seo_post_text('title', 200);
    $p['description'] = seo_post_text('description', 400);
    $slug = strtolower(trim(seo_post_text('slug', 100), '/ '));
    if ($file === 'index.html') $slug = '';
    if ($slug === seo_default_slug($file)) $slug = '';
    if ($slug !== '' && ($problem = seo_slug_problem($slug, $file))) $errors[] = 'URL slug: ' . $problem;
    $p['slug'] = $slug;
    $canonical = seo_post_text('canonical', 500);
    if ($canonical !== '' && !preg_match('#^https?://[^\s"<>]+$#i', $canonical)) $errors[] = 'The canonical URL must be a full address starting with https://';
    $p['canonical'] = $canonical;
    $p['index'] = seo_post_bool('index');
    $p['follow'] = seo_post_bool('follow');
    $p['og_title'] = seo_post_text('og_title', 200);
    $p['og_description'] = seo_post_text('og_description', 400);
    $p['og_image'] = seo_clean_image(seo_post_text('og_image', 500));
    $p['breadcrumb'] = seo_post_bool('breadcrumb');
    $p['faq'] = seo_post_faq();
    $p['schema_custom'] = seo_post_text('schema_custom', 20000, true);
    if ($problem = seo_json_problem($p['schema_custom'])) $errors[] = $problem;
    $p['notes'] = seo_post_text('notes', 3000, true);

    // Headings: keep a change only where the level or the words differ from the page's own.
    $orig = [];
    foreach (seo_headings(seo_page_html($file)) as $h) $orig[$h['key']] = $h;
    $p['headings'] = [];
    foreach ((array) ($_POST['h'] ?? []) as $key => $h) {
        if (!is_array($h) || !isset($orig[$key])) continue;
        $level = (int) ($h['level'] ?? 0);
        $text = trim(preg_replace('/\s+/u', ' ', mb_substr((string) ($h['text'] ?? ''), 0, 300)));
        $o = $orig[$key];
        $change = [];
        if ($level >= 1 && $level <= 6 && $level !== $o['level']) $change['level'] = $level;
        if ($text !== '' && $text !== $o['edit']) $change['text'] = $text;
        if ($change) $p['headings'][$key] = $change + ['level' => 0, 'text' => ''];
    }
    // Changes to headings that aren't on the page any more are kept (they come back with the heading).
    foreach ($old['headings'] as $key => $c) if (!isset($orig[$key])) $p['headings'][$key] = $c;
    return [$p, $errors];
}

function seo_page_pages(): void
{
    $file = (string) ($_GET['file'] ?? '');
    if ($file !== '') {
        if (!seo_page_exists($file)) { flash('That page wasn\'t found.', 'err'); redirect(admin_url('pages')); }
        seo_page_edit($file);
    }
    seo_page_list();
}

function seo_page_list(): void
{
    $rows = [];
    foreach (seo_rows('page') as $r) $rows[$r['item_key']] = $r;
    $drafts = [];
    foreach ($rows as $f => $r) $drafts[$f] = seo_merge('page', '', seo_decode($r['draft_json']) ?? []);
    $titles = seo_titles($drafts);

    $body = '<div class="table"><table class="tbl"><thead><tr><th>Page</th><th>Meta title</th><th>Meta description</th><th>Checks</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach (seo_pages() as $file => $info) {
        $p = $drafts[$file] ?? seo_defaults('page');
        $issues = seo_check_page($file, $p, $titles);
        [$t, $d] = $titles[$file];
        $url = '/' . seo_page_path($file, $p);
        $edit = admin_url('pages', ['file' => $file]);
        $body .= '<tr><td><a class="row-link" href="' . h($edit) . '"><b>' . h($info['label']) . '</b></a><span class="cell-sub">' . h($url) . '</span></td>'
            . '<td class="small">' . h(snip($t, 70)) . '<span class="cell-sub">' . mb_strlen($t) . ' characters</span></td>'
            . '<td class="small">' . h(snip($d, 90)) . '<span class="cell-sub">' . mb_strlen($d) . ' characters</span></td>'
            . '<td>' . seo_issue_counts($issues) . '</td>'
            . '<td>' . seo_status_badge($rows[$file] ?? null) . '</td>'
            . '<td class="nowrap">' . btn_link('Edit', $edit, 'sm', 'edit') . '</td></tr>';
    }
    $body .= '</tbody></table></div>';
    seo_render('Pages & SEO', page_head('Pages & SEO', 'Every page of the website. Open one to change how it appears on Google and social media, its address and its headings.')
        . $body . '<p class="hint">A new page added to the website shows up here by itself. "Not edited" pages show what is written in their file.</p>', 'pages');
}

function seo_page_edit(string $file): void
{
    $info = seo_pages()[$file];
    $back = admin_url('pages', ['file' => $file]);
    $row = seo_row('page', $file);
    $tab = get_choice('tab', ['edit', 'history'], 'edit');

    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        if ($do === 'discard') { seo_discard('page', $file); seo_done('discard', $info['label'], $back); }
        [$data, $errors] = seo_parse_page($file);
        seo_save_draft('page', $file, $data, $info['label']);
        if ($do === 'publish') {
            if ($errors) {
                foreach ($errors as $e) flash($e, 'err');
                flash('Saved as a draft, but not published: fix the problems above first.', 'err');
                redirect($back);
            }
            seo_publish('page', $file);
            $moved = seo_page_path($file, $data) !== seo_page_path($file, seo_merge('page', '', $row ? seo_decode($row['live_json']) ?? [] : []));
            seo_done('publish', $info['label'], $back, $moved ? 'Its old address now redirects to the new one.' : '');
        }
        foreach ($errors as $e) flash($e, 'err');
        seo_done('save', $info['label'], $back);
    }

    $p = seo_draft('page', $file);
    $html = seo_page_html($file);
    $all = [];
    foreach (seo_rows('page') as $r) $all[$r['item_key']] = seo_merge('page', '', seo_decode($r['draft_json']) ?? []);
    $all[$file] = $p;
    $issues = seo_check_page($file, $p, seo_titles($all));
    $siteUrl = seo_site_url(seo_setting(seo_live(), 'site'));
    $path = seo_page_path($file, $p);
    $liveUrl = SITE_BASE . $path;

    $head = page_head($info['label'], h('/' . $path) . ' · ' . seo_status_badge($row),
        btn_link('View live page', $liveUrl, 'sm ghost', 'external', ' target="_blank" rel="noopener"')
        . btn_link('Preview saved draft', admin_url('', ['preview' => 'page', 'file' => $file]), 'sm ghost', 'search', ' target="_blank" rel="noopener"'));
    $tabs = tabs_html([
        ['label' => 'Edit', 'href' => $back, 'on' => $tab === 'edit'],
        ['label' => 'Change history', 'href' => admin_url('pages', ['file' => $file, 'tab' => 'history']), 'on' => $tab === 'history'],
    ]);
    if ($tab === 'history') seo_render($info['label'] . ' · History', $head . $tabs . card('Versions of this page\'s SEO', seo_history_html($row, $back)), 'pages');

    $origTitle = $info['title'];
    $origDesc = $info['description'];

    // 1. Search appearance
    $search = seo_serp($siteUrl . '/' . $path, $p['title'] ?: $origTitle, $p['description'] ?: $origDesc, '#f-title', '#f-description')
        . seo_input('title', 'Meta title', $p['title'], ['len' => SEO_TITLE_LEN, 'max' => 200, 'placeholder' => $origTitle, 'wide' => true, 'attrs' => ' data-len-own',
            'hint' => 'The blue headline on Google and the browser tab. Leave blank to keep the page\'s own: <i>' . h($origTitle) . '</i>',
            'info' => 'Aim for 30–60 characters. Put the most important words first, and the brand at the end.'])
        . seo_textarea('description', 'Meta description', $p['description'], ['len' => SEO_DESC_LEN, 'max' => 400, 'rows' => 3, 'placeholder' => $origDesc, 'wide' => true, 'attrs' => ' data-len-own',
            'hint' => 'The grey text under the headline on Google. Leave blank to keep the page\'s own.',
            'info' => 'Aim for 70–160 characters. Say what the visitor gets, and invite them in.']);

    // 2. Address and indexing
    $slugBox = $file === 'index.html'
        ? '<div class="field"><span>URL slug</span><p class="muted small">The home page always lives at <code>/</code>.</p></div>'
        : seo_input('slug', 'URL slug', $p['slug'] !== '' ? $p['slug'] : seo_default_slug($file), ['max' => 80, 'attrs' => ' pattern="[a-z0-9]+(-[a-z0-9]+)*"',
            'hint' => 'The page\'s address: <code>' . h($siteUrl) . '/<b data-slug-show>' . h($p['slug'] !== '' ? $p['slug'] : seo_default_slug($file)) . '</b></code>. Lowercase words with dashes. Changing it moves the page: the old address redirects to the new one (301) and every link on the site is updated.'
                . seo_old_paths_note($p['old_paths']),
            'info' => 'Only change a slug for a good reason: Google needs a few days to pick up the new address.']);
    $address = '<div class="form-grid">' . $slugBox
        . seo_input('canonical', 'Canonical URL', $p['canonical'], ['max' => 500, 'placeholder' => $siteUrl . '/' . $path,
            'hint' => 'Leave blank: the page points to its own address. Set it only when this page copies another and that one should rank instead.',
            'info' => 'Tells Google which address is the original of this content.']) . '</div>'
        . '<div class="seo-switches">'
        . seo_switch('index', 'Index (show in Google)', $p['index'], 'Off = <code>noindex</code>: Google drops the page from its results. Use for thank-you or test pages.')
        . seo_switch('follow', 'Follow links', $p['follow'], 'Off = <code>nofollow</code>: search engines ignore the links on this page.')
        . '</div>';

    // 3. Social sharing
    $social = '<div class="seo-split"><div>'
        . seo_input('og_title', 'Social title (Open Graph)', $p['og_title'], ['max' => 200, 'placeholder' => 'Same as the meta title', 'wide' => true, 'len' => [30, 90]])
        . seo_textarea('og_description', 'Social description', $p['og_description'], ['max' => 400, 'rows' => 3, 'placeholder' => 'Same as the meta description', 'wide' => true, 'len' => [50, 200]])
        . seo_image_field('og_image', 'Social sharing image', $p['og_image'], 'Shown when the page is shared on Facebook, WhatsApp, X, LinkedIn… Best size 1200 × 630. Blank = the default image from Settings.')
        . '</div>' . seo_og_card(parse_url($siteUrl, PHP_URL_HOST) ?: 'alibiwiltonmanor.com', $p['og_title'] ?: ($p['title'] ?: $origTitle), $p['og_description'] ?: ($p['description'] ?: $origDesc),
            $p['og_image'] ?: seo_setting(seo_live(), 'site')['default_og_image'], ['#f-og_title', '#f-og_description', '[name="og_image"]']) . '</div>';

    // 4. Headings
    $headings = seo_headings($html);
    $rowsHtml = '';
    $levels = [];
    for ($i = 1; $i <= 6; $i++) $levels[$i] = 'H' . $i;
    foreach ($headings as $hd) {
        $c = $p['headings'][$hd['key']] ?? [];
        $level = (int) ($c['level'] ?? 0) ?: $hd['level'];
        $text = trim((string) ($c['text'] ?? '')) !== '' ? (string) $c['text'] : $hd['edit'];
        $sel = '<select name="h[' . h($hd['key']) . '][level]" aria-label="Heading level" data-h-level data-orig="' . $hd['level'] . '">';
        foreach ($levels as $v => $l) $sel .= '<option value="' . $v . '"' . ($v === $level ? ' selected' : '') . '>' . $l . '</option>';
        $sel .= '</select>';
        $note = [];
        if ($hd['dynamic']) $note[] = 'Number filled in by a script: change only the level.';
        if ($hd['markup']) $note[] = 'Has extra formatting (icons, links): changing the words removes it.';
        $rowsHtml .= '<div class="hrow lv' . $level . '" data-h-row>'
            . '<span class="hrow-orig" title="Level in the page file">was H' . $hd['level'] . '</span>' . $sel
            . '<input type="text" name="h[' . h($hd['key']) . '][text]" value="' . h($text) . '" data-orig="' . h($hd['edit']) . '" maxlength="300" aria-label="Heading words"' . ($hd['dynamic'] ? ' readonly' : '') . '>'
            . '<button type="button" class="btn-tiny" data-h-reset title="Back to the page\'s own" aria-label="Reset">&#8634;</button>'
            . ($note ? '<small class="muted hrow-note">' . h(implode(' ', $note)) . '</small>' : '') . '</div>';
    }
    $outlineIssues = [];
    seo_check_outline($outlineIssues, seo_outline($html, $p['headings']));
    $headingsCard = $headings
        ? '<p class="muted small">Every heading on the page, top to bottom. Pick a new level or change the words; <code>*word*</code> shows a word in the gold accent style. Each page should have <b>one H1</b>, then H2 sections with H3s inside them.</p>'
            . '<div class="hlist" data-h-list>' . $rowsHtml . '</div>'
            . '<div class="hcheck" data-h-check>' . seo_issues_html($outlineIssues) . '</div>'
        : empty_state('No headings on this page', '', 'list');

    // 5. Structured data
    $schema = seo_switch('breadcrumb', 'Breadcrumb schema', $p['breadcrumb'], 'Home › ' . h($info['label']) . ' in Google results (needs "Breadcrumbs" on under Schema).')
        . '<h3 class="seo-sub">FAQs <small class="muted">(adds FAQ schema to this page)</small></h3>'
        . '<p class="muted small">Questions people ask about this page\'s topic. They\'re added as FAQ structured data for Google; they are not shown on the page itself.</p>'
        . seo_faq_editor($p['faq'])
        . '<h3 class="seo-sub">Custom schema (JSON-LD)</h3>'
        . seo_textarea('schema_custom', 'Extra structured data for this page', $p['schema_custom'], ['rows' => 8, 'max' => 20000, 'code' => true, 'wide' => true,
            'placeholder' => '{ "@context": "https://schema.org", "@type": "Event", "name": "…" }',
            'hint' => 'Optional. Paste one JSON-LD object (or a list). It is checked before publishing. Test it with <a href="https://validator.schema.org/" target="_blank" rel="noopener">the Schema validator</a>.']);

    // Side: status, actions, checks, code
    $codeHere = [];
    foreach (seo_rows('code') as $r) {
        $c = seo_merge('code', '', seo_decode($r['draft_json']) ?? []);
        if (seo_code_applies(['code' => 'x'] + $c, $file)) $codeHere[] = '<li><a href="' . h(admin_url('code', ['key' => $r['item_key']])) . '">' . h($c['name'] ?: 'Untitled') . '</a> <small class="muted">' . h(SEO_CODE_LOCATIONS[$c['location']][0] ?? '') . '</small> ' . seo_status_badge($r) . '</li>';
    }
    $side = card('Publish', seo_row_meta($row) . seo_actions([
            'status' => seo_status($row), 'publish' => true,
            'preview' => admin_url('', ['preview' => 'page', 'file' => $file]),
        ]), '', 'seo-sticky')
        . card('Checks', '<div data-issues>' . seo_issues_html($issues) . '</div><p class="hint">Updated when you save. Errors stop publishing only for a broken slug, canonical or schema.</p>')
        . card('Custom code on this page', $codeHere ? '<ul class="seo-mini">' . implode('', $codeHere) . '</ul>' : '<p class="muted small">None.</p>',
            '<a class="btn sm ghost" href="' . h(admin_url('code', ['key' => 'new', 'target' => $file])) . '">' . icon('plus', 14) . '<span>Add</span></a>')
        . card('Team notes', seo_textarea('notes', 'Notes (never shown on the website)', $p['notes'], ['rows' => 4, 'max' => 3000, 'wide' => true, 'placeholder' => 'Target keyword, ideas, to-dos…']));

    $main = card('Search appearance', $search)
        . card('Address & indexing', $address)
        . card('Social sharing', $social)
        . card('Headings (H1–H6)', $headingsCard, '<span class="muted small">' . count($headings) . ' headings</span>')
        . card('Structured data', $schema);

    $body = $head . $tabs . form_open($back, 'seo-form') . '<input type="hidden" name="file" value="' . h($file) . '">'
        . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>';
    seo_render($info['label'] . ' · SEO', $body, 'pages');
}
