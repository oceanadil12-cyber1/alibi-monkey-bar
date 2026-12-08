<?php
/**
 * The chat assistant's AI keys (Admin → AI keys): any number of keys (up to AI_KEYS_MAX)
 * from any provider, stored in the chat_ai_keys table with the key itself encrypted.
 *
 * api/chat.php asks ai_pool_candidates() for the keys it may use right now and tries them
 * one after another (ai_ask_key()) until one answers, so a key that runs out, is busy or
 * is refused never stops the chat. The admin picks how they are used:
 *   'share'  take turns: the key used longest ago goes first, so the load is spread;
 *   'order'  in the admin's order: the first key until it fails or hits its limit.
 *
 * Each key can turn itself off: a token limit per day, per month or in total (back on by
 * itself when the next day or month starts). A provider's "limit reached" or "busy" answer
 * pauses the key for a while and it is tried again automatically; a refused key or an
 * unknown model stays off until it is fixed and tested again.
 *
 * Every provider here speaks the common "OpenAI-style" chat API except Anthropic, which
 * has its own (spoken directly, no SDK needed).
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/db.php';

const AI_KEYS_MAX = 20;

/**
 * Providers: label, API address (base), where to get a key, and optionally
 * type 'anthropic', auth 'api-key' (header name instead of a Bearer token), needs_url
 * (the admin types the address), tools false (no ordering tool), no_list (no model list),
 * models_url, extra (added to every request), per_model (extra by model-name prefix) and
 * models (suggestions shown before the list is loaded from the provider).
 */
