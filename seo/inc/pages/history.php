<?php
/**
 * Change history: every save, publish and restore in the panel, newest first, with a
 * preview of each version and a button to put it back as the draft.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

const SEO_KIND_LABELS = ['page' => 'Page', 'blog' => 'Blog post', 'code' => 'Custom code', 'settings' => 'Settings'];

/** Where an item is edited. */
function seo_item_url(string $kind, string $key): string
{
    if ($kind === 'page') return admin_url('pages', ['file' => $key]);
    if ($kind === 'blog') return admin_url('blog', ['key' => $key]);
    if ($kind === 'code') return admin_url('code', ['key' => $key]);
    return admin_url(['tracking' => 'tracking', 'schema' => 'schema', 'schema_pages' => 'schema', 'site' => 'settings'][$key] ?? 'settings');
}

function seo_page_history(): void
{
    if (is_post()) {
        require_csrf();
        $rev = seo_revision_get((int) ($_POST['rev'] ?? 0));
        $back = (string) ($_POST['back'] ?? '');
        if (!$rev) { flash('That version wasn\'t found.', 'err'); redirect(admin_url('history')); }
        if ($rev['kind'] === 'settings' && $rev['item_key'] === 'site' && !seo_can('technical')) {
            flash('Only the Software Team or an admin can restore settings.', 'err');
            redirect(admin_url('history'));
        }
        seo_restore((int) $rev['id']);
        $url = seo_item_url($rev['kind'], $rev['item_key']);
        seo_done('restore', ($rev['title'] ?: $rev['item_key']), strpos($back, '?') === 0 ? $back : $url);
    }
    $kind = get_choice('kind', ['', 'page', 'blog', 'code', 'settings'], '');
    $rows = seo_revisions_all(300, $kind);
    $labels = ['save' => ['Saved draft', 'muted'], 'publish' => ['Published', 'good'], 'restore' => ['Restored', 'gold'], 'discard' => ['Draft discarded', 'muted'], 'unpublish' => ['Taken off site', 'warn'], 'delete' => ['Deleted', 'crit']];
    $list = '';
    foreach ($rows as $r) {
        [$label, $tone] = $labels[$r['action']] ?? [$r['action'], 'muted'];
        $list .= '<tr><td class="nowrap">' . h(date('M j, Y g:i A', strtotime($r['created_at']))) . '<span class="cell-sub">' . h(fmt_ago((int) strtotime($r['created_at']))) . '</span></td>'
            . '<td><a href="' . h(seo_item_url($r['kind'], $r['item_key'])) . '"><b>' . h($r['title'] ?: $r['item_key']) . '</b></a><span class="cell-sub">' . h(SEO_KIND_LABELS[$r['kind']] ?? $r['kind']) . ($r['deleted_at'] ? ' · deleted' : '') . '</span></td>'
            . '<td>' . badge($label, $tone) . '</td><td>' . h($r['username'] ?: '—') . '</td><td class="small">' . h(snip($r['summary'], 120)) . '</td>'
            . '<td class="nowrap"><a class="btn sm ghost" href="' . h(admin_url('', ['preview' => 'rev', 'id' => $r['id']])) . '" target="_blank" rel="noopener">' . icon('external', 14) . '<span>Preview</span></a> '
            . form_open(admin_url('history'), 'inline') . '<input type="hidden" name="rev" value="' . (int) $r['id'] . '">'
            . btn_submit('Restore', 'sm', 'do', 'restore', 'refresh', 'Put this version back as the draft? Nothing changes on the website until it is published.') . '</form></td></tr>';
    }
    $tabs = [['label' => 'Everything', 'href' => admin_url('history'), 'on' => $kind === '']];
    foreach (SEO_KIND_LABELS as $k => $l) $tabs[] = ['label' => $l . 's', 'href' => admin_url('history', ['kind' => $k]), 'on' => $kind === $k];
    $body = page_head('Change history', 'Every version of everything in this panel: who changed what, and when. Preview any version, or restore it as the draft and publish it again.')
        . tabs_html($tabs)
        . ($list !== '' ? '<div class="table"><table class="tbl"><thead><tr><th>When</th><th>Item</th><th>What</th><th>Who</th><th>Changes</th><th></th></tr></thead><tbody>' . $list . '</tbody></table></div>'
            : empty_state('Nothing changed yet', 'Saves, publishes and restores will be listed here.', 'clock'))
        . '<p class="hint">Sign-ins and publishes also appear in the admin panel\'s Activity log.</p>';
    seo_render('Change history', $body, 'history');
}
