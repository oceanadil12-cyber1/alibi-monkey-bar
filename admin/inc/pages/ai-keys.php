<?php
/**
 * AI keys: the API keys the chat assistant answers with (api/ai-keys.php). Up to
 * AI_KEYS_MAX keys from any provider, each with its model, an on/off switch and an
 * optional token limit that turns it off by itself (and back on when the next day or
 * month starts). How they are shared and the config.php backup are set here too.
 * The owner, Admin and Software Team accounts only (ADMIN_TECH_PAGES).
 *
 * Keys are stored encrypted and never shown again after saving: the list shows the
 * last four characters. "Load models" (admin/assets/ai-keys.js) asks the provider which
 * models the key can use: POST ?page=ai-keys&ajax=models.
 */
if (!defined('ADMIN')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/../../../api/ai-keys.php';

/** JSON for "Load models": the provider's list for the key typed (or the saved one). */
function ai_keys_ajax_models(): void
{
    if (!is_post()) send_json(['ok' => false, 'error' => 'Use POST.'], 405);
    if (!hash_equals(admin_csrf(), (string) ($_POST['csrf'] ?? ''))) send_json(['ok' => false, 'error' => 'This page had expired. Reload it and try again.'], 403);
    if (rate_limited('ai-models', 40, 600)) send_json(['ok' => false, 'error' => 'Too many tries in a short time. Wait a few minutes.'], 429);
    $provider = (string) ($_POST['provider'] ?? '');
    if (!isset(AI_PROVIDERS[$provider])) send_json(['ok' => false, 'error' => 'Pick a provider first.'], 400);
    $key = trim((string) ($_POST['api_key'] ?? ''));
    $baseUrl = trim((string) ($_POST['base_url'] ?? ''));
    $id = (int) ($_POST['id'] ?? 0);
    if ($key === '' && $id > 0 && ($saved = ai_key_get($id)) && $saved['provider'] === $provider) {
        $key = (string) ai_decrypt((string) $saved['key_enc']);
        if ($baseUrl === '') $baseUrl = (string) $saved['base_url'];
    }
    $p = AI_PROVIDERS[$provider];
    if ($key === '' && empty($p['key_optional'])) send_json(['ok' => false, 'error' => 'Paste the API key first: the list depends on what the key may use.'], 400);
    if (!empty($p['needs_url']) && !ai_keys_url_ok($baseUrl)) send_json(['ok' => false, 'error' => 'Type the API address first (starting with https://).'], 400);
    try {
        $models = ai_list_models($provider, $key, $baseUrl);
    } catch (Throwable $e) {
        send_json(['ok' => false, 'error' => $e->getMessage()], 200);
    }
    send_json(['ok' => true, 'models' => $models, 'listed' => empty($p['no_list'])]);
}

function ai_keys_url_ok(string $url): bool
{
    return (bool) preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $url) && strlen($url) <= 255;
}

/** Number all keys 10, 20, 30… in their current order (so "up" and "down" always have room). */
function ai_keys_renumber(): void
{
    $stmt = db()->prepare('UPDATE chat_ai_keys SET sort_order = ? WHERE id = ?');
    foreach (ai_keys_all() as $i => $k) $stmt->execute([($i + 1) * 10, (int) $k['id']]);
}

