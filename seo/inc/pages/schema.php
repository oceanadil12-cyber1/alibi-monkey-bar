<?php
/**
 * Schema: the structured data about the business itself (Organization, as a bar or
 * restaurant, with address, phone, hours and social profiles) and the WebSite, plus
 * whether pages get breadcrumbs. Each page's and post's own schema (FAQs, articles,
 * custom JSON-LD) is edited with the page or post.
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

function seo_page_schema(): void
{
    $back = admin_url('schema');
    $row = seo_row('settings', 'schema');
    $tab = get_choice('tab', ['edit', 'history'], 'edit');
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
    $head = page_head('Schema & structured data', 'Facts about the business that Google shows in search and Maps: name, address, phone, hours, logo, social profiles. ' . seo_status_badge($row, 'Not published yet'),
        btn_link('Rich Results Test', 'https://search.google.com/test/rich-results?url=' . rawurlencode($siteUrl . '/'), 'sm ghost', 'external', ' target="_blank" rel="noopener"'));
    $tabs = tabs_html([
        ['label' => 'Schema', 'href' => $back, 'on' => $tab === 'edit'],
        ['label' => 'Change history', 'href' => admin_url('schema', ['tab' => 'history']), 'on' => $tab === 'history'],
    ]);
    if ($tab === 'history') seo_render('Schema · History', $head . $tabs . card('Versions', seo_history_html($row, $back)), 'schema');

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
        . card('Per page', '<p class="muted small">FAQs and custom schema for one page are under <a href="' . h(admin_url('pages')) . '">Pages &amp; SEO</a>. Blog posts get Article schema automatically.</p>');
    seo_render('Schema', $head . $tabs . form_open($back, 'seo-form') . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>', 'schema');
}
