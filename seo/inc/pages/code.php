<?php
/**
 * Custom code: snippets placed in the head, right after <body>, after the footer or
 * before </body>, on every page, only on chosen pages, or on all pages except some.
 *
 * Code runs on visitors' browsers, so: anyone in the panel may write a draft, but only
 * the Software Team and admins publish it (Marketing too, when an admin allows it under
 * Settings). Every version is kept, and "Safe mode" in Settings switches all custom code
 * off at once if something breaks the site.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

function seo_parse_code(string $key = ''): array
{
    $errors = [];
    $c = seo_defaults('code');
    $c['name'] = seo_post_text('name', 120);
    $c['code'] = mb_substr(str_replace("\r\n", "\n", (string) ($_POST['code'] ?? '')), 0, 100000);
    $c['location'] = isset(SEO_CODE_LOCATIONS[$_POST['location'] ?? '']) ? (string) $_POST['location'] : 'head';
    $c['scope'] = in_array($_POST['scope'] ?? '', ['all', 'only', 'except'], true) ? (string) $_POST['scope'] : 'all';
    $targets = seo_code_targets();
    $c['targets'] = array_values(array_filter((array) ($_POST['targets'] ?? []), fn($t) => is_string($t) && isset($targets[$t])));
    $c['enabled'] = seo_post_bool('enabled');
    $c['note'] = seo_post_text('note', 1000, true);
    if ($c['name'] === '') $c['name'] = 'Untitled snippet';
    if ($c['scope'] !== 'all' && !$c['targets']) $errors[] = 'Pick at least one page for "' . ($c['scope'] === 'only' ? 'Only on' : 'Everywhere except') . '".';
    return [$c, $errors];
}

/** Things in the code that are probably mistakes. */
function seo_code_warnings(array $c): array
{
    $w = [];
    $code = (string) $c['code'];
    if (trim($code) === '') return [['warn', 'The snippet is empty.']];
    if (substr_count(strtolower($code), '<script') !== substr_count(strtolower($code), '</script>')) $w[] = ['crit', 'The number of <script> and </script> tags doesn\'t match. A missing </script> can break the whole page.'];
    if (preg_match('#</?(html|head|body)\b#i', $code)) $w[] = ['warn', 'The code contains <html>, <head> or <body> tags. Paste only the snippet itself.'];
    if (preg_match('#<\?php#i', $code)) $w[] = ['warn', 'PHP code doesn\'t run here: only HTML, CSS and JavaScript.'];
    if (preg_match('#<(meta|link|title)\b#i', $code) && $c['location'] !== 'head') $w[] = ['warn', '<meta> and <link> tags only work in the Head location.'];
    if (preg_match('#^\s*[a-z_$][\w$]*\s*\(#i', $code) && stripos($code, '<script') === false) $w[] = ['warn', 'This looks like JavaScript without a <script> tag around it: it would show as text on the page.'];
    if (preg_match('#\bhttp://#i', $code)) $w[] = ['info', 'The code loads something over http://. Browsers block that on https pages: use https://.'];
    return $w;
}

