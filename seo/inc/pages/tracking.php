<?php
/**
 * Tracking & analytics: GA4, Google Tag Manager, Search Console and other verification
 * tags, Meta / TikTok / LinkedIn pixels. The team types the ID; the official code is
 * added to every page of the website (api/seo-lib.php → seo_tracking_tags()).
 * Anything else (Google Ads conversions, Hotjar, Clarity…) goes under Custom code.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

function seo_parse_tracking(): array
{
    $errors = [];
    $t = seo_defaults('settings', 'tracking');
    foreach (seo_tracking_fields() as $k => [$label, , $re]) {
        $v = seo_tracking_clean($k, seo_post_text($k, 2000));
        if ($v !== '' && !preg_match($re, $v)) $errors[] = $label . ': "' . mb_strimwidth($v, 0, 40, '…') . '" doesn\'t look like a valid ID.';
        $t[$k] = mb_substr($v, 0, 120);
        if ($v !== '' && !seo_post_bool('on_' . $k)) $t['off'][] = $k;
    }
    return [$t, $errors];
}

function seo_page_tracking(): void
{
    $back = admin_url('tracking');
    $row = seo_row('settings', 'tracking');
    $tab = get_choice('tab', ['edit', 'history'], 'edit');
    if (is_post()) {
        require_csrf();
        $do = (string) ($_POST['do'] ?? 'save');
        if ($do === 'discard') { seo_discard('settings', 'tracking'); seo_done('discard', 'Tracking codes', $back); }
        [$t, $errors] = seo_parse_tracking();
        seo_save_draft('settings', 'tracking', $t, 'Tracking codes');
        foreach ($errors as $e) flash($e, 'err');
        if ($do === 'publish') {
            if ($errors) { flash('Saved as a draft, but not published: fix the IDs above first.', 'err'); redirect($back); }
            seo_publish('settings', 'tracking');
            seo_done('publish', 'Tracking codes', $back, 'They run on every page now. Check them with each tool\'s real-time view.');
        }
        seo_done('save', 'Tracking codes', $back);
    }

    $t = seo_draft('settings', 'tracking');
    $head = page_head('Tracking & analytics', 'Add an ID and publish: the official code goes on every page of the website. ' . seo_status_badge($row, 'Nothing set up'));
    $tabs = tabs_html([
        ['label' => 'Codes', 'href' => $back, 'on' => $tab === 'edit'],
        ['label' => 'Change history', 'href' => admin_url('tracking', ['tab' => 'history']), 'on' => $tab === 'history'],
    ]);
    if ($tab === 'history') seo_render('Tracking · History', $head . $tabs . card('Versions', seo_history_html($row, $back)), 'tracking');

    $groups = [];
    foreach (seo_tracking_fields() as $k => [$label, $help, $re, $ph, $group]) {
        $v = (string) $t[$k];
        $valid = $v === '' ? '' : (preg_match($re, $v) ? badge('Valid format', 'good') : badge('Check this ID', 'crit'));
        $on = $v === '' || !in_array($k, (array) $t['off'], true);
        $groups[$group] = ($groups[$group] ?? '') . '<div class="trk">'
            . '<div class="trk-main">' . seo_input($k, $label, $v, ['max' => 2000, 'placeholder' => $ph, 'hint' => h($help), 'attrs' => ' spellcheck="false" autocomplete="off"', 'wide' => true]) . '</div>'
            . '<div class="trk-side">' . $valid . '<label class="check"><input type="hidden" name="on_' . $k . '" value="0"><input type="checkbox" name="on_' . $k . '" value="1"' . ($on ? ' checked' : '') . '> On</label></div></div>';
    }
    $main = '';
    foreach ($groups as $g => $html) $main .= card($g, $html);
    $code = seo_tracking_tags($t);
    $main .= card('The code that will be added', '<details class="seo-help"><summary>' . icon('info', 14) . ' Show the code (read-only)</summary>'
        . '<p class="muted small">In &lt;head&gt;:</p><pre class="seo-pre">' . h($code['head'] ?: '(nothing)') . '</pre>'
        . '<p class="muted small">Right after &lt;body&gt;:</p><pre class="seo-pre">' . h($code['body_start'] ?: '(nothing)') . '</pre>'
        . '<p class="muted small">Before &lt;/body&gt;:</p><pre class="seo-pre">' . h($code['body_end'] ?: '(nothing)') . '</pre></details>'
        . '<p class="hint">Need something else (Google Ads conversions, Microsoft Clarity, Hotjar, a chat widget)? Paste it under <a href="' . h(admin_url('code')) . '">Custom code</a>.</p>');

    $side = card('Publish', seo_row_meta($row, 'Nothing saved yet: no tracking codes are on the website.') . seo_actions([
            'status' => seo_status($row), 'publish' => true,
            'preview' => admin_url('', ['preview' => 'settings', 'key' => 'tracking']),
            'publish_confirm' => 'Publish the tracking codes? They will run on every page of the website.',
        ]), '', 'seo-sticky')
        . card('Tips', '<ul class="seo-mini"><li>Use <b>either</b> GA4 here <b>or</b> GA4 inside Google Tag Manager, not both, or visits are counted twice.</li>'
            . '<li>You can paste a whole &lt;meta&gt; tag or code snippet: the ID is picked out for you.</li>'
            . '<li>Previews never run tracking codes, so your checks aren\'t counted as visits.</li>'
            . '<li>After publishing, open the website and check the tool\'s real-time / test events view.</li></ul>');
    seo_render('Tracking & analytics', $head . $tabs . form_open($back, 'seo-form') . '<div class="seo-editor"><div class="seo-main">' . $main . '</div><aside class="seo-side">' . $side . '</aside></div></form>', 'tracking');
}