const AI_PROVIDERS = [
    'openai'      => ['label' => 'OpenAI (ChatGPT)', 'base' => 'https://api.openai.com/v1', 'keys' => 'https://platform.openai.com/api-keys'],
    'anthropic'   => ['label' => 'Anthropic (Claude)', 'type' => 'anthropic', 'base' => 'https://api.anthropic.com/v1', 'keys' => 'https://console.anthropic.com/settings/keys',
                      'models' => ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-2']],
    'gemini'      => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'keys' => 'https://aistudio.google.com/apikey',
                      'models' => ['gemini-3.8-flash']],
    'groq'        => ['label' => 'Groq', 'base' => 'https://api.groq.com/openai/v1', 'keys' => 'https://console.groq.com/keys',
                      // Groq's free plan checks input + max_completion_tokens against its per-minute limit.
                      'extra' => ['max_completion_tokens' => 700],
                      'per_model' => ['openai/gpt-oss' => ['reasoning_effort' => 'low'], 'qwen/' => ['reasoning_effort' => 'none']],
                      'models' => ['openai/gpt-oss-120b']],
    'mistral'     => ['label' => 'Mistral', 'base' => 'https://api.mistral.ai/v1', 'keys' => 'https://console.mistral.ai/api-keys',
                      'extra' => ['max_tokens' => 700], 'models' => ['ministral-14b-latest']],
    'deepseek'    => ['label' => 'DeepSeek', 'base' => 'https://api.deepseek.com', 'keys' => 'https://platform.deepseek.com/api_keys'],
    'xai'         => ['label' => 'xAI (Grok)', 'base' => 'https://api.x.ai/v1', 'keys' => 'https://console.x.ai'],
    'openrouter'  => ['label' => 'OpenRouter (hundreds of models, one key)', 'base' => 'https://openrouter.ai/api/v1', 'keys' => 'https://openrouter.ai/keys'],
    'together'    => ['label' => 'Together AI', 'base' => 'https://api.together.xyz/v1', 'keys' => 'https://api.together.ai/settings/api-keys'],
    'fireworks'   => ['label' => 'Fireworks AI', 'base' => 'https://api.fireworks.ai/inference/v1', 'keys' => 'https://fireworks.ai/account/api-keys'],
    'cerebras'    => ['label' => 'Cerebras', 'base' => 'https://api.cerebras.ai/v1', 'keys' => 'https://cloud.cerebras.ai'],
    'sambanova'   => ['label' => 'SambaNova', 'base' => 'https://api.sambanova.ai/v1', 'keys' => 'https://cloud.sambanova.ai/apis'],
    'perplexity'  => ['label' => 'Perplexity', 'base' => 'https://api.perplexity.ai', 'keys' => 'https://www.perplexity.ai/settings/api', 'tools' => false, 'no_list' => true],
    'cohere'      => ['label' => 'Cohere', 'base' => 'https://api.cohere.ai/compatibility/v1', 'keys' => 'https://dashboard.cohere.com/api-keys',
                      'models_url' => 'https://api.cohere.com/v1/models?endpoint=chat&page_size=1000'],
    'huggingface' => ['label' => 'Hugging Face', 'base' => 'https://router.huggingface.co/v1', 'keys' => 'https://huggingface.co/settings/tokens'],
    'nvidia'      => ['label' => 'NVIDIA NIM', 'base' => 'https://integrate.api.nvidia.com/v1', 'keys' => 'https://build.nvidia.com'],
    'moonshot'    => ['label' => 'Moonshot AI (Kimi)', 'base' => 'https://api.moonshot.ai/v1', 'keys' => 'https://platform.moonshot.ai/console/api-keys'],
    'qwen'        => ['label' => 'Alibaba Cloud (Qwen)', 'base' => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1', 'keys' => 'https://modelstudio.console.alibabacloud.com'],
    'azure'       => ['label' => 'Azure OpenAI', 'base' => '', 'needs_url' => true, 'auth' => 'api-key', 'keys' => 'https://portal.azure.com',
                      'url_hint' => 'https://YOUR-RESOURCE.openai.azure.com/openai/v1'],
    'custom'      => ['label' => 'Other (any OpenAI-compatible API)', 'base' => '', 'needs_url' => true, 'key_optional' => true, 'keys' => '',
                      'url_hint' => 'https://api.example.com/v1'],
];

const AI_LIMIT_PERIODS = ['day' => 'per day', 'month' => 'per month', 'total' => 'in total'];
const AI_POOL_MODES = [
    'share' => 'Take turns: spread the chats over every active key',
    'order' => 'In order: use the first key until it runs out, then the next',
];

/** An AI request that failed; $kind says what to do with the key (see ai_error_kind()). */
class AiKeyError extends RuntimeException
{
    public string $kind;
    public int $wait;

    public function __construct(string $message, string $kind = 'busy', int $wait = 60)
    {
        parent::__construct($message);
        $this->kind = $kind;
        $this->wait = $wait;
    }
}

// ---------- settings ----------

function ai_pool_settings(): array
{
    $s = [];
    try {
        $s = db_setting('ai_pool', []);
    } catch (Throwable $e) {
    }
    $s = is_array($s) ? $s : [];
    return [
        'mode'          => isset(AI_POOL_MODES[$s['mode'] ?? '']) ? $s['mode'] : 'share',
        'config_backup' => !array_key_exists('config_backup', $s) || !empty($s['config_backup']),
    ];
}

function ai_pool_settings_save(array $s): void
{
    db_setting_save('ai_pool', [
        'mode'          => isset(AI_POOL_MODES[$s['mode'] ?? '']) ? $s['mode'] : 'share',
        'config_backup' => !empty($s['config_backup']),
    ]);
}

/** The AIs set in config.php (chat_provider, chat_fallback) that have what they need: used as a backup. */
function ai_config_backup_list(): array
{
    $c = config();
    $fallbacks = is_array($c['chat_fallback']) ? $c['chat_fallback'] : explode(',', (string) $c['chat_fallback']);
    $keyOf = ['groq' => 'groq_api_key', 'mistral' => 'mistral_api_key', 'gemini' => 'gemini_api_key', 'claude' => 'anthropic_api_key'];
    $out = [];
    foreach (array_unique(array_filter(array_map('trim', array_merge([(string) $c['chat_provider']], $fallbacks)))) as $choice) {
        $name = explode(':', $choice, 2)[0];
        if ($name === 'ollama') $out[] = 'Ollama (this computer)';
        elseif (isset($keyOf[$name]) && (string) ($c[$keyOf[$name]] ?? '') !== '') $out[] = ucfirst($name);
    }
    return array_values(array_unique($out));
}

// ---------- the key itself, encrypted ----------

/** 32 bytes for AES-256: config 'ai_keys_secret' if set, else a random secret kept in data_dir(). */
function ai_secret(): string
{
    $configured = (string) (config()['ai_keys_secret'] ?? '');
    if ($configured !== '') return hash('sha256', $configured, true);
    $file = data_dir() . '/.ai-keys-secret';
    if (!is_file($file)) {
        if (!is_dir(data_dir())) @mkdir(data_dir(), 0750, true);
        $fh = @fopen($file, 'x'); // 'x': two requests at once can't both write one
        if ($fh) {
            fwrite($fh, bin2hex(random_bytes(32)) . "\n");
            fclose($fh);
            @chmod($file, 0600);
        }
    }
    $hex = trim((string) @file_get_contents($file));
    if (!preg_match('/^[0-9a-f]{64}$/', $hex)) throw new RuntimeException('The AI keys secret (' . basename($file) . ' in the data folder) can\'t be created or read: the data folder must be writable.');
    return hex2bin($hex);
}

function ai_encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', ai_secret(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('The key couldn\'t be encrypted.');
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