function ai_keys_handle_post(): void
{
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $back = admin_url('ai-keys');

    if ($action === 'settings') {
        $old = ai_pool_settings();
        ai_pool_settings_save(['mode' => (string) ($_POST['mode'] ?? ''), 'config_backup' => !empty($_POST['config_backup'])]);
        $new = ai_pool_settings();
        $changes = [];
        if ($old['mode'] !== $new['mode']) $changes[] = 'Keys used: ' . ($new['mode'] === 'share' ? 'take turns' : 'in order');
        if ($old['config_backup'] !== $new['config_backup']) $changes[] = 'config.php backup ' . ($new['config_backup'] ? 'on' : 'off');
        if ($changes) admin_log('ai.settings', '', $changes);
        flash('Saved. The chat uses the new setting from its next answer.');
        redirect($back);
    }

    $k = $id > 0 ? ai_key_get($id) : null;
    if ($id > 0 && !$k) {
        flash('That key was already deleted.', 'err');
        redirect($back);
    }

    if ($action === 'save') {
        $provider = (string) ($_POST['provider'] ?? '');
        $p = AI_PROVIDERS[$provider] ?? null;
        $label = trim(post_str('label', 60));
        $model = trim(post_str('model', 160));
        $baseUrl = rtrim(trim(post_str('base_url', 255)), '/');
        $apiKey = trim((string) ($_POST['api_key'] ?? ''));
        $apiKey = preg_replace('/^(Bearer\s+|["\'])|["\']$/i', '', $apiKey); // pasted with "Bearer " or quotes
        $limit = max(0, (int) preg_replace('/[^\d]/', '', (string) ($_POST['token_limit'] ?? '0')));
        $period = isset(AI_LIMIT_PERIODS[$_POST['limit_period'] ?? '']) ? (string) $_POST['limit_period'] : 'day';
        $enabled = ($_POST['enabled'] ?? '1') === '1' ? 1 : 0;

        $errors = [];
        if (!$p) $errors[] = 'Pick a provider.';
        if (!$k && ai_keys_count() >= AI_KEYS_MAX) $errors[] = 'There are already ' . AI_KEYS_MAX . ' keys. Delete one first.';
        if ($p && !empty($p['needs_url']) && !ai_keys_url_ok($baseUrl)) $errors[] = 'Type the API address, starting with https:// (for example ' . $p['url_hint'] . ').';
        if ($model === '') $errors[] = 'Pick or type a model (press "Load models" to see the ones this key can use).';
        $keyChanged = $apiKey !== '' || !$k || ($k && $k['provider'] !== $provider);
        if ($keyChanged && $apiKey === '' && !($p['key_optional'] ?? false)) $errors[] = $k ? 'Paste the key again: the provider changed.' : 'Paste the API key.';
        if ($apiKey !== '' && (strlen($apiKey) > 400 || preg_match('/\s/', $apiKey))) $errors[] = 'That doesn\'t look like an API key (it has spaces or is very long). Copy it again from the provider.';
        if ($errors) {
            flash(implode(' ', $errors), 'err');
            // Keep what was typed (never the key) so nothing has to be filled in again.
            $_SESSION['ai_key_form'] = compact('provider', 'label', 'model', 'baseUrl', 'limit', 'period', 'enabled');
            redirect(admin_url('ai-keys', $k ? ['edit' => $id] : []) . '#key-form');
        }
        if ($label === '') {
            $same = (int) db()->query('SELECT COUNT(*) FROM chat_ai_keys WHERE provider = ' . db()->quote($provider))->fetchColumn();
            $label = preg_replace('/\s*\(.*\)$/', '', $p['label']) . ' ' . ($k ? '' : $same + 1);
            $label = trim($label);
        }

        $row = [
            'label' => $label, 'provider' => $provider, 'model' => $model, 'base_url' => !empty($p['needs_url']) ? $baseUrl : '',
            'enabled' => $enabled, 'token_limit' => $limit, 'limit_period' => $period, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($keyChanged) $row += ['key_enc' => ai_encrypt($apiKey), 'key_hint' => ai_key_hint($apiKey)];
        // A new key, model or address is checked afresh; a refused key isn't kept off for something that changed.
        if (!$k || $keyChanged || $k['model'] !== $model || $k['base_url'] !== $row['base_url']) {
            $row += ['status' => 'untested', 'cooldown_until' => null, 'cooldown_reason' => '', 'last_error' => ''];
        }
        // A different period starts its count again.
        if ($k && $k['limit_period'] !== $period) $row += ['usage_period' => '', 'tokens_period' => 0];

        if ($k) {
            db_update('chat_ai_keys', $row, ['id' => $id]);
            $changes = [];
            foreach (['label' => 'Name', 'provider' => 'Provider', 'model' => 'Model', 'base_url' => 'API address', 'enabled' => 'On/off', 'token_limit' => 'Token limit', 'limit_period' => 'Limit period'] as $f => $name) {
                if ((string) $k[$f] !== (string) $row[$f]) $changes[] = $name . ' changed';
            }
            if ($apiKey !== '') $changes[] = 'Key replaced (' . ai_key_hint($apiKey) . ')';
            admin_log('ai.key.edit', $label, $changes);
        } else {
            $max = (int) db()->query('SELECT COALESCE(MAX(sort_order), 0) FROM chat_ai_keys')->fetchColumn();
            $id = db_insert('chat_ai_keys', $row + [
                'key_enc' => $row['key_enc'] ?? ai_encrypt(''), 'sort_order' => $max + 10,
                'created_by' => (string) ($_SESSION['admin_user'] ?? ''),
            ]);
            admin_log('ai.key.add', $label, [AI_PROVIDERS[$provider]['label'] . ' · ' . $model . ' · ' . ($row['key_hint'] ?? '')]);
        }
        unset($_SESSION['ai_key_form']);

        if (!empty($_POST['test']) && $enabled) {
            [$ok, $msg] = ai_test_key(ai_key_get($id));
            flash(($k ? 'Saved' : 'Key added') . ($ok ? ' and tested. ' . $msg : ', but the test failed: ' . $msg), $ok ? 'ok' : 'err');
        } else {
            flash($k ? 'Saved.' : 'Key added.' . ($enabled ? ' Press Test to check it.' : ''));
        }
        redirect($back);
    }

    if (!$k) redirect($back);

    if ($action === 'test') {
        [$ok, $msg] = ai_test_key($k);
        admin_log('ai.key.test', $k['label'], [$ok ? 'Works' : 'Failed']);
        flash($k['label'] . ': ' . $msg, $ok ? 'ok' : 'err');
    } elseif ($action === 'toggle') {
        $on = (int) $k['enabled'] ? 0 : 1;
        db_update('chat_ai_keys', ['enabled' => $on, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        admin_log('ai.key.toggle', $k['label'], [$on ? 'Switched on' : 'Switched off']);
        flash($k['label'] . ($on ? ' is on again.' : ' is off: the chat won\'t use it.'));
    } elseif ($action === 'reset') {
        db_update('chat_ai_keys', ['tokens_period' => 0, 'usage_period' => '', 'cooldown_until' => null, 'cooldown_reason' => '',
            'status' => in_array($k['status'], ['rejected', 'model'], true) ? 'untested' : $k['status']], ['id' => $id]);
        admin_log('ai.key.reset', $k['label'], ['Count and pauses cleared']);
        flash($k['label'] . ': its count and any pause were cleared, so the chat uses it again.');
    } elseif ($action === 'up' || $action === 'down') {
        ai_keys_renumber();
        $all = ai_keys_all();
        $ids = array_map('intval', array_column($all, 'id'));
        $i = array_search($id, $ids, true);
        $j = $action === 'up' ? $i - 1 : $i + 1;
        if ($i !== false && isset($all[$j])) {
            db_update('chat_ai_keys', ['sort_order' => (int) $all[$j]['sort_order']], ['id' => $id]);
            db_update('chat_ai_keys', ['sort_order' => (int) $all[$i]['sort_order']], ['id' => (int) $all[$j]['id']]);
            admin_log('ai.key.order', $k['label'], ['Moved ' . $action]);
        }
    } elseif ($action === 'delete') {
        db()->prepare('DELETE FROM chat_ai_keys WHERE id = ?')->execute([$id]);
        admin_log('ai.key.delete', $k['label'], [AI_PROVIDERS[$k['provider']]['label'] ?? $k['provider']]);
        flash($k['label'] . ' was deleted.');
    }
    redirect($back);
}

/** "1,234,567" → "1.2M": short token counts for the table. */
function ai_keys_num(int $n): string
{
    if ($n >= 1000000) return rtrim(rtrim(number_format($n / 1000000, 1), '0'), '.') . 'M';
    if ($n >= 10000) return round($n / 1000) . 'k';
    return number_format($n);
}

function admin_page_ai_keys(): void
{
    if (($_GET['ajax'] ?? '') === 'models') ai_keys_ajax_models();
    if (is_post()) {
        require_csrf();
        ai_keys_handle_post();
    }

    $keys = ai_keys_all();
    $settings = ai_pool_settings();
    $backupList = ai_config_backup_list();
    $states = [];
    foreach ($keys as $k) $states[(int) $k['id']] = ai_key_state($k);
    $usable = count(array_filter($states, fn($s) => in_array($s[0], ['active', 'untested'], true)));
    $waiting = count(array_filter($states, fn($s) => in_array($s[0], ['limit', 'paused'], true)));
    $tokens = array_sum(array_map(fn($k) => (int) $k['tokens_total'], $keys));

    // ----- how the keys are used -----
    $modeHtml = '';
    foreach (AI_POOL_MODES as $value => $text) {
        $modeHtml .= '<label class="check"><input type="radio" name="mode" value="' . h($value) . '"' . ($settings['mode'] === $value ? ' checked' : '') . '> ' . h($text) . '</label>';
    }
    $backupText = $backupList ? 'The keys in config.php: ' . implode(', ', $backupList) . '.' : 'There are no keys in config.php right now, so this does nothing yet.';
    $settingsForm = form_open(admin_url('ai-keys')) . '<input type="hidden" name="action" value="settings">'
        . '<div class="ak-modes">' . $modeHtml . '</div>'
        . '<label class="check"><input type="checkbox" name="config_backup" value="1"' . ($settings['config_backup'] ? ' checked' : '') . '> When no key here can answer, use the keys in config.php as a backup</label>'
        . '<p class="muted small">' . h($backupText) . ' With no keys on this page the chat always uses config.php, as before.</p>'
        . '<div class="bar">' . btn_submit('Save', 'sm primary', '', '', 'check') . '</div></form>';

    $warn = '';
    if ($keys && $usable === 0) {
        $warn = '<div class="flash err" role="alert">' . icon('alert', 16) . '<span>' . h($settings['config_backup'] && $backupList
            ? 'No key on this page can answer right now, so the chat is using the backup keys in config.php.'
            : 'No key can answer right now, so the chat assistant can\'t answer guests. Turn a key on, fix it, or add one.') . '</span></div>';
    }

    $overview = card('How the keys are used', '<div class="minis ak-minis">'
            . '<div><b>' . $usable . '</b>in use now</div>'
            . '<div><b>' . $waiting . '</b>paused, back by themselves</div>'
            . '<div><b>' . (count($keys) - $usable - $waiting) . '</b>off or need fixing</div>'
            . '<div><b>' . ai_keys_num($tokens) . '</b>tokens used in all</div>'
        . '</div><div class="gap"></div>' . $settingsForm);

    // ----- the keys -----
    $rows = '';
    $n = count($keys);
    foreach ($keys as $i => $k) {
        $id = (int) $k['id'];
        [$code, $label, $tone, $why] = $states[$id];
        $p = AI_PROVIDERS[$k['provider']] ?? ['label' => $k['provider']];
        $limit = (int) $k['token_limit'];
        $used = ai_tokens_in_period($k);
        $periodWord = ['day' => 'today', 'month' => 'this month', 'total' => 'in total'][$k['limit_period']] ?? 'today';
        $meter = $limit > 0
            ? '<div class="ak-meter" title="' . h(number_format($used) . ' of ' . number_format($limit) . ' tokens ' . $periodWord) . '"><span style="width:' . min(100, (int) round($used * 100 / $limit)) . '%"' . ($used >= $limit ? ' class="full"' : '') . '></span></div>'
              . '<small class="muted">' . ai_keys_num($used) . ' of ' . ai_keys_num($limit) . ' ' . h($periodWord) . '</small>'
            : '<small class="muted">' . ai_keys_num($used) . ' ' . h($periodWord) . ', no limit</small>';
        $act = fn(string $a, string $text, string $icon, string $class = 'sm', string $confirm = '') =>
            form_open(admin_url('ai-keys')) . '<input type="hidden" name="action" value="' . $a . '"><input type="hidden" name="id" value="' . $id . '">'
            . btn_submit($text, $class, '', '', $icon, $confirm) . '</form>';
        $err = $k['last_error'] !== '' && $k['last_error_at'] && in_array($code, ['rejected', 'model', 'paused', 'unreadable'], true)
            ? '<small class="ak-err">' . h(snip((string) $k['last_error'], 160)) . '</small>' : '';
        $rows .= '<tr' . ($code === 'off' ? ' class="ak-off"' : '') . '>'
            . '<td class="ak-pos">' . ($i + 1)
            .   ($settings['mode'] === 'order' && $n > 1 ? '<span class="ak-move">' . ($i > 0 ? $act('up', 'Up', '', 'sm ghost') : '') . ($i < $n - 1 ? $act('down', 'Down', '', 'sm ghost') : '') . '</span>' : '') . '</td>'
            . '<td><b>' . h($k['label']) . '</b><small class="muted ak-sub">' . h($p['label']) . ' · <code>' . h($k['model']) . '</code></small>'
            .   '<small class="muted ak-sub">Key ' . h($k['key_hint'] ?: '(none)') . ($k['base_url'] !== '' ? ' · ' . h(parse_url($k['base_url'], PHP_URL_HOST) ?: $k['base_url']) : '') . '</small></td>'
            . '<td>' . badge($label, $tone) . '<small class="muted ak-sub">' . h($why) . '</small>' . $err . '</td>'
            . '<td class="ak-use">' . $meter . '<small class="muted ak-sub">' . ai_keys_num((int) $k['tokens_total']) . ' in all · ' . plural((int) $k['requests_total'], 'answer') . '</small>'
            .   '<small class="muted ak-sub">' . ($k['last_ok_at'] ? 'Last answer ' . h(fmt_ago((int) strtotime((string) $k['last_ok_at']))) : 'Not used yet') . '</small></td>'
            . '<td class="act"><div class="btns ak-btns">'
            .   $act('test', 'Test', 'refresh')
            .   btn_link('Edit', admin_url('ai-keys', ['edit' => $id]) . '#key-form', 'sm', 'edit')
            .   $act('toggle', (int) $k['enabled'] ? 'Turn off' : 'Turn on', (int) $k['enabled'] ? 'x' : 'check')
            .   (($used > 0 && $limit > 0) || in_array($code, ['paused', 'rejected', 'model'], true) ? $act('reset', 'Reset', 'refresh', 'sm ghost', 'Clear this key\'s token count and any pause, so the chat uses it again now?') : '')
            .   $act('delete', 'Delete', 'trash', 'sm ghost', 'Delete the key "' . $k['label'] . '"? The chat stops using it at once.')
            . '</div></td></tr>';
    }
    $list = $keys
        ? '<div class="table"><table class="tbl ak-tbl"><thead><tr><th>#</th><th>Key</th><th>Status</th><th>Tokens</th><th class="act">Actions</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
          . '<p class="muted small">' . ($settings['mode'] === 'share'
                ? 'Taking turns: each chat goes to the key used longest ago; if it fails, the next one answers.'
                : 'In order: the chat uses the first key that can answer, top to bottom. Use the arrows to change the order.') . '</p>'
        : empty_state('No AI keys yet', $backupList ? 'The chat is answering with the keys in config.php (' . implode(', ', $backupList) . '). Add keys below to manage them here.' : 'Add a key below so the chat assistant can answer guests.', 'lock');

    // ----- add / edit -----
    $editId = (int) ($_GET['edit'] ?? 0);
    $edit = $editId > 0 ? ai_key_get($editId) : null;
    $f = $_SESSION['ai_key_form'] ?? null;
    unset($_SESSION['ai_key_form']);
    $v = [
        'provider' => $f['provider'] ?? ($edit['provider'] ?? 'groq'),
        'label'    => $f['label'] ?? ($edit['label'] ?? ''),
        'model'    => $f['model'] ?? ($edit['model'] ?? ''),
        'base_url' => $f['baseUrl'] ?? ($edit['base_url'] ?? ''),
        'limit'    => (int) ($f['limit'] ?? ($edit['token_limit'] ?? 0)),
        'period'   => $f['period'] ?? ($edit['limit_period'] ?? 'day'),
        'enabled'  => (int) ($f['enabled'] ?? ($edit['enabled'] ?? 1)),
    ];
    $opts = '';
    foreach (AI_PROVIDERS as $pid => $p) {
        $opts .= '<option value="' . h($pid) . '"' . ($pid === $v['provider'] ? ' selected' : '')
            . ' data-keys="' . h($p['keys']) . '" data-needs-url="' . (!empty($p['needs_url']) ? '1' : '') . '" data-url-hint="' . h($p['url_hint'] ?? '') . '"'
            . ' data-key-optional="' . (!empty($p['key_optional']) ? '1' : '') . '" data-models="' . h(json_encode($p['models'] ?? [])) . '">' . h($p['label']) . '</option>';
    }
    $periodOpts = '';
    foreach (AI_LIMIT_PERIODS as $pv => $pl) $periodOpts .= '<option value="' . h($pv) . '"' . ($pv === $v['period'] ? ' selected' : '') . '>' . h($pl) . '</option>';
    $field = fn(string $label, string $control, string $help = '', string $class = '', string $attrs = '') =>
        '<label class="field' . ($class !== '' ? ' ' . $class : '') . '"' . $attrs . '><span>' . h($label) . '</span>' . $control . ($help !== '' ? '<small class="muted">' . $help . '</small>' : '') . '</label>';
    $needsUrl = !empty(AI_PROVIDERS[$v['provider']]['needs_url']);

    $full = !$edit && count($keys) >= AI_KEYS_MAX;
    $form = $full
        ? '<p class="muted">There are ' . AI_KEYS_MAX . ' keys, the most this page holds. Delete one to add another.</p>'
        : form_open(admin_url('ai-keys', $edit ? ['edit' => $editId] : []), 'ak-form') . '<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="' . ($edit ? $editId : 0) . '">'
            . '<div class="form-grid" data-ai-form data-models-url="' . h(admin_url('ai-keys', ['ajax' => 'models'])) . '">'
            . $field('Provider', '<select name="provider" data-ai-provider>' . $opts . '</select>', '<a href="" target="_blank" rel="noopener noreferrer" data-ai-keys-link hidden>Get a key from this provider</a>')
            . $field('Name', '<input name="label" maxlength="60" value="' . h($v['label']) . '" placeholder="e.g. Groq key 1">', 'Only for this list. Blank: the provider\'s name and a number.')
            . $field('API address', '<input name="base_url" maxlength="255" value="' . h($v['base_url']) . '" placeholder="https://" data-ai-url inputmode="url">', 'The address that ends in /v1 (without /chat/completions).', 'wide', ' data-ai-url-row' . ($needsUrl ? '' : ' hidden'))
            . $field('API key', '<span class="ak-keyrow"><input type="password" name="api_key" maxlength="400" autocomplete="off" spellcheck="false" data-ai-key placeholder="' . h($edit ? 'Saved (' . $edit['key_hint'] . '). Leave blank to keep it' : 'Paste the key') . '">'
                . '<button type="button" class="btn sm ghost" data-ai-show>Show</button></span>',
                'Stored encrypted. After saving, only its last four characters are shown.', 'wide')
            . '<div class="field wide"><span>Model</span><span class="ak-modelrow"><input name="model" maxlength="160" value="' . h($v['model']) . '" list="ai-model-list" required data-ai-model placeholder="Load the list, or type the model\'s name">'
                . '<button type="button" class="btn sm" data-ai-load>' . icon('refresh', 16) . '<span>Load models</span></button></span>'
                . '<datalist id="ai-model-list"></datalist>'
                . '<select data-ai-model-select hidden aria-label="Models this key can use"></select>'
                . '<small class="muted" data-ai-load-status>"Load models" asks the provider which models this key can use.</small></div>'
            . $field('Status', '<select name="enabled"><option value="1"' . ($v['enabled'] ? ' selected' : '') . '>On: the chat may use it</option><option value="0"' . (!$v['enabled'] ? ' selected' : '') . '>Off: keep it, don\'t use it</option></select>')
            . '<div class="field"><span>Turn off by itself after</span><span class="ak-limitrow"><input name="token_limit" type="number" min="0" step="1000" value="' . ($v['limit'] ?: '') . '" placeholder="No limit" inputmode="numeric"> <span class="muted">tokens</span> <select name="limit_period">' . $periodOpts . '</select></span>'
                . '<small class="muted">Blank or 0: no limit. It comes back on by itself when the next day or month starts. One chat answer uses about 4,000 to 9,000 tokens.</small></div>'
            . '<label class="check wide"><input type="checkbox" name="test" value="1" checked> Test the key after saving (one tiny request)</label>'
            . '</div>'
            . '<div class="bar">' . btn_submit($edit ? 'Save changes' : 'Add key', 'primary', '', '', $edit ? 'check' : 'plus')
            . ($edit ? btn_link('Cancel', admin_url('ai-keys'), 'ghost') : '') . '</div></form>';

    $body = page_head('AI keys', 'The API keys the chat assistant answers with. Add keys from any provider (up to ' . AI_KEYS_MAX . '): the chat shares them or uses them in order, and when one runs out or is refused it moves to the next, so guests always get an answer.',
            btn_link('Chat settings', admin_url('chat-settings'), 'sm', 'sliders'))
        . $warn
        . $overview
        . card('Keys (' . count($keys) . ' of ' . AI_KEYS_MAX . ')', $list)
        . '<div id="key-form"></div>'
        . card($edit ? 'Edit "' . $edit['label'] . '"' : 'Add a key', $form);
    admin_render('AI keys', $body, 'ai-keys', ['ai-keys.js']);
}
