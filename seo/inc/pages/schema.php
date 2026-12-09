<?php
/**
 * Schema: pick a page, paste its schema code, done. Every piece pasted is listed on the
 * same page (which page, what kind of schema, who added it), with Edit, Off and Delete,
 * and it goes on the website as soon as it is added (stored as settings "schema_pages",
 * added to the page by seo_decorate() in api/seo-site.php). The schema the website adds
 * by itself (business details, website name, breadcrumbs, FAQs, blog articles) is listed
 * too. The business details are edited on the "Business details" tab.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

const SEO_ORG_TYPES = ['BarOrPub' => 'Bar or pub', 'Restaurant' => 'Restaurant', 'NightClub' => 'Night club', 'LocalBusiness' => 'Local business', 'EntertainmentBusiness' => 'Entertainment business', 'Organization' => 'Organization'];

function seo_parse_schema(): array
{
    $errors = [];
    $s = seo_defaults('settings', 'schema');
    foreach ($s as $k => $v) {
        if (is_bool($v)) $s[$k] = seo_post_bool($k);
        elseif (in_array($k, ['org_hours', 'org_same_as', 'custom'], true)) $s[$k] = seo_post_text($k, $k === 'custom' ? 20000 : 3000, true);
        else $s[$k] = seo_post_text($k, 300);
    }
    if (!isset(SEO_ORG_TYPES[$s['org_type']])) $s['org_type'] = 'BarOrPub';
    if (!in_array($s['org_where'], ['home', 'all'], true)) $s['org_where'] = 'home';
    $s['org_logo'] = seo_clean_image($s['org_logo']);
    $s['org_image'] = seo_clean_image($s['org_image']);
    if ($s['org_url'] !== '' && !preg_match('#^https?://#i', $s['org_url'])) $errors[] = 'The website address must start with https://';
    foreach (array_filter(array_map('trim', preg_split('/\R/', $s['org_same_as']))) as $u) {
        if (!preg_match('#^https?://#i', $u)) $errors[] = 'Social profile "' . $u . '" must be a full https:// address.';
    }
    if (($s['org_lat'] !== '' && !is_numeric($s['org_lat'])) || ($s['org_lng'] !== '' && !is_numeric($s['org_lng']))) $errors[] = 'Latitude and longitude must be numbers like 26.1590 and -80.1390.';
    if ($p = seo_json_problem($s['custom'])) $errors[] = $p;
    return [$s, $errors];
}

/** The "Business details" tab: the automatic Organization and WebSite schema. */
function seo_schema_business(string $tabs): void
{
    $back = admin_url('schema', ['tab' => 'business']);
    $row = seo_row('settings', 'schema');
    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        if ($do === 'discard') { seo_discard('settings', 'schema'); seo_done('discard', 'Schema', $back); }
        [$s, $errors] = seo_parse_schema();
        seo_save_draft('settings', 'schema', $s, 'Schema');
        foreach ($errors as $e) flash($e, 'err');
        if ($do === 'publish') {
            if ($errors) { flash('Saved as a draft, but not published: fix the problems above first.', 'err'); redirect($back); }
            seo_publish('settings', 'schema');
            seo_done('publish', 'Schema', $back, 'Test it with Google\'s Rich Results Test.');
        }
        seo_done('save', 'Schema', $back);
    }
    $s = seo_draft('settings', 'schema');
    $siteUrl = seo_site_url(seo_setting(seo_live(), 'site'));
    $head = page_head('Schema', 'Business details that Google shows in search and Maps: name, address, phone, hours, logo, social profiles. Added to the website by itself. ' . seo_status_badge($row, 'Not published yet'),
        btn_link('Rich Results Test', 'https://search.google.com/test/rich-results?url=' . rawurlencode($siteUrl . '/'), 'sm ghost', 'external', ' target="_blank" rel="noopener"'));

    $org = seo_switch('org_on', 'Business (Organization) schema', $s['org_on'], 'Recommended. Helps Google show the business with its address, hours and phone.')
        . '<div class="form-grid">'
        . seo_select('org_type', 'Type of business', SEO_ORG_TYPES, $s['org_type'])
        . seo_select('org_where', 'Add it to', ['home' => 'The home page (recommended)', 'all' => 'Every page'], $s['org_where'])
        . '</div><div class="form-grid">'
        . seo_input('org_name', 'Business name', $s['org_name'], ['max' => 200])
        . seo_input('org_alt', 'Other name', $s['org_alt'], ['max' => 200])
        . seo_input('org_url', 'Website address', $s['org_url'], ['max' => 300, 'placeholder' => $siteUrl . '/'])
        . '</div><div class="form-grid">'
        . seo_input('org_phone', 'Phone', $s['org_phone'], ['max' => 40, 'placeholder' => '+1-954-565-2526'])
        . seo_input('org_email', 'Email', $s['org_email'], ['max' => 120, 'type' => 'email'])
        . seo_input('org_price', 'Price range', $s['org_price'], ['max' => 10, 'placeholder' => '$$'])
        . seo_input('org_cuisine', 'Cuisine', $s['org_cuisine'], ['max' => 120, 'placeholder' => 'American, Bar food'])
        . '</div><div class="form-grid">'
        . seo_input('org_street', 'Street', $s['org_street'], ['max' => 200])
        . seo_input('org_city', 'City', $s['org_city'], ['max' => 100])
        . seo_input('org_region', 'State', $s['org_region'], ['max' => 40])
        . seo_input('org_postal', 'ZIP', $s['org_postal'], ['max' => 20])
        . seo_input('org_country', 'Country', $s['org_country'], ['max' => 2])
        . '</div><div class="form-grid">'
        . seo_input('org_lat', 'Latitude', $s['org_lat'], ['max' => 20, 'placeholder' => '26.1590'])
        . seo_input('org_lng', 'Longitude', $s['org_lng'], ['max' => 20, 'placeholder' => '-80.1390'])
        . '</div>'
        . seo_textarea('org_hours', 'Opening hours', $s['org_hours'], ['rows' => 3, 'max' => 3000, 'wide' => true, 'code' => true, 'hint' => 'One line per rule, like <code>Mo-Su 11:00-02:00</code> or <code>Mo-Fr 16:00-02:00</code>.'])
        . seo_textarea('org_same_as', 'Social profiles', $s['org_same_as'], ['rows' => 4, 'max' => 3000, 'wide' => true, 'placeholder' => "https://www.facebook.com/…\nhttps://www.instagram.com/…", 'hint' => 'One address per line (Facebook, Instagram, Yelp, TripAdvisor…).'])
        . seo_image_field('org_logo', 'Logo', $s['org_logo'])
        . seo_image_field('org_image', 'Photo of the business', $s['org_image']);

    $site = seo_switch('website_on', 'WebSite schema', $s['website_on'], 'Tells Google the site\'s name, so it can show "Alibi Monkey Bar" instead of the address.')
        . seo_input('website_name', 'Site name', $s['website_name'], ['max' => 200])
        . seo_switch('breadcrumbs', 'Breadcrumbs on every page', $s['breadcrumbs'], 'Home › Page in Google results. Each page can switch its own off.')
        . seo_textarea('custom', 'Extra JSON-LD for the home page (optional)', $s['custom'], ['rows' => 6, 'max' => 20000, 'code' => true, 'wide' => true]);

    $preview = '';
    foreach (seo_schema_org($s, $siteUrl) as $x) $preview .= json_encode($x, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $main = card('The business', $org) . card('Website & breadcrumbs', $site)
        . card('What Google will read', '<details class="seo-help"><summary>' . icon('info', 14) . ' Show the JSON-LD (as saved)</summary><pre class="seo-pre">' . h($preview ?: '(nothing switched on)') . '</pre></details>');
    $side = card('Publish', seo_row_meta($row, 'Nothing saved yet: the defaults below are not on the website until you publish them.') . seo_actions(['status' => seo_status($row), 'publish' => true, 'preview' => admin_url('', ['preview' => 'settings', 'key' => 'schema'])]), '', 'seo-sticky')
        . card('Schema for one page', '<p class="muted small">To add your own schema code to a page, use the <a href="' . h(admin_url('schema')) . '">Schema</a> tab: pick the page and paste the code.</p>');
    seo_render('Schema · Business details', $head . $tabs . form_open($back, 'seo-form') . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>', 'schema');
}

/** Where a schema entry can go: value => label. */
function seo_schema_targets(): array
{
    $out = ['' => 'Choose a page…'];
    foreach (seo_pages() as $file => $info) $out[$file] = $info['label'] . ' (' . ($file === 'index.html' ? 'home page' : $file) . ')';
    $out['blog'] = 'Blog (the blog page and every post)';
    $out['all'] = 'Every page';
    return $out;
}

/** Save the entries and put them on the website straight away. */
function seo_schema_entries_save(array $entries, string $message): void
{
    seo_save_draft('settings', 'schema_pages', ['entries' => array_values($entries)], 'Schema for pages');
    seo_publish('settings', 'schema_pages');
    admin_log('seo.schema', $message);
    flash($message);
    redirect(admin_url('schema'));
}

function seo_page_schema(): void
{
    $tab = get_choice('tab', ['entries', 'business', 'history'], 'entries');
    $tabs = tabs_html([
        ['label' => 'Schema for pages', 'href' => admin_url('schema'), 'on' => $tab === 'entries'],
        ['label' => 'Business details', 'href' => admin_url('schema', ['tab' => 'business']), 'on' => $tab === 'business'],
        ['label' => 'Change history', 'href' => admin_url('schema', ['tab' => 'history']), 'on' => $tab === 'history'],
    ]);
    if ($tab === 'business') seo_schema_business($tabs);

    $row = seo_row('settings', 'schema_pages');
    $entries = [];
    foreach ((array) (seo_merge('settings', 'schema_pages', $row ? (seo_decode($row['draft_json']) ?? []) : [])['entries']) as $e) {
        if (is_array($e) && isset($e['id'])) $entries[(string) $e['id']] = $e;
    }
    $targets = seo_schema_targets();
    $head = page_head('Schema', 'Pick a page, paste its schema code, and it goes on the website. Everything on the website is listed below.',
        btn_link('Rich Results Test', 'https://search.google.com/test/rich-results', 'sm ghost', 'external', ' target="_blank" rel="noopener"'));

    if ($tab === 'history') {
        seo_render('Schema · History', $head . $tabs
            . card('Schema for pages', seo_history_html($row, admin_url('schema')))
            . card('Business details', seo_history_html(seo_row('settings', 'schema'), admin_url('schema', ['tab' => 'business']))), 'schema');
    }

    $form = ['page' => '', 'code' => ''];
    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? '');
        $id = preg_replace('/[^a-z0-9]/', '', (string) ($_POST['id'] ?? ''));
        if (in_array($do, ['delete', 'toggle'], true)) {
            if (!isset($entries[$id])) { flash('That schema wasn\'t found (it may have been deleted already).', 'err'); redirect(admin_url('schema')); }
            $where = $targets[$entries[$id]['page']] ?? $entries[$id]['page'];
            if ($do === 'delete') {
                unset($entries[$id]);
                seo_schema_entries_save($entries, 'Schema removed from ' . $where . '. (It can be brought back from Change history.)');
            }
            $entries[$id]['on'] = empty($entries[$id]['on']);
            seo_schema_entries_save($entries, $entries[$id]['on'] ? 'Schema switched back on for ' . $where . '.' : 'Schema switched off for ' . $where . ': it is no longer on the website.');
        }
        // add / save
        $page = (string) ($_POST['page'] ?? '');
        $code = mb_substr((string) ($_POST['code'] ?? ''), 0, 50000);
        $form = ['page' => $page, 'code' => $code];
        [$json, $problem] = seo_schema_clean($code);
        if ($page === '' || !isset($targets[$page])) $problem = 'Choose the page the schema is for.';
        if ($problem === '') {
            $who = seo_actor();
            if ($do === 'save' && isset($entries[$id])) {
                $entries[$id] = ['page' => $page, 'code' => $json, 'edited_by' => $who, 'edited_at' => date('Y-m-d H:i:s')] + $entries[$id];
                seo_schema_entries_save($entries, 'Schema updated on ' . $targets[$page] . '. It is live on the website.');
            }
            $new = bin2hex(random_bytes(4));
            $entries[$new] = ['id' => $new, 'page' => $page, 'code' => $json, 'on' => true, 'by' => $who, 'at' => date('Y-m-d H:i:s')];
            seo_schema_entries_save($entries, 'Schema added to ' . $targets[$page] . '. It is live on the website.');
        }
        flash($problem, 'err');
        if ($do === 'save' && isset($entries[$id])) $_GET['edit'] = $id;
    }

    // ----- The form: add, or edit one entry -----
    $editId = preg_replace('/[^a-z0-9]/', '', (string) ($_GET['edit'] ?? ''));
    $editing = $editId !== '' && isset($entries[$editId]);
    if ($editing && !is_post()) $form = ['page' => (string) $entries[$editId]['page'], 'code' => (string) $entries[$editId]['code']];
    $example = "<script type=\"application/ld+json\">\n{\n  \"@context\": \"https://schema.org\",\n  \"@type\": \"Event\",\n  \"name\": \"Drag Bingo\",\n  \"startDate\": \"2027-01-14T20:00\",\n  \"location\": { \"@type\": \"Place\", \"name\": \"Alibi Monkey Bar\" }\n}\n</script>";
    $add = form_open(admin_url('schema', $editing ? ['edit' => $editId] : []), 'schema-add')
        . ($editing ? '<input type="hidden" name="id" value="' . h($editId) . '">' : '')
        . '<div class="schema-step"><span class="tpl-n">1</span><div class="grow">' . seo_select('page', 'Page', $targets, $form['page'], ['attrs' => ' required']) . '</div></div>'
        . '<div class="schema-step"><span class="tpl-n">2</span><div class="grow">' . seo_textarea('code', 'Schema code', $form['code'], ['rows' => 12, 'max' => 50000, 'code' => true, 'wide' => true,
            'placeholder' => $example,
            'hint' => 'Paste it as you got it, with or without the <code>&lt;script&gt;</code> tags. Several blocks at once are fine. The code is checked before it goes live.']) . '</div></div>'
        . '<div class="btns schema-btns">'
        . ($editing
            ? btn_submit('Save changes', 'primary', 'do', 'save', 'check') . btn_link('Cancel', admin_url('schema'), 'ghost')
            : btn_submit('Add to the page', 'primary', 'do', 'add', 'plus'))
        . '<span class="muted small">Goes live on the website straight away.</span></div></form>';

    // ----- Everything on the website -----
    $live = seo_live();
    $siteUrl = seo_site_url(seo_setting($live, 'site'));
    $pageUrl = function (string $target) use ($siteUrl, $live): string {
        if ($target === 'all' || $target === 'index.html') return $siteUrl . '/';
        if ($target === 'blog') return $siteUrl . '/blog/';
        return $siteUrl . '/' . seo_page_path($target, seo_merge('page', '', $live['pages'][$target] ?? []));
    };
    $typeBadges = function (array $types): string {
        return $types ? implode(' ', array_map(fn($t) => '<span class="schema-type">' . h($t) . '</span>', $types)) : '<span class="muted small">—</span>';
    };
    $order = array_flip(array_keys($targets));
    uasort($entries, fn($a, $b) => (($order[$a['page']] ?? 99) <=> ($order[$b['page']] ?? 99)) ?: strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));

    $rows = '';
    foreach ($entries as $id => $e) {
        $page = (string) $e['page'];
        $on = !empty($e['on']);
        $label = $targets[$page] ?? $page;
        $when = (string) ($e['edited_at'] ?? $e['at'] ?? '');
        $whoBy = (string) ($e['edited_by'] ?? $e['by'] ?? '');
        $rows .= '<tr class="' . ($on ? '' : 'is-off') .  ($editing && (string) $id === $editId ? ' is-editing' : '') . '">'
            . '<td><b>' . h(preg_replace('/ \(.*\)$/', '', $label)) . '</b><span class="cell-sub">' . h($page === 'all' ? 'every page' : ($page === 'blog' ? 'blog/' : $page)) . '</span></td>'
            . '<td>' . $typeBadges(seo_schema_types((string) $e['code']))
            . '<details class="schema-code"><summary>View code</summary><pre class="seo-pre">' . h((string) $e['code']) . '</pre></details></td>'
            . '<td>' . ($on ? badge('Live', 'good') : badge('Off', 'muted')) . '</td>'
            . '<td class="small">' . ($when !== '' ? h(fmt_ago((int) strtotime($when))) : '') . '<span class="cell-sub">' . h($whoBy) . '</span></td>'
            . '<td class="act">'
            . btn_link('Edit', admin_url('schema', ['edit' => $id]), 'sm', 'edit') . ' '
            . form_open(admin_url('schema'), 'inline') . '<input type="hidden" name="id" value="' . h($id) . '">'
            . btn_submit($on ? 'Turn off' : 'Turn on', 'sm ghost', 'do', 'toggle') . ' '
            . btn_submit('Delete', 'sm ghost danger', 'do', 'delete', 'trash', 'Remove this schema from ' . $label . '? It comes off the website now. It can be brought back from Change history.')
            . '</form> '
            . '<a class="btn sm ghost" href="' . h('https://search.google.com/test/rich-results?url=' . rawurlencode($pageUrl($page))) . '" target="_blank" rel="noopener" title="Test this page with Google">' . icon('external', 14) . '<span>Test</span></a>'
            . '</td></tr>';
    }
    $list = $rows !== ''
        ? '<div class="table"><table class="tbl schema-list"><thead><tr><th>Page</th><th>Schema</th><th>Status</th><th>Added</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
        : empty_state('No schema added yet', 'Pick a page above, paste the code and click <b>Add to the page</b>. It will be listed here.', 'sliders');

    // The schema the website adds by itself, so the list shows everything that's there.
    $auto = [];
    $biz = seo_setting($live, 'schema');
    if (isset($live['settings']['schema'])) {
        $where = $biz['org_where'] === 'all' ? 'Every page' : 'Home';
        $types = array_map(fn($x) => (string) $x['@type'], seo_schema_org($biz, $siteUrl));
        if ($types) $auto[] = [$where, $types, 'Business details', admin_url('schema', ['tab' => 'business'])];
        if (trim($biz['custom']) !== '') $auto[] = ['Home', seo_schema_types($biz['custom']), 'Business details → Extra JSON-LD', admin_url('schema', ['tab' => 'business'])];
    }
    if (!empty($biz['breadcrumbs'])) $auto[] = ['Every page except Home', ['BreadcrumbList'], 'Made from the page names', admin_url('schema', ['tab' => 'business'])];
    $pages = seo_pages();
    foreach ($live['pages'] as $file => $p) {
        if (!isset($pages[$file])) continue;
        $p = seo_merge('page', '', $p);
        $types = [];
        if (seo_schema_faq($p['faq'])) $types[] = 'FAQPage';
        $types = array_merge($types, seo_schema_types($p['schema_custom']));
        if ($types) $auto[] = [$pages[$file]['label'], $types, 'Pages & SEO (FAQs, extra structured data)', admin_url('pages', ['file' => $file])];
    }
    $posts = seo_public_blogs($live);
    if ($posts) $auto[] = ['Blog (' . count($posts) . ' post' . (count($posts) === 1 ? '' : 's') . ')', ['Blog', 'BlogPosting'], 'Made from each post', admin_url('blog')];
    $autoRows = '';
    foreach ($auto as [$where, $types, $from, $href]) {
        $autoRows .= '<tr><td><b>' . h($where) . '</b></td><td>' . $typeBadges($types) . '</td><td>' . badge('Automatic', 'info') . '</td><td class="small"><a href="' . h($href) . '">' . h($from) . '</a></td></tr>';
    }
    $autoCard = $autoRows !== ''
        ? card('Added by the website itself', '<p class="muted small">You don\'t need to add these: the website makes them from the details you entered elsewhere.</p><div class="table"><table class="tbl schema-list"><thead><tr><th>Page</th><th>Schema</th><th>Status</th><th>Comes from</th></tr></thead><tbody>' . $autoRows . '</tbody></table></div>')
        : '';

    $count = count($entries);
    $body = $head . $tabs
        . card($editing ? 'Edit schema' : 'Add schema to a page', $add, '', 'schema-form' . ($editing ? ' is-editing' : ''))
        . card('Schema you added', $list, '<span class="muted small">' . $count . ' ' . ($count === 1 ? 'entry' : 'entries') . '</span>')
        . $autoCard;
    seo_render('Schema', $body, 'schema');
}