/** The key, or null when it can't be read (e.g. the database was copied from another server). */
function ai_decrypt(string $stored): ?string
{
    if ($stored === '') return '';
    if (strpos($stored, 'v1:') !== 0) return null;
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    try {
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', ai_secret(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    } catch (Throwable $e) {
        return null;
    }
    return $plain === false ? null : $plain;
}

/** "…abcd": enough to tell keys apart, never enough to use one. */
function ai_key_hint(string $key): string
{
    return $key === '' ? '' : '…' . substr($key, -4);
}

// ---------- the keys ----------

function ai_keys_all(): array
{
    return db()->query('SELECT * FROM chat_ai_keys ORDER BY sort_order, id')->fetchAll();
}

function ai_key_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM chat_ai_keys WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** "2026-12-08", "2026-12" or "total": which count a key's limit is checked against. */
function ai_period_key(string $period): string
{
    return $period === 'month' ? date('Y-m') : ($period === 'total' ? 'total' : date('Y-m-d'));
}

/** Tokens used in the key's current day or month (0 once a new one has started). */
function ai_tokens_in_period(array $k): int
{
    return (string) $k['usage_period'] === ai_period_key((string) $k['limit_period']) ? (int) $k['tokens_period'] : 0;
}

/**
 * Where a key stands: [code, label, tone, explanation]. Codes: off, unreadable, rejected,
 * model, limit, paused, active, untested. Only active and untested keys are used.
 */
function ai_key_state(array $k): array
{
    if (!(int) $k['enabled']) return ['off', 'Off', 'muted', 'Switched off by hand. Turn it on to use it again.'];
    if (ai_decrypt((string) $k['key_enc']) === null) return ['unreadable', 'Key can\'t be read', 'crit', 'This key was saved on another server or with another secret. Edit it and paste the key again.'];
    if ($k['status'] === 'rejected') return ['rejected', 'Key refused', 'crit', 'The provider refused this key. Check it, then press Test.'];
    if ($k['status'] === 'model') return ['model', 'Model problem', 'crit', 'The provider doesn\'t offer this model to this key. Pick another model, then press Test.'];
    $limit = (int) $k['token_limit'];
    if ($limit > 0 && ai_tokens_in_period($k) >= $limit) {
        $back = ['day' => 'tomorrow', 'month' => 'on the 1st of next month', 'total' => 'when you reset the count or raise the limit'][$k['limit_period']] ?? 'tomorrow';
        return ['limit', 'Token limit reached', 'warn', 'Paused by its own limit. Back on by itself ' . $back . '.'];
    }
    $until = $k['cooldown_until'] ? strtotime((string) $k['cooldown_until']) : 0;
    if ($until > time()) {
        $why = ['quota' => 'Out of credit or quota', 'rate' => 'Rate limit', 'busy' => 'Not answering', 'bad' => 'Request refused'][$k['cooldown_reason']] ?? 'Paused';
        return ['paused', $why, 'warn', 'Paused by itself after the provider said so. It is tried again automatically at ' . date('g:i A', $until) . ($until - time() > 86400 ? ' on ' . date('M j', $until) : '') . '.'];
    }
    if ($k['status'] === 'untested') return ['untested', 'Not tested yet', 'info', 'Used like an active key. Press Test to check it now.'];
    return ['active', 'Active', 'good', 'In use.'];
}

