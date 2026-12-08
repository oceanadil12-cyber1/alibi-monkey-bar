/* AI keys (admin/inc/pages/ai-keys.php): the add / edit form.
   - The provider picks the "get a key" link, shows the API address field when the
     provider needs one, and suggests models.
   - "Load models" asks the server, which asks the provider, which models the key can use.
   - "Show" shows the key while typing it. */
(function () {
  'use strict';
  const form = document.querySelector('[data-ai-form]');
  if (!form) return;
  const provider = form.querySelector('[data-ai-provider]');
  const link = form.querySelector('[data-ai-keys-link]');
  const urlRow = form.querySelector('[data-ai-url-row]');
  const url = form.querySelector('[data-ai-url]');
  const key = form.querySelector('[data-ai-key]');
  const model = form.querySelector('[data-ai-model]');
  const list = document.getElementById('ai-model-list');
  const pick = form.querySelector('[data-ai-model-select]');
  const loadBtn = form.querySelector('[data-ai-load]');
  const status = form.querySelector('[data-ai-load-status]');
  const showBtn = form.querySelector('[data-ai-show]');
  const outer = form.closest('form');
  const startProvider = provider.value;

  const fill = (names) => {
    list.textContent = '';
    names.forEach((n) => { const o = document.createElement('option'); o.value = n; list.appendChild(o); });
  };

  const onProvider = (first) => {
    const o = provider.selectedOptions[0];
    const keys = o.dataset.keys || '';
    link.hidden = keys === '';
    if (keys) link.href = keys;
    const needsUrl = o.dataset.needsUrl === '1';
    urlRow.hidden = !needsUrl;
    if (needsUrl && o.dataset.urlHint) url.placeholder = o.dataset.urlHint;
    let suggested = [];
    try { suggested = JSON.parse(o.dataset.models || '[]'); } catch (e) { /* none */ }
    fill(suggested);
    pick.hidden = true;
    pick.textContent = '';
    if (!first) {
      // A model from another provider would only be refused.
      model.value = suggested[0] || '';
      status.textContent = '"Load models" asks the provider which models this key can use.';
    }
    if (o.dataset.keyOptional === '1') key.placeholder = key.placeholder.replace('Paste the key', 'Paste the key (if the service needs one)');
  };
  provider.addEventListener('change', () => onProvider(false));
  onProvider(true);

  showBtn.addEventListener('click', () => {
    const hidden = key.type === 'password';
    key.type = hidden ? 'text' : 'password';
    showBtn.textContent = hidden ? 'Hide' : 'Show';
  });

  pick.addEventListener('change', () => { if (pick.value) model.value = pick.value; });

  loadBtn.addEventListener('click', async () => {
    const body = new FormData();
    body.append('csrf', outer.querySelector('[name=csrf]').value);
    body.append('provider', provider.value);
    body.append('api_key', key.value.trim());
    body.append('base_url', url.value.trim());
    // Editing with the key left blank: the server uses the saved one (same provider only).
    if (provider.value === startProvider) body.append('id', outer.querySelector('[name=id]').value);
    loadBtn.disabled = true;
    status.textContent = 'Asking the provider…';
    try {
      const res = await fetch(form.dataset.modelsUrl, { method: 'POST', body, credentials: 'same-origin' });
      const data = await res.json().catch(() => ({ ok: false, error: 'The server sent an answer that couldn\'t be read.' }));
      if (!data.ok) { status.textContent = data.error || 'The list couldn\'t be loaded.'; return; }
      const names = data.models || [];
      fill(names);
      pick.textContent = '';
      const first = document.createElement('option');
      first.value = '';
      first.textContent = names.length ? 'Pick a model (' + names.length + ')' : 'No models listed';
      pick.appendChild(first);
      names.forEach((n) => {
        const o = document.createElement('option');
        o.value = n;
        o.textContent = n;
        if (n === model.value) o.selected = true;
        pick.appendChild(o);
      });
      pick.hidden = names.length === 0;
      status.textContent = !data.listed
        ? 'This provider doesn\'t list its models: type the model\'s name from its website.'
        : names.length ? 'The key works. ' + names.length + ' models it can use: pick one, or type a name.' : 'The key works, but the provider listed no chat models.';
      if (!model.value && names.length) { model.value = names[0]; pick.value = names[0]; }
    } catch (e) {
      status.textContent = 'The server couldn\'t be reached. Check the connection and try again.';
    } finally {
      loadBtn.disabled = false;
    }
  });
})();
