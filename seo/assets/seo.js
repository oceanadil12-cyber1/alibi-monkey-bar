/* SEO & Marketing panel: the editor's live parts. No libraries.
   Length counters, Google and social previews, repeating rows (FAQs, sections,
   redirects), image upload and picker, "Insert link", heading outline, slug from title,
   and a warning before leaving a form with unsaved changes. */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const body = document.body;
  const csrf = body.dataset.csrf || '';
  const base = body.dataset.base || './';
  const site = body.dataset.site || '/';
  const api = (what) => base + '?api=' + what;
  const imgSrc = (v) => (!v ? '' : /^https?:\/\//i.test(v) ? v : site + v.replace(/^\/+/, ''));

  const toast = (msg) => {
    const box = $('#toasts');
    if (!box) return;
    const t = document.createElement('div');
    t.className = 'toast';
    t.textContent = msg;
    box.append(t);
    setTimeout(() => t.remove(), 6000);
  };

  // ----- Length counters: "52 characters · good" -----
  const lenUpdate = (input) => {
    const out = $('[data-len-for="' + input.id + '"]');
    if (!out) return;
    const [min, max] = (input.dataset.len || '0,0').split(',').map(Number);
    // A page's blank title/description keeps the page's own (the placeholder): measure that one.
    const own = !input.value.trim() && input.dataset.lenOwn !== undefined ? input.placeholder.trim() : '';
    const n = (own || input.value.trim()).length;
    const ph = own ? " (the page's own, used while this is blank)" : '';
    let state = 'good';
    let word = 'good length';
    if (!n) { state = 'empty'; word = 'aim for ' + min + '–' + max; }
    else if (n < min) { state = 'short'; word = 'short, aim for ' + min + '–' + max; }
    else if (n > max) { state = 'long'; word = 'too long, Google cuts it at about ' + max; }
    out.className = 'len ' + state;
    out.textContent = n + ' characters · ' + word + ph;
  };
  $$('[data-len]').forEach((el) => { el.addEventListener('input', () => lenUpdate(el)); lenUpdate(el); });

  // ----- Google preview -----
  $$('[data-serp]').forEach((box) => {
    const t = $(box.dataset.titleFrom);
    const d = $(box.dataset.descFrom);
    const out = () => {
      $('[data-serp-title]', box).textContent = (t && t.value.trim()) || box.dataset.titleFallback;
      $('[data-serp-desc]', box).textContent = (d && d.value.trim()) || box.dataset.descFallback;
    };
    [t, d].forEach((el) => el && el.addEventListener('input', out));
  });

  // ----- Social card preview -----
  $$('[data-og]').forEach((box) => {
    const t = $(box.dataset.titleFrom);
    const d = $(box.dataset.descFrom);
    const i = $(box.dataset.imageFrom);
    const out = () => {
      $('[data-og-title]', box).textContent = (t && t.value.trim()) || box.dataset.titleFallback;
      $('[data-og-desc]', box).textContent = (d && d.value.trim()) || box.dataset.descFallback;
      const src = (i && i.value.trim()) ? imgSrc(i.value.trim()) : box.dataset.imageFallback;
      const holder = $('[data-og-img]', box);
      holder.innerHTML = '';
      if (src) { const img = new Image(); img.src = src; img.alt = ''; holder.append(img); }
    };
    [t, d, i].forEach((el) => el && ['input', 'change'].forEach((ev) => el.addEventListener(ev, out)));
  });

  // ----- Slug from the title (until the slug is typed by hand) -----
  $$('[data-slug-from]').forEach((slug) => {
    const src = $(slug.dataset.slugFrom);
    const show = () => $$('[data-slug-show]').forEach((s) => { s.textContent = slug.value; });
    const make = (s) => s.toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80).replace(/-+$/, '');
    if (src) src.addEventListener('input', () => { if (slug.dataset.auto === '1') { slug.value = make(src.value); show(); } });
    slug.addEventListener('input', () => { slug.dataset.auto = slug.value ? '0' : '1'; show(); });
  });
  $$('input[name="slug"]:not([data-slug-from])').forEach((slug) => slug.addEventListener('input', () => $$('[data-slug-show]').forEach((s) => { s.textContent = slug.value; })));

  // ----- Repeating rows: add, remove, move; field names renumbered (faq[0][q], blocks[3][text]...) -----
  const renumber = (rep) => {
    const name = rep.dataset.repeater;
    const re = new RegExp('^' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\[\\d+\\]');
    $$(':scope > [data-rows] > [data-row]', rep).forEach((row, i) => {
      $$('[name]', row).forEach((el) => { el.name = el.name.replace(re, name + '[' + i + ']'); });
    });
  };
  const wire = (scope) => {
    $$('[data-image-field]', scope).forEach(wireImage);
    $$('textarea.code', scope).forEach(wireTab);
  };
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-rep-add], [data-block-add], [data-rep-remove], [data-rep-up], [data-rep-down]');
    if (!btn) return;
    const rep = btn.closest('[data-repeater]');
    if (!rep) return;
    const rows = $(':scope > [data-rows]', rep);
    if (btn.matches('[data-rep-add], [data-block-add]')) {
      const tpl = btn.dataset.blockAdd ? $(':scope > template[data-block-tpl="' + btn.dataset.blockAdd + '"]', rep) : $(':scope > template', rep);
      if (!tpl) return;
      if (rows.children.length >= (+rep.dataset.max || 200)) { toast('That\'s the most rows allowed here.'); return; }
      const node = tpl.content.firstElementChild.cloneNode(true);
      rows.append(node);
      renumber(rep);
      wire(node);
      node.classList.add('flash-new');
      const first = $('input:not([type=hidden]), textarea, select', node);
      if (first) first.focus();
      dirty = true;
      return;
    }
    const row = btn.closest('[data-row]');
    if (!row) return;
    if (btn.matches('[data-rep-remove]')) {
      const filled = $$('input:not([type=hidden]), textarea', row).some((el) => el.value.trim() && el.type !== 'checkbox');
      if (filled && !confirm('Remove this row?')) return;
      row.remove();
    } else if (btn.matches('[data-rep-up]') && row.previousElementSibling) {
      row.parentNode.insertBefore(row, row.previousElementSibling);
    } else if (btn.matches('[data-rep-down]') && row.nextElementSibling) {
      row.parentNode.insertBefore(row.nextElementSibling, row);
    }
    renumber(rep);
    dirty = true;
  });
  $$('[data-repeater]').forEach(renumber);

  // ----- Images: upload, pick from the library, clear -----
  const upload = (file) => {
    const fd = new FormData();
    fd.append('image', file);
    fd.append('csrf', csrf);
    return fetch(api('upload'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((r) => r.json().catch(() => ({ ok: false, error: 'The server answered strangely (' + r.status + ').' })))
      .then((j) => { if (!j.ok) throw new Error(j.error || 'Upload failed.'); return j; });
  };
  let mediaCache = null;
  const dialog = $('#seo-media');
  let pickFor = null;
  const renderMedia = (q = '') => {
    const grid = $('[data-media-grid]', dialog);
    grid.innerHTML = '';
    const list = (mediaCache || []).filter((m) => !q || m.url.toLowerCase().includes(q.toLowerCase()));
    if (!list.length) { grid.innerHTML = '<p class="muted">No images found.</p>'; return; }
    list.forEach((m) => {
      const b = document.createElement('button');
      b.type = 'button';
      const img = new Image();
      img.loading = 'lazy';
      img.src = m.src;
      img.alt = '';
      const label = document.createElement('span');
      label.textContent = m.name;
      const group = document.createElement('span');
      group.className = 'muted';
      group.textContent = m.group;
      b.append(img, label, group);
      b.addEventListener('click', () => { if (pickFor) pickFor(m.url); dialog.close(); });
      grid.append(b);
    });
  };
  const openMedia = (cb) => {
    if (!dialog) return;
    pickFor = cb;
    dialog.showModal();
    const s = $('[data-media-search]', dialog);
    s.value = '';
    if (mediaCache) { renderMedia(); return; }
    fetch(api('media'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((r) => r.json()).then((j) => { mediaCache = j.images || []; renderMedia(); })
      .catch(() => { $('[data-media-grid]', dialog).innerHTML = '<p class="muted">The images couldn\'t be loaded.</p>'; });
  };
  if (dialog) {
    $('[data-media-close]', dialog).addEventListener('click', () => dialog.close());
    $('[data-media-search]', dialog).addEventListener('input', (e) => renderMedia(e.target.value));
    $('[data-media-upload]', dialog).addEventListener('change', (e) => {
      const f = e.target.files[0];
      if (!f) return;
      upload(f).then((j) => { mediaCache = null; if (pickFor) pickFor(j.url); dialog.close(); toast('Image uploaded.'); })
        .catch((err) => toast(err.message));
      e.target.value = '';
    });
    dialog.addEventListener('click', (e) => { if (e.target === dialog) dialog.close(); });
  }
  function wireImage(field) {
    if (field.dataset.wired) return;
    field.dataset.wired = '1';
    const input = $('[data-image-input]', field);
    const thumb = $('[data-image-thumb]', field);
    const set = (v) => {
      input.value = v;
      thumb.innerHTML = '';
      if (v) { const img = new Image(); img.src = imgSrc(v); img.alt = ''; thumb.append(img); }
      input.dispatchEvent(new Event('change', { bubbles: true }));
      dirty = true;
    };
    input.addEventListener('change', () => {
      thumb.innerHTML = '';
      if (input.value.trim()) { const img = new Image(); img.src = imgSrc(input.value.trim()); img.alt = ''; thumb.append(img); }
    });
    $('[data-image-choose]', field).addEventListener('click', () => openMedia(set));
    $('[data-image-clear]', field).addEventListener('click', () => set(''));
    $('[data-image-upload]', field).addEventListener('change', (e) => {
      const f = e.target.files[0];
      if (!f) return;
      field.classList.add('busy');
      upload(f).then((j) => { set(j.url); mediaCache = null; toast('Image uploaded.'); })
        .catch((err) => toast(err.message))
        .finally(() => field.classList.remove('busy'));
      e.target.value = '';
    });
  }

  // Images page: upload many, then reload.
  $$('[data-upload-page]').forEach((input) => input.addEventListener('change', async () => {
    const files = [...input.files];
    let ok = 0;
    for (const f of files) {
      try { await upload(f); ok++; } catch (err) { toast(f.name + ': ' + err.message); }
    }
    if (ok) { toast(ok + ' uploaded.'); setTimeout(() => location.reload(), 600); }
    input.value = '';
  }));
  $$('[data-tile-search]').forEach((s) => s.addEventListener('input', () => {
    const q = s.value.toLowerCase();
    $$('[data-tiles] .seo-tile').forEach((t) => { t.hidden = q && !t.textContent.toLowerCase().includes(q); });
  }));
  document.addEventListener('click', (e) => {
    const c = e.target.closest('[data-copy]');
    if (!c) return;
    navigator.clipboard.writeText(c.dataset.copy).then(() => toast('Copied: ' + c.dataset.copy), () => toast(c.dataset.copy));
  });

  // ----- Insert link: into the text box that had the cursor last -----
  let lastText = null;
  document.addEventListener('focusin', (e) => { if (e.target.matches('textarea[data-md], textarea[name*="[text]"], textarea[name="intro"]')) lastText = e.target; });
  $$('[data-link-pick]').forEach((sel) => {
    fetch(api('links'), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((r) => r.json()).then((j) => {
      const groups = {};
      (j.links || []).forEach((l) => {
        if (!groups[l.group]) { groups[l.group] = document.createElement('optgroup'); groups[l.group].label = l.group; sel.append(groups[l.group]); }
        const o = document.createElement('option');
        o.value = l.path;
        o.textContent = l.label;
        groups[l.group].append(o);
      });
    }).catch(() => {});
    sel.addEventListener('change', () => {
      const path = sel.value;
      if (!path) return;
      const label = sel.options[sel.selectedIndex].textContent;
      sel.value = '';
      if (!lastText) { toast('Click in a text box first, then pick the page.'); return; }
      const ta = lastText;
      const [s, e] = [ta.selectionStart, ta.selectionEnd];
      const chosen = ta.value.slice(s, e) || label;
      const md = '[' + chosen + '](' + path + ')';
      ta.value = ta.value.slice(0, s) + md + ta.value.slice(e);
      ta.focus();
      ta.setSelectionRange(s + md.length, s + md.length);
      dirty = true;
    });
  });

  // ----- Headings: changed rows highlighted, indent follows the level, outline checked -----
  const hList = $('[data-h-list]');
  if (hList) {
    const check = $('[data-h-check]');
    const update = () => {
      const levels = [];
      $$('[data-h-row]', hList).forEach((row) => {
        const sel = $('[data-h-level]', row);
        const inp = $('input[type=text]', row);
        const lv = +sel.value;
        levels.push([lv, inp.value.trim()]);
        row.className = 'hrow lv' + lv + ((lv !== +sel.dataset.orig || inp.value.trim() !== inp.dataset.orig) ? ' changed' : '');
      });
      const h1 = levels.filter((l) => l[0] === 1).length;
      const msgs = [];
      if (!h1) msgs.push(['crit', 'No H1 heading. Each page needs exactly one H1.']);
      if (h1 > 1) msgs.push(['warn', h1 + ' H1 headings. Keep one H1 and make the others H2.']);
      let prev = 0;
      let jumps = 0;
      levels.forEach(([lv]) => { if (prev && lv > prev + 1) jumps++; prev = lv; });
      if (jumps) msgs.push(['info', 'Heading levels skip a step ' + jumps + ' time' + (jumps > 1 ? 's' : '') + ' (e.g. H2 straight to H4).']);
      check.innerHTML = '';
      if (!msgs.length) { check.innerHTML = '<p class="seo-ok">✓ <span>Heading structure looks good.</span></p>'; return; }
      const ul = document.createElement('ul');
      ul.className = 'seo-issues';
      msgs.forEach(([tone, m]) => { const li = document.createElement('li'); li.className = 'tone-' + tone; const sp = document.createElement('span'); sp.textContent = m; li.append('● ', sp); ul.append(li); });
      check.append(ul);
    };
    hList.addEventListener('input', update);
    hList.addEventListener('change', update);
    hList.addEventListener('click', (e) => {
      const b = e.target.closest('[data-h-reset]');
      if (!b) return;
      const row = b.closest('[data-h-row]');
      const sel = $('[data-h-level]', row);
      const inp = $('input[type=text]', row);
      sel.value = sel.dataset.orig;
      inp.value = inp.dataset.orig;
      update();
      dirty = true;
    });
    update();
  }

  // ----- Custom code: page list only matters for "only" / "except"; Tab key indents -----
  const scopeSync = () => {
    const t = $('[data-targets]');
    const on = $('input[data-scope]:checked');
    if (t && on) t.classList.toggle('off', on.value === 'all');
  };
  $$('input[data-scope]').forEach((r) => r.addEventListener('change', scopeSync));
  scopeSync();
  function wireTab(ta) {
    if (ta.dataset.tabWired || ta.readOnly) return;
    ta.dataset.tabWired = '1';
    ta.addEventListener('keydown', (e) => {
      if (e.key !== 'Tab' || e.shiftKey || e.ctrlKey || e.altKey) return;
      e.preventDefault();
      const [s, en] = [ta.selectionStart, ta.selectionEnd];
      ta.value = ta.value.slice(0, s) + '  ' + ta.value.slice(en);
      ta.setSelectionRange(s + 2, s + 2);
    });
  }
  wire(document);

  // ----- Unsaved changes: ask before leaving -----
  let dirty = false;
  const form = $('form.seo-form');
  if (form) {
    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('change', () => { dirty = true; });
    form.addEventListener('submit', (e) => {
      const btn = e.submitter;
      if (btn && btn.hasAttribute('data-no-dirty')) return; // the preview opens in a new tab: the form stays unsaved
      dirty = false;
    });
    window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  }
})();
