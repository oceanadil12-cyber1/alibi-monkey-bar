# AI keys (Admin → AI keys)

The chat assistant answers guests with an AI from a provider such as Groq, OpenAI or
Anthropic, and every provider needs an **API key**. Free keys have small daily limits
and paid keys run out of credit, so this page holds **several keys at once** (up to
20). The chat shares them or uses them in order, and when one key runs out, is busy or
is refused, the next one answers. Guests never see the switch.

Address: **`/admin/?page=ai-keys`** (sidebar: Chat assistant → AI keys). Only the
owner, **Admin** and **Software Team** accounts can open it; Staff don't see it.

---

## Adding a key

1. Pick the **Provider**. "Get a key from this provider" opens the page where you
   create one.
2. Paste the **API key**. It is stored encrypted; after saving, the list shows only its
   last four characters (for example `…a1b2`).
3. Press **Load models**. The provider answers with the models this key may use; pick
   one (or type a model's name).
4. Optional: **Turn off by itself after** a number of tokens per day, per month or in
   total (see below).
5. Keep **Test the key after saving** ticked and press **Add key**. One tiny request
   checks it, and the message at the top says whether it works.

One key with one model is enough for the chat to work. Add more for safety: two free
keys from different providers already cover each other's limits.

### Providers

OpenAI (ChatGPT), Anthropic (Claude), Google Gemini, Groq, Mistral, DeepSeek, xAI
(Grok), OpenRouter (hundreds of models with one key), Together AI, Fireworks AI,
Cerebras, SambaNova, Perplexity, Cohere, Hugging Face, NVIDIA NIM, Moonshot AI (Kimi),
Alibaba Cloud (Qwen), Azure OpenAI, and **Other**: any service with an
OpenAI-compatible API (type its address, ending in `/v1`).

The model list always comes from the provider itself, so new models appear without
changing the website. Perplexity doesn't publish a list: type the model's name.

---

## How the keys are shared

Set at the top of the page under **How the keys are used**:

| Setting | What happens |
| --- | --- |
| **Take turns** (default) | Each chat goes to the key used longest ago, so the load and the free limits are spread over every key. |
| **In order** | The first key answers until it can't; then the next one. Use **Up** / **Down** to set the order (for example free keys first, a paid key last). |

Either way, if the chosen key fails the same chat is asked again with the next key.

**Backup:** "When no key here can answer, use the keys in config.php as a backup"
(on by default). With no keys on this page at all, the chat uses `api/config.php`
exactly as before.

---

## On, off, and turning off by itself

Each key has a status in the list:

| Status | Meaning | Comes back |
| --- | --- | --- |
| **Active** | In use | — |
| **Not tested yet** | New or changed; used like an active key | After its first answer |
| **Off** | Switched off by hand (**Turn off**) | When you press **Turn on** |
| **Token limit reached** | Its own limit (below) was reached | By itself, the next day or month; or **Reset** |
| **Out of credit or quota** | The provider said the key's credit or daily quota is used up | Tried again by itself every hour |
| **Rate limit** | Too many requests in a minute | By itself after a minute or two |
| **Not answering** | The provider was down or overloaded | By itself after 30–60 seconds |
| **Key refused** | The provider rejected the key (wrong, deleted or revoked) | Fix it (**Edit**, paste the key again), then **Test** |
| **Model problem** | The provider doesn't offer that model to this key | Pick another model in **Edit**, then **Test** |
| **Key can't be read** | The key was saved on another server (see below) | **Edit** and paste the key again |

**Token limit.** "Turn off by itself after N tokens per day / per month / in total"
stops a key before it costs too much or hits the provider's own limit. One chat
answer uses roughly 4,000 to 9,000 tokens. The **Tokens** column shows the count with
a bar. The count for a day or month starts again by itself; **Reset** clears it now.
A limit "in total" stays reached until you reset it or raise the limit.

**Test** sends one tiny request at any time and shows the answer or the provider's
error. **Edit** changes anything; leave the key blank to keep the saved one.
**Delete** removes the key at once.

Every add, change, test, switch, reset and delete is in the **Activity log** (with the
key's last four characters only, never the key).

---

## For developers

- **Code.** `api/ai-keys.php` (private: blocked by `api/.htaccess` and `.router.php`):
  providers (`AI_PROVIDERS`), encryption, the pool, the requests and error handling.
  The page is `admin/inc/pages/ai-keys.php` with `admin/assets/ai-keys.js`.
- **Chat.** `ask_ai()` in `api/chat.php` asks `ai_pool_candidates()` and tries each key
  with `ai_ask_key()`, then the config.php providers when allowed. The usage saved
  with each chat message names the provider and model that answered.
- **Requests.** Every provider but Anthropic uses the OpenAI-style
  `/chat/completions` API (with the `add_to_order` tool; asked again without it if a
  model refuses tools). Anthropic's Messages API is called directly (no SDK, prompt
  caching on, the same ordering tool). Model lists come from each provider's
  `/models`.
- **Errors → status.** 401/403 → key refused; 404 or "model not found" → model problem;
  402 or a 429 about quota, billing or credit → paused one hour; other 429 →
  paused for its `Retry-After` (30 s–10 min); 5xx or no answer → paused 30–60 s.
- **Table** `chat_ai_keys` (created from `api/setup.sql` automatically). Pool settings
  are in the `settings` table (`ai_pool`).
- **Encryption.** AES-256-GCM. The secret is `ai_keys_secret` in `api/config.php` if
  set, else a random one created in `api/data/.ai-keys-secret`. Keys saved on one
  server can't be read on another (or after that file is lost): paste them again
  there. Back the file up with `api/data/`.
- **Deploying.** Upload as usual (`make-upload-package.ps1` includes everything). Add
  the keys in the live admin; keys added on this computer stay on this computer.