/** The keys the chat may use right now, in the order to try them. */
function ai_pool_candidates(): array
{
    $mode = ai_pool_settings()['mode'];
    $keys = array_values(array_filter(ai_keys_all(), fn($k) => in_array(ai_key_state($k)[0], ['active', 'untested'], true)));
    if ($mode === 'share') {
        // The one used longest ago first (never used = first of all), so every key takes its turn.
        usort($keys, fn($a, $b) => [(string) $a['last_used_at'], (int) $a['sort_order'], (int) $a['id']] <=> [(string) $b['last_used_at'], (int) $b['sort_order'], (int) $b['id']]);
    }
    return $keys;
}

function ai_keys_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM chat_ai_keys')->fetchColumn();
}

// ---------- asking ----------

function ai_provider(string $id): array
{
    return AI_PROVIDERS[$id] ?? AI_PROVIDERS['custom'];
}

/** A short name for messages: "Anthropic", "OpenRouter", or the address's host for the others. */
function ai_provider_name(string $id, string $baseUrl = ''): string
{
    if (!empty(ai_provider($id)['needs_url']) && $baseUrl !== '') return (string) (parse_url($baseUrl, PHP_URL_HOST) ?: 'The API');
    return preg_replace('/\s*\(.*\)$/', '', ai_provider($id)['label']);
}

/** The provider's API address for this key, without the trailing slash. */
function ai_base_url(array $k): string
{
    $p = ai_provider((string) $k['provider']);
    return rtrim(!empty($p['needs_url']) ? (string) $k['base_url'] : $p['base'], '/');
}

function ai_auth_headers(array $p, string $key): array
{
    if (($p['type'] ?? '') === 'anthropic') return ["x-api-key: $key", 'anthropic-version: 2023-06-01'];
    if ($key === '') return [];
    return [($p['auth'] ?? '') === 'api-key' ? "api-key: $key" : "Authorization: Bearer $key"];
}

/** One HTTP request: [status, decoded JSON (or []), raw text, Retry-After seconds, network error]. */
function ai_http(string $method, string $url, array $headers, ?array $body = null, int $timeout = 60): array
{
    $retryAfter = 0;
    $ch = curl_handle($url, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
            if (stripos($line, 'retry-after:') === 0) $retryAfter = (int) trim(substr($line, 12));
            return strlen($line);
        },
    ] + ($body !== null ? [CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)] : []));
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $netErr = curl_error($ch);
    curl_close($ch);
    $decoded = json_decode((string) $raw, true);
    if (is_array($decoded) && array_is_list($decoded) && isset($decoded[0]) && is_array($decoded[0])) $decoded = $decoded[0]; // Gemini wraps errors in a list
    return [$raw === false ? 0 : $status, is_array($decoded) ? $decoded : [], (string) $raw, $retryAfter, $netErr];
}

/** The provider's own error message, short. */
function ai_error_text(array $body, string $raw, int $status): string
{
    $err = $body['error']['message'] ?? $body['error'] ?? $body['message'] ?? $body['detail'] ?? '';
    if (is_array($err)) $err = json_encode($err, JSON_UNESCAPED_SLASHES);
    $err = trim((string) $err) !== '' ? (string) $err : "HTTP $status: " . trim(mb_substr(strip_tags($raw), 0, 200));
    return mb_substr(preg_replace('/\s+/', ' ', $err), 0, 400);
}

/**
 * What a failed answer means for the key: [kind, seconds to wait].
 *   rejected  key refused: off until fixed            quota  out of credit: retry in an hour
 *   model     model unknown: off until fixed          rate   per-minute limit: retry after a minute or two
 *   tools     the model can't use the ordering tool   busy   down or overloaded: retry soon
 *   bad       other refused request: retry in 5 minutes
 */