function seo_page_code(): void
{
    $key = preg_replace('/[^a-z0-9]/', '', (string) ($_GET['key'] ?? ''));
    if ($key !== '') seo_code_edit($key);

    $rows = seo_rows('code');
    $safe = !empty(seo_setting(seo_live(), 'site')['safe_mode']);
    $list = '';
    foreach ($rows as $r) {
        $c = seo_merge('code', '', seo_decode($r['draft_json']) ?? []);
        $targets = seo_code_targets();
        $where = $c['scope'] === 'all' ? 'Every page' : ($c['scope'] === 'only' ? 'Only: ' : 'All except: ') . implode(', ', array_map(fn($t) => explode(' (', $targets[$t] ?? $t)[0], $c['targets']));
        $edit = admin_url('code', ['key' => $r['item_key']]);
        $list .= '<tr><td><a class="row-link" href="' . h($edit) . '"><b>' . h($c['name']) . '</b></a>' . ($c['note'] !== '' ? '<span class="cell-sub">' . h(snip($c['note'], 70)) . '</span>' : '') . '</td>'
            . '<td>' . h(SEO_CODE_LOCATIONS[$c['location']][0]) . '</td><td class="small">' . h(snip($where, 80)) . '</td>'
            . '<td>' . ($c['enabled'] ? badge('On', 'good') : badge('Off', 'muted')) . '</td>'
            . '<td>' . seo_status_badge($r) . '</td>'
            . '<td class="small">' . h(fmt_ago((int) strtotime($r['updated_at']))) . '<span class="cell-sub">' . h($r['updated_by']) . '</span></td>'
            . '<td>' . btn_link('Edit', $edit, 'sm', 'edit') . '</td></tr>';
    }
    $body = page_head('Custom code', 'Snippets for the head, the start or end of the body, or the footer: conversion tags, chat widgets, verification scripts. Site-wide or on chosen pages.',
            btn_link('Add a snippet', admin_url('code', ['key' => 'new']), 'primary', 'plus'))
        . ($safe ? '' : '')
        . ($list !== '' ? '<div class="table"><table class="tbl"><thead><tr><th>Snippet</th><th>Where</th><th>Pages</th><th>On/off</th><th>Status</th><th>Last change</th><th></th></tr></thead><tbody>' . $list . '</tbody></table></div>'
            : empty_state('No custom code yet', 'Tracking IDs for Google, Meta, TikTok and LinkedIn go under <a href="' . h(admin_url('tracking')) . '">Tracking & analytics</a>. Use custom code for anything else.', 'edit'))
        . '<p class="hint">' . (seo_can('code_publish') ? 'You can publish custom code.' : 'You can write and save snippets; the Software Team or an admin publishes them.') . ' If a snippet breaks the website, switch on <b>Safe mode</b> under Settings to turn all custom code off at once.</p>';
    seo_render('Custom code', $body, 'code');
}

