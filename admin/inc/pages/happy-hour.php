<?php
/**
 * Small Bites (formerly Happy Hour): what's in the scrolling ticker, and its on/off
 * switch. The dishes and prices are the "Small Bites" category of the food menu,
 * changed on the Menu & food page (see api/happy-hour.php).
 */
if (!defined('ADMIN')) { http_response_code(403); exit('Forbidden'); }

function admin_page_happy_hour(): void
{
    if (is_post()) {
        require_csrf();
        $saved = small_bites_settings();
        $on = !empty($_POST['tickerEnabled']);
        $changed = $on !== !empty($saved['tickerEnabled']);
        $saved['tickerEnabled'] = $on;
        if (!write_small_bites_settings($saved)) flash('Could not save. Please try again.', 'err');
        else {
            if ($changed) admin_log('happy.save', '', ['Scrolling ticker ' . ($on ? 'on' : 'off')]);
            flash($changed ? 'Saved. The website shows it on the next page load.' : 'Saved. Nothing had changed.');
        }
        redirect(admin_url('happy-hour'));
    }

    $sb = small_bites_public();
    $rows = '';
    foreach ($sb['items'] as $it) $rows .= '<tr><td>' . h($it['name']) . '</td><td>' . h($it['price']) . '</td></tr>';
    if ($rows === '') $rows = '<tr><td colspan="2" class="muted">No Small Bites are on the menu right now.</td></tr>';

    $body = page_head('Small Bites', 'Small Bites replaced the Happy Hour menu. They lead the website menu and scroll in the ticker across the site.',
            btn_link('View menu page', SITE_BASE . 'menu.html#small-bites', 'sm', 'external', ' target="_blank" rel="noopener"'))
        . '<form method="post" action="' . h(admin_url('happy-hour')) . '">' . csrf_field()
        . card('Settings', '<label class="check"><input type="checkbox" name="tickerEnabled" value="1" ' . ($sb['tickerEnabled'] ? 'checked' : '') . '> Show the scrolling ticker</label>'
            . '<div class="bar">' . btn_submit('Save', 'primary', '', '', 'check') . '</div>')
        . '</form>'
        . card('On the menu now', '<p class="muted">To change a price, hide a dish or add one, open <a href="' . h(admin_url('menu')) . '">Menu &amp; food</a> and look for Small Bites. The ticker follows.</p>'
            . '<div class="table"><table class="tbl"><thead><tr><th>Name</th><th>Price</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');
    admin_render('Small Bites', $body, 'happy-hour');
}