function ai_error_kind(int $status, string $text, int $retryAfter): array
{
    $quota = '/insufficient[_ ]quota|billing|credit|balance|payment|exceeded your current|per[ _-]?day|daily|monthly|plan limit|spend(ing)? limit|out of (tokens|requests)/i';
    if ($status === 0) return ['busy', 60];
    if ($status === 402) return ['quota', 3600];
    if ($status === 429) return preg_match($quota, $text) ? ['quota', 3600] : ['rate', max(30, min(600, $retryAfter ?: 60))];
    if ($status === 401 || $status === 403) return preg_match($quota, $text) ? ['quota', 3600] : ['rejected', 0];
    if ($status === 404) return ['model', 0];
    if ($status === 400 || $status === 422) {
        if (preg_match('/credit balance|billing|insufficient|quota/i', $text)) return ['quota', 3600];
        if (preg_match('/api[ _-]?key|unauthori[sz]ed|authentication/i', $text)) return ['rejected', 0];
        if (preg_match('/tool|function call/i', $text)) return ['tools', 0];
        if (preg_match('/model/i', $text) && preg_match('/not (found|exist|available|supported)|does not exist|invalid|unknown|decommission|deprecated|no access/i', $text)) return ['model', 0];
        return ['bad', 300];
    }
    if ($status >= 500) return ['busy', $status === 529 || $status === 503 ? 30 : 60];
    return ['bad', 300];
}

function ai_fail(int $status, array $body, string $raw, int $retryAfter, string $netErr, string $label): void
{
    if ($status === 0) throw new AiKeyError("Could not reach $label: " . ($netErr ?: 'no answer'), 'busy', 60);
    $text = ai_error_text($body, $raw, $status);
    [$kind, $wait] = ai_error_kind($status, $text, $retryAfter);
    throw new AiKeyError("$label: $text", $kind, $wait);
}

/** The ordering tool (and any later ones): runs a call and returns its result for the AI. */
function ai_run_tool(string $name, $args, array &$cart): array
{
    if ($name === 'add_to_order' && is_array($args) && function_exists('resolve_order')) {
        [$lines, $result] = resolve_order((array) ($args['items'] ?? []));
        $cart = array_merge($cart, $lines);
        return $result;
    }
    return ['error' => 'Unknown tool or unreadable arguments. Ask the guest to repeat the order.'];
}

/** OpenAI-style chat (every provider but Anthropic). Returns [reply, usage]. */
function ai_chat_openai(array $k, string $key, string $system, array $messages, array $tools): array
{
    $p = ai_provider((string) $k['provider']);
    $model = (string) $k['model'];
    if (($p['tools'] ?? true) === false) $tools = [];
    $extra = $p['extra'] ?? [];
    foreach ($p['per_model'] ?? [] as $prefix => $opts) if (strpos($model, $prefix) === 0) $extra += $opts;
    $url = ai_base_url($k) . '/chat/completions';
    $headers = ai_auth_headers($p, $key);
    if ($k['provider'] === 'openrouter') $headers[] = 'X-Title: Alibi Monkey Bar chat';

    $convo = array_merge([['role' => 'system', 'content' => $system]], $messages);
    $usage = ['input_tokens' => 0, 'cache_read' => 0, 'output_tokens' => 0];
    $cart = [];
    for ($round = 1; $round <= 3; $round++) {
        $request = ['model' => $model, 'messages' => $convo, 'temperature' => 0.3] + $extra + ($tools ? ['tools' => $tools, 'tool_choice' => 'auto'] : []);
        [$status, $body, $raw, $retryAfter, $netErr] = ai_http('POST', $url, $headers, $request);
        // A model without tool support: ask again without the ordering tool.
        if ($status >= 400 && $tools && ai_error_kind($status, ai_error_text($body, $raw, $status), 0)[0] === 'tools') {
            $tools = [];
            $round--;
            continue;
        }
        if ($status !== 200) ai_fail($status, $body, $raw, $retryAfter, $netErr, ai_provider_name((string) $k['provider'], (string) $k['base_url']));
        $usage['input_tokens'] += (int) ($body['usage']['prompt_tokens'] ?? 0);
        $usage['cache_read'] += (int) ($body['usage']['prompt_tokens_details']['cached_tokens'] ?? 0);
        $usage['output_tokens'] += (int) ($body['usage']['completion_tokens'] ?? 0);

        $msg = $body['choices'][0]['message'] ?? null;
        if (!is_array($msg)) throw new AiKeyError(ai_provider_name((string) $k['provider'], (string) $k['base_url']) . ' sent an answer that couldn\'t be read.', 'bad', 300);
        $calls = $msg['tool_calls'] ?? [];
        if (!$calls || $round === 3) return [trim((string) ($msg['content'] ?? '')), $usage + ['cart' => $cart]];

        $convo[] = ['role' => 'assistant', 'content' => (string) ($msg['content'] ?? ''), 'tool_calls' => $calls];
        foreach ($calls as $call) {
            $name = (string) ($call['function']['name'] ?? '');
            $result = ai_run_tool($name, json_decode((string) ($call['function']['arguments'] ?? ''), true), $cart);
            $convo[] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '', 'name' => $name, 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
        }
    }
    return ['', $usage + ['cart' => $cart]];
}