function seo_code_edit(string $key): void
{
    $isNew = $key === 'new';
    $row = $isNew ? null : seo_row('code', $key);
    if (!$isNew && (!$row || $row['deleted_at'] !== null)) { flash('That snippet wasn\'t found.', 'err'); redirect(admin_url('code')); }
    $back = admin_url('code', ['key' => $key]);
    $tab = get_choice('tab', ['edit', 'history'], 'edit');
    $mayPublish = seo_can('code_publish');

    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        $name = $row ? '"' . $row['title'] . '"' : 'the snippet';
        if (!$isNew && $do === 'discard') { seo_discard('code', $key); seo_done('discard', $name, $back); }
        if (!$isNew && in_array($do, ['unpublish', 'delete'], true)) {
            if (!$mayPublish) { flash('Only the Software Team or an admin can take code off the website.', 'err'); redirect($back); }
            if ($do === 'unpublish') { seo_unpublish('code', $key); seo_done('unpublish', $name, $back); }
            seo_delete('code', $key);
            seo_done('delete', $name, admin_url('code'));
        }
        [$c, $errors] = seo_parse_code($key);
        if ($isNew) $key = bin2hex(random_bytes(4));
        $back = admin_url('code', ['key' => $key]);
        seo_save_draft('code', $key, $c, $c['name']);
        $name = '"' . $c['name'] . '"';
        foreach ($errors as $e) flash($e, 'err');
        if ($do === 'publish') {
            if (!$mayPublish) { flash('Saved. Only the Software Team or an admin can publish custom code: ask one of them to review and publish it.', 'err'); redirect($back); }
            $crit = array_filter(seo_code_warnings($c), fn($w) => $w[0] === 'crit');
            if ($errors || $crit) { foreach ($crit as $w) flash($w[1], 'err'); flash('Saved as a draft, but not published: fix the problems above first.', 'err'); redirect($back); }
            seo_publish('code', $key);
            seo_done('publish', $name, $back, 'Open the website and check that everything still works.');
        }
        seo_done('save', $name, $back, $mayPublish ? '' : 'Ask the Software Team to publish it.');
    }

    $c = $isNew ? seo_defaults('code') : seo_draft('code', $key);
    if ($isNew && ($t = (string) ($_GET['target'] ?? '')) !== '' && isset(seo_code_targets()[$t])) { $c['scope'] = 'only'; $c['targets'] = [$t]; }
    $title = $isNew ? 'New snippet' : $c['name'];
    $head = page_head($title, $row ? seo_status_badge($row) : badge('Not saved yet', 'muted'), btn_link('All snippets', admin_url('code'), 'sm ghost', 'left'));
    if (!$isNew) {
        $head .= tabs_html([
            ['label' => 'Edit', 'href' => $back, 'on' => $tab === 'edit'],
            ['label' => 'Change history', 'href' => admin_url('code', ['key' => $key, 'tab' => 'history']), 'on' => $tab === 'history'],
        ]);
        if ($tab === 'history') seo_render($title . ' · History', $head . card('Versions', seo_history_html($row, $back)), 'code');
    }

    $locs = '';
    foreach (SEO_CODE_LOCATIONS as $k => [$label, $hint]) {
        $locs .= '<label class="seo-radio"><input type="radio" name="location" value="' . h($k) . '"' . ($c['location'] === $k ? ' checked' : '') . '><span><b>' . h($label) . '</b><small>' . h($hint) . '</small></span></label>';
    }
    $scopes = '';
    foreach (['all' => 'Every page of the website', 'only' => 'Only on the pages ticked below', 'except' => 'Every page except the ones ticked below'] as $k => $label) {
        $scopes .= '<label class="seo-radio"><input type="radio" name="scope" value="' . $k . '"' . ($c['scope'] === $k ? ' checked' : '') . ' data-scope><span><b>' . h($label) . '</b></span></label>';
    }
    $targets = '';
    foreach (seo_code_targets() as $k => $label) {
        $targets .= '<label class="check"><input type="checkbox" name="targets[]" value="' . h($k) . '"' . (in_array($k, $c['targets'], true) ? ' checked' : '') . '> ' . h($label) . '</label>';
    }

    $main = card('Snippet', seo_input('name', 'Name', $c['name'] === 'Untitled snippet' && $isNew ? '' : $c['name'], ['max' => 120, 'wide' => true, 'required' => true, 'placeholder' => 'e.g. Google Ads conversion – reservation'])
            . seo_textarea('code', 'Code', $c['code'], ['rows' => 14, 'max' => 100000, 'code' => true, 'wide' => true,
                'placeholder' => "<script>\n  // paste the code you were given\n</script>",
                'hint' => 'Paste the snippet exactly as the tool gives it: HTML, &lt;script&gt; or &lt;style&gt;.'])
            . seo_switch('enabled', 'On', $c['enabled'], 'Off keeps the snippet saved without running it.'))
        . card('Where in the page', '<div class="seo-radios">' . $locs . '</div>')
        . card('Which pages', '<div class="seo-radios">' . $scopes . '</div><div class="seo-checks" data-targets>' . $targets . '</div>')
        . card('Note', seo_textarea('note', 'What is it for? Who asked for it?', $c['note'], ['rows' => 3, 'max' => 1000, 'wide' => true]));

    $warn = $isNew ? [] : seo_code_warnings($c);
    $side = card('Publish', ($row ? seo_row_meta($row) : '<p class="muted small">Not saved yet.</p>') . seo_actions([
            'status' => seo_status($row), 'publish' => $mayPublish,
            'publish_note' => 'Only the <b>Software Team</b> or an <b>admin</b> can publish custom code. Save your draft and ask them to review it.',
            'publish_confirm' => 'Publish this code? It will run in visitors\' browsers on the pages chosen.',
            'preview' => admin_url('', ['preview' => 'code', 'key' => $isNew ? '' : $key]),
            'unpublish' => $mayPublish ? 'Take this code off the website? It stays saved here.' : '',
            'delete' => !$isNew && $mayPublish ? 'Delete this snippet? It goes off the website. It can be restored from Change history.' : '',
        ]), '', 'seo-sticky')
        . (!$isNew ? card('Checks', seo_issues_html($warn)) : '')
        . card('Security', '<ul class="seo-mini"><li>Only paste code from tools you trust (Google, Meta, your agency).</li><li>Every change is kept with who made it, under Change history.</li><li>If the website breaks, switch on <b>Safe mode</b> in Settings: all custom code stops at once.</li></ul>');
    seo_render($title, $head . form_open($back, 'seo-form') . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>', 'code');
}