/** Anthropic's Messages API, spoken directly. Returns [reply, usage]. */
function ai_chat_anthropic(array $k, string $key, string $system, array $messages, array $tools): array
{
    $p = ai_provider('anthropic');
    $url = ai_base_url($k) . '/messages';
    $headers = ai_auth_headers($p, $key);
    $toolDefs = array_map(fn($t) => [
        'name' => $t['function']['name'], 'description' => $t['function']['description'] ?? '', 'input_schema' => $t['function']['parameters'],
    ], $tools);

    $convo = array_values(array_map(fn($m) => ['role' => $m['role'], 'content' => (string) $m['content']], $messages));
    $usage = ['input_tokens' => 0, 'cache_read' => 0, 'output_tokens' => 0];
    $cart = [];
    for ($round = 1; $round <= 3; $round++) {
        $request = [
            'model'      => (string) $k['model'],
            'max_tokens' => 1024,
            // The long facts block is cached, so follow-up messages cost much less for it.
            'system'     => [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]],
            'messages'   => $convo,
        ] + ($toolDefs ? ['tools' => $toolDefs] : []);
        [$status, $body, $raw, $retryAfter, $netErr] = ai_http('POST', $url, $headers, $request);
        if ($status !== 200) ai_fail($status, $body, $raw, $retryAfter, $netErr, 'Anthropic');
        $u = $body['usage'] ?? [];
        $usage['input_tokens'] += (int) ($u['input_tokens'] ?? 0) + (int) ($u['cache_read_input_tokens'] ?? 0) + (int) ($u['cache_creation_input_tokens'] ?? 0);
        $usage['cache_read'] += (int) ($u['cache_read_input_tokens'] ?? 0);
        $usage['output_tokens'] += (int) ($u['output_tokens'] ?? 0);

        if (($body['stop_reason'] ?? '') === 'refusal') {
            return ["Sorry, I can't help with that one. For anything about the bar, ask away or call us at (954) 565-2526.", $usage + ['cart' => $cart]];
        }
        $content = is_array($body['content'] ?? null) ? $body['content'] : [];
        $text = '';
        $uses = [];
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') $text .= $block['text'];
            if (($block['type'] ?? '') === 'tool_use') $uses[] = $block;
        }
        if (!$uses || $round === 3) return [trim($text), $usage + ['cart' => $cart]];

        $convo[] = ['role' => 'assistant', 'content' => $content];
        $results = [];
        foreach ($uses as $use) {
            $result = ai_run_tool((string) ($use['name'] ?? ''), $use['input'] ?? null, $cart);
            $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) ($use['id'] ?? ''), 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
        }
        $convo[] = ['role' => 'user', 'content' => $results];
    }
    return ['', $usage + ['cart' => $cart]];
}

/** Ask with one key, without recording anything. Returns [reply, usage]; throws AiKeyError. */
function ai_call(array $k, string $system, array $messages, array $tools = []): array
{
    $key = ai_decrypt((string) $k['key_enc']);
    if ($key === null) throw new AiKeyError('This key can\'t be read on this server. Paste it again.', 'rejected', 0);
    if (ai_base_url($k) === '') throw new AiKeyError('This key has no API address.', 'rejected', 0);
    return (ai_provider((string) $k['provider'])['type'] ?? '') === 'anthropic'
        ? ai_chat_anthropic($k, $key, $system, $messages, $tools)
        : ai_chat_openai($k, $key, $system, $messages, $tools);
}

/** Ask with one key from the pool and record the result on it. Returns [reply, usage with provider, model and key]. */
function ai_ask_key(array $k, string $system, array $messages, array $tools = []): array
{
    $id = (int) $k['id'];
    // Marked as used before asking, so chats arriving at the same moment pick other keys.
    db()->prepare('UPDATE chat_ai_keys SET last_used_at = NOW() WHERE id = ?')->execute([$id]);
    try {
        [$reply, $usage] = ai_call($k, $system, $messages, $tools);
    } catch (AiKeyError $e) {
        ai_record_failure($id, $e);
        throw $e;
    }
    ai_record_success($k, (int) $usage['input_tokens'] + (int) $usage['output_tokens']);
    return [$reply, $usage + [
        'provider' => mb_substr((string) $k['provider'], 0, 20),
        'model'    => mb_substr((string) $k['model'], 0, 60),
        'key'      => (string) $k['label'],
    ]];
}

function ai_record_success(array $k, int $tokens): void
{
    $period = ai_period_key((string) $k['limit_period']);
    db()->prepare("UPDATE chat_ai_keys SET
            tokens_period = IF(usage_period = ?, tokens_period + ?, ?), usage_period = ?,
            tokens_total = tokens_total + ?, requests_total = requests_total + 1,
            last_used_at = NOW(), last_ok_at = NOW(), status = 'ok', cooldown_until = NULL, cooldown_reason = ''
        WHERE id = ?")->execute([$period, $tokens, $tokens, $period, $tokens, (int) $k['id']]);
}

function ai_record_failure(int $id, AiKeyError $e): void
{
    $kind = $e->kind;
    $set = 'fails_total = fails_total + 1, last_error = ?, last_error_at = NOW()';
    $args = [mb_substr($e->getMessage(), 0, 500)];
    if (in_array($kind, ['rejected', 'model'], true)) {
        $set .= ", status = ?, cooldown_until = NULL, cooldown_reason = ''";
        $args[] = $kind;
    } elseif ($kind !== 'tools') {
        $set .= ', cooldown_until = ?, cooldown_reason = ?';
        $args[] = date('Y-m-d H:i:s', time() + max(15, $e->wait));
        $args[] = $kind;
    }
    $args[] = $id;
    db()->prepare("UPDATE chat_ai_keys SET $set WHERE id = ?")->execute($args);
}

/** A tiny request to check a key: [ok, message]. Records the result like a real chat. */
function ai_test_key(array $k): array
{
    $start = microtime(true);
    try {
        [$reply] = ai_ask_key($k, 'You are testing an API connection. Reply with the single word OK.', [['role' => 'user', 'content' => 'Say OK.']]);
    } catch (AiKeyError $e) {
        return [false, $e->getMessage()];
    } catch (Throwable $e) {
        return [false, 'The test couldn\'t run: ' . $e->getMessage()];
    }
    return [true, sprintf('It works: the model answered "%s" in %.1f s.', mb_substr(trim($reply) ?: '(empty)', 0, 40), microtime(true) - $start)];
}

/**
 * The models a key can use, from the provider's own list. Returns a sorted list of
 * names; throws AiKeyError when the provider refuses.
 */
function ai_list_models(string $provider, string $key, string $baseUrl): array
{
    $p = ai_provider($provider);
    if (!empty($p['no_list'])) return $p['models'] ?? [];
    $base = rtrim(!empty($p['needs_url']) ? $baseUrl : $p['base'], '/');
    if ($base === '') throw new AiKeyError('Type the API address first.', 'bad', 0);
    $url = $p['models_url'] ?? ($base . '/models' . (($p['type'] ?? '') === 'anthropic' ? '?limit=1000' : ''));
    [$status, $body, $raw, $retryAfter, $netErr] = ai_http('GET', $url, ai_auth_headers($p, $key), null, 25);
    if ($status !== 200) ai_fail($status, $body, $raw, $retryAfter, $netErr, ai_provider_name($provider, $base));
    $rows = $body['data'] ?? $body['models'] ?? (array_is_list($body) ? $body : []);
    $names = [];
    foreach ((array) $rows as $row) {
        $name = is_array($row) ? (string) ($row['id'] ?? $row['name'] ?? '') : (string) $row;
        $name = preg_replace('#^models/#', '', $name);
        // Leave out models that can't chat (pictures, speech, embeddings…).
        if ($name === '' || preg_match('/embed|whisper|tts|dall-e|moderation|rerank|transcri|speech|audio|image-|imagen|veo|sora|guard/i', $name)) continue;
        $names[$name] = true;
    }
    $names = array_keys($names);
    natcasesort($names);
    return array_slice(array_values($names), 0, 1000);
}
