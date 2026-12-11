/* Carzenx Business Suite - client behaviour (vanilla JS, CSP-safe: no inline scripts, no eval). */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const meta = (n) => document.querySelector(`meta[name="${n}"]`)?.content || '';
  const CSRF = meta('csrf-token');
  const BASE = meta('base-url');
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const icons = (root) => { if (window.lucide) window.lucide.createIcons({ attrs: { 'stroke-width': 1.9 }, root: root || document }); };
  const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

  /* ---------------- HTTP ---------------- */
  async function request(url, opts = {}) {
    const headers = { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', 'X-CSRF-Token': CSRF, ...(opts.headers || {}) };
    let body = opts.body;
    if (body && !(body instanceof FormData) && typeof body === 'object') { body = JSON.stringify(body); headers['Content-Type'] = 'application/json'; }
    const res = await fetch(url, { method: opts.method || 'GET', headers, body, credentials: 'same-origin' });
    let data = null;
    const ct = res.headers.get('content-type') || '';
    if (ct.includes('application/json')) data = await res.json(); else data = { ok: res.ok, html: await res.text() };
    if (res.status === 401) { toast(data?.error || 'Session expired. Redirecting to sign in…', 'error'); setTimeout(() => (location.href = BASE + '/login'), 1200); }
    return { status: res.status, ok: res.ok && data?.ok !== false, data };
  }
  window.CZX = { request, toast, confirmDialog, openSlideover, icons };

  /* ---------------- Toasts ---------------- */
  function toast(message, type = 'success', timeout = 4500) {
    const wrap = $('#toasts');
    if (!wrap || !message) return;
    const tone = { success: ['text-emerald-600', 'circle-check', 'border-emerald-200'], error: ['text-red-600', 'circle-alert', 'border-red-200'], info: ['text-brand-600', 'info', 'border-brand-200'] }[type] || ['text-brand-600', 'info', 'border-ink-200'];
    const el = document.createElement('div');
    el.className = `toast ${tone[2]}`;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.innerHTML = `<i data-lucide="${tone[1]}" class="mt-0.5 h-5 w-5 shrink-0 ${tone[0]}"></i><div class="flex-1 text-ink-800 dark:text-ink-100">${esc(message)}</div><button class="text-ink-400 hover:text-ink-700" aria-label="Dismiss">&times;</button>`;
    el.querySelector('button').onclick = () => el.remove();
    wrap.appendChild(el);
    icons(el);
    if (timeout) setTimeout(() => { el.style.transition = 'opacity .3s'; el.style.opacity = '0'; setTimeout(() => el.remove(), 300); }, timeout);
  }

  /* ---------------- Confirm dialog ---------------- */
  function confirmDialog({ title = 'Are you sure?', text = '', ok = 'Confirm', danger = false, input = null, inputRequired = false }) {
    return new Promise((resolve) => {
      const m = $('#confirm-modal');
      if (!m) return resolve(window.confirm(text || title) ? '' : null);
      $('#confirm-title', m).textContent = title;
      $('#confirm-text', m).textContent = text;
      const okBtn = $('#confirm-ok', m);
      okBtn.textContent = ok;
      okBtn.className = danger ? 'btn-danger' : 'btn-primary';
      const wrap = $('#confirm-input-wrap', m), inp = $('#confirm-input', m);
      wrap.classList.toggle('hidden', !input);
      inp.value = '';
      if (input) $('#confirm-input-label', m).textContent = input;
      m.classList.remove('hidden'); m.classList.add('flex');
      (input ? inp : okBtn).focus();
      const close = (val) => { m.classList.add('hidden'); m.classList.remove('flex'); okBtn.onclick = null; $$('[data-confirm-cancel]', m).forEach((b) => (b.onclick = null)); document.removeEventListener('keydown', onKey); resolve(val); };
      const onKey = (e) => { if (e.key === 'Escape') close(null); };
      document.addEventListener('keydown', onKey);
      okBtn.onclick = () => {
        if (input && inputRequired && !inp.value.trim()) { inp.classList.add('is-invalid'); inp.focus(); return; }
        inp.classList.remove('is-invalid');
        close(input ? inp.value.trim() : '');
      };
      $$('[data-confirm-cancel]', m).forEach((b) => (b.onclick = () => close(null)));
    });
  }

  /* ---------------- Forms ---------------- */
  function clearErrors(form) {
    $$('.is-invalid', form).forEach((el) => el.classList.remove('is-invalid'));
    $$('[data-error-for]', form).forEach((el) => { el.textContent = ''; el.classList.add('hidden'); });
  }
  function showErrors(form, errors) {
    let first = null;
    Object.entries(errors || {}).forEach(([field, msg]) => {
      const input = form.querySelector(`[name="${CSS.escape(field)}"], [name="${CSS.escape(field)}[]"]`);
      if (input) { input.classList.add('is-invalid'); first = first || input; }
      let holder = form.querySelector(`[data-error-for="${CSS.escape(field)}"]`);
      if (!holder && input) { holder = document.createElement('p'); holder.className = 'field-error'; holder.dataset.errorFor = field; input.insertAdjacentElement('afterend', holder); }
      if (holder) { holder.textContent = msg; holder.classList.remove('hidden'); }
    });
    if (first) first.focus({ preventScroll: false });
  }
  function setBusy(form, busy) {
    $$('button[type="submit"], button:not([type])', form).forEach((b) => {
      if (busy) { b.dataset.label = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-current border-r-transparent"></span>' + (b.textContent.trim() ? ' Working…' : ''); }
      else if (b.dataset.label) { b.disabled = false; b.innerHTML = b.dataset.label; icons(b); }
    });
  }

  async function confirmIfNeeded(el, form) {
    if (!el.dataset.confirm) return true;
    const reasonField = el.dataset.confirmInput;
    const val = await confirmDialog({ title: el.dataset.confirmTitle || 'Please confirm', text: el.dataset.confirm, ok: el.dataset.confirmOk || 'Confirm', danger: el.dataset.confirmDanger !== undefined, input: reasonField ? (el.dataset.confirmInputLabel || 'Reason') : null, inputRequired: el.dataset.confirmRequired !== undefined });
    if (val === null) return false;
    if (reasonField && form) {
      let h = form.querySelector(`input[type=hidden][name="${CSS.escape(reasonField)}"]`);
      if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = reasonField; form.appendChild(h); }
      h.value = val;
    }
    return true;
  }

  document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.dataset.confirmed === '1') { form.dataset.confirmed = ''; return; }
    const needsConfirm = !!form.dataset.confirm;
    const ajax = form.hasAttribute('data-ajax') || !!form.closest('#slideover');
    if (!needsConfirm && !ajax) { setBusy(form, true); return; }
    e.preventDefault();
    if (!(await confirmIfNeeded(form, form))) return;
    if (!ajax) { form.dataset.confirmed = '1'; setBusy(form, true); form.submit(); return; }
    clearErrors(form);
    setBusy(form, true);
    try {
      const fd = new FormData(form);
      if (e.submitter?.name) fd.append(e.submitter.name, e.submitter.value);
      const { status, ok, data } = await request(form.action, { method: (form.method || 'POST').toUpperCase(), body: fd });
      if (ok) {
        toast(data.message || 'Saved.', 'success');
        if (form.dataset.onSuccess === 'reload' || (!data.redirect && form.closest('#slideover'))) { setTimeout(() => location.reload(), 350); }
        else if (data.redirect) setTimeout(() => (location.href = data.redirect), 350);
        else if (form.dataset.onSuccess === 'remove') form.closest('[data-removable]')?.remove();
        else if (form.dataset.onSuccess === 'reset') form.reset();
        form.dispatchEvent(new CustomEvent('czx:success', { detail: data, bubbles: true }));
      } else {
        if (status === 422) showErrors(form, data.errors);
        const dw = form.parentElement?.querySelector('#dup-warning') || $('#dup-warning');
        if (dw && data?.duplicates?.length) {
          dw.classList.remove('hidden');
          dw.innerHTML = '<strong>Possible duplicate.</strong> Existing records with this mobile:<ul class="my-2 list-disc pl-5">' + data.duplicates.map((d) => `<li><a class="link" target="_blank" href="${esc(BASE + '/leads/' + d.id)}">${esc(d.lead_code)} · ${esc(d.name)} (${esc(d.stage)})</a></li>`).join('') + '</ul>'
            + '<label class="flex items-center gap-2 font-medium"><input type="checkbox" class="checkbox" name="confirm_duplicate" value="1"> Create anyway (recorded in the audit log)</label>';
        }
        toast(data?.error || 'Something went wrong. Please try again.', 'error');
      }
    } catch (err) {
      toast('Network error. Check your connection and try again.', 'error');
    } finally { setBusy(form, false); }
  });

  // Buttons / links that need confirmation (outside of a confirm form)
  document.addEventListener('click', async (e) => {
    const el = e.target.closest('a[data-confirm], button[data-confirm]:not([type="submit"])');
    if (!el) return;
    e.preventDefault();
    if (!(await confirmIfNeeded(el, null))) return;
    if (el.tagName === 'A') location.href = el.href;
  });

  // Submit buttons with data-confirm inside a normal form
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('button[type="submit"][data-confirm]');
    if (!b) return;
    const form = b.form;
    if (!form || form.dataset.confirmed === '1') return;
    e.preventDefault();
    if (!(await confirmIfNeeded(b, form))) return;
    if (b.name) { const h = document.createElement('input'); h.type = 'hidden'; h.name = b.name; h.value = b.value; form.appendChild(h); }
    if (form.hasAttribute('data-ajax')) form.requestSubmit(); else { form.dataset.confirmed = '1'; form.submit(); }
  });

  /* ---------------- Dropdowns, drawer, tabs ---------------- */
  document.addEventListener('click', (e) => {
    const t = e.target.closest('[data-dropdown-toggle]');
    $$('[data-dropdown-menu]').forEach((m) => { if (!t || !t.closest('[data-dropdown]').contains(m)) m.classList.add('hidden'); });
    if (t) {
      const menu = $('[data-dropdown-menu]', t.closest('[data-dropdown]'));
      menu.classList.toggle('hidden');
      t.setAttribute('aria-expanded', String(!menu.classList.contains('hidden')));
      if (!menu.classList.contains('hidden')) t.closest('[data-dropdown]').dispatchEvent(new CustomEvent('czx:open'));
    }
    if (e.target.closest('[data-drawer-open]')) toggleDrawer(true);
    if (e.target.closest('[data-drawer-close]')) toggleDrawer(false);
    const tab = e.target.closest('[data-tab]');
    if (tab) {
      e.preventDefault();
      const group = tab.closest('[data-tabs]');
      $$('[data-tab]', group).forEach((x) => x.classList.toggle('active', x === tab));
      $$('[data-tab-panel]', group.parentElement).forEach((p) => p.classList.toggle('hidden', p.dataset.tabPanel !== tab.dataset.tab));
      history.replaceState(null, '', '#' + tab.dataset.tab);
    }
  });
  function toggleDrawer(open) {
    $('#sidebar')?.classList.toggle('-translate-x-full', !open);
    $('#drawer-backdrop')?.classList.toggle('hidden', !open);
    document.body.classList.toggle('overflow-hidden', open);
  }
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { $$('[data-dropdown-menu]').forEach((m) => m.classList.add('hidden')); toggleDrawer(false); closeSlideover(); }
    if (e.key === '/' && !/input|textarea|select/i.test(document.activeElement?.tagName || '')) { e.preventDefault(); $('#search-input')?.focus(); }
  });

  /* ---------------- Slide-over ---------------- */
  async function openSlideover(url, title) {
    const so = $('#slideover');
    if (!so) { location.href = url; return; }
    $('#slideover-title').textContent = title || '';
    $('#slideover-body').innerHTML = '<div class="space-y-4"><div class="skeleton h-5 w-1/3"></div><div class="skeleton h-10"></div><div class="skeleton h-10"></div><div class="skeleton h-24"></div></div>';
    so.classList.remove('hidden');
    requestAnimationFrame(() => $('.slideover-panel', so).classList.remove('translate-x-full'));
    document.body.classList.add('overflow-hidden');
    const sep = url.includes('?') ? '&' : '?';
    const { ok, data, status } = await request(url + sep + 'partial=1', { headers: { Accept: 'text/html' } });
    if (!ok && status >= 400) { $('#slideover-body').innerHTML = `<div class="empty-state"><p class="text-sm text-red-600">${esc(data?.error || 'Could not load this form.')}</p></div>`; return; }
    $('#slideover-body').innerHTML = data.html || '';
    enhance($('#slideover-body'));
    $('#slideover-body input:not([type=hidden]), #slideover-body select, #slideover-body textarea')?.focus();
  }
  function closeSlideover() {
    const so = $('#slideover');
    if (!so || so.classList.contains('hidden')) return;
    $('.slideover-panel', so).classList.add('translate-x-full');
    setTimeout(() => { so.classList.add('hidden'); $('#slideover-body').innerHTML = ''; document.body.classList.remove('overflow-hidden'); }, 250);
  }
  document.addEventListener('click', (e) => {
    const l = e.target.closest('[data-slideover]');
    if (l) { e.preventDefault(); openSlideover(l.getAttribute('href') || l.dataset.slideover, l.dataset.title || l.textContent.trim()); }
    if (e.target.closest('[data-slideover-close]')) closeSlideover();
  });

  /* ---------------- Theme ---------------- */
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-theme-toggle]');
    if (!b) return;
    const dark = !document.documentElement.classList.contains('dark');
    document.documentElement.classList.toggle('dark', dark);
    request(b.dataset.url, { method: 'POST', body: { theme: dark ? 'dark' : 'light' } });
    renderCharts();
  });
  if (document.documentElement.dataset.theme === 'system' && matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark');

  /* ---------------- Global search ---------------- */
  const sInput = $('#search-input');
  if (sInput) {
    const box = $('#search-results');
    const run = debounce(async () => {
      const q = sInput.value.trim();
      if (q.length < 2) { box.classList.add('hidden'); return; }
      box.classList.remove('hidden');
      box.innerHTML = '<div class="space-y-2 p-3"><div class="skeleton h-4 w-2/3"></div><div class="skeleton h-4 w-1/2"></div></div>';
      const { ok, data } = await request(sInput.dataset.searchUrl + '?q=' + encodeURIComponent(q));
      if (!ok) { box.innerHTML = '<p class="p-4 text-sm text-red-600">Search failed.</p>'; return; }
      const groups = data.groups || [];
      if (!groups.length) { box.innerHTML = `<p class="p-4 text-sm text-ink-500">No results for “${esc(q)}”.</p>`; return; }
      box.innerHTML = groups.map((g) => `<div class="px-3 pb-1 pt-3 text-[0.68rem] font-semibold uppercase tracking-wide text-ink-400">${esc(g.label)}</div>` +
        g.items.map((i) => `<a href="${esc(i.url)}" class="dropdown-item" role="option"><i data-lucide="${esc(g.icon)}" class="h-4 w-4 text-ink-400"></i><span class="min-w-0 flex-1"><span class="block truncate font-medium">${esc(i.title)}</span><span class="block truncate text-xs text-ink-500">${esc(i.sub || '')}</span></span></a>`).join('')).join('');
      icons(box);
    }, 250);
    sInput.addEventListener('input', run);
    sInput.addEventListener('focus', run);
    document.addEventListener('click', (e) => { if (!e.target.closest('#global-search')) box.classList.add('hidden'); });
    sInput.addEventListener('keydown', (e) => { if (e.key === 'ArrowDown') { e.preventDefault(); $('a', box)?.focus(); } });
    box.addEventListener('keydown', (e) => {
      if (!['ArrowDown', 'ArrowUp'].includes(e.key)) return;
      e.preventDefault();
      const links = $$('a', box), i = links.indexOf(document.activeElement);
      (links[i + (e.key === 'ArrowDown' ? 1 : -1)] || sInput).focus();
    });
  }

  /* ---------------- Notifications (polling) ---------------- */
  const nRoot = $('#notif-root');
  async function pollNotifications(render) {
    if (!nRoot || document.hidden) return;
    const { ok, data } = await request(nRoot.dataset.url + (render ? '?items=1' : ''));
    if (!ok) return;
    const c = $('#notif-count');
    c.textContent = data.count > 99 ? '99+' : data.count;
    c.classList.toggle('hidden', !data.count);
    if (render) {
      const list = $('#notif-list');
      list.innerHTML = data.items?.length ? data.items.map((n) => `<a href="${esc(n.url)}" class="flex gap-3 border-b border-ink-100 px-4 py-3 hover:bg-ink-50 dark:border-ink-800 dark:hover:bg-ink-800 ${n.is_read ? '' : 'bg-brand-50/50 dark:bg-brand-500/5'}"><span class="mt-1.5 h-2 w-2 shrink-0 rounded-full ${n.is_read ? 'bg-transparent' : 'bg-brand-600'}"></span><span class="min-w-0"><span class="block text-sm font-medium">${esc(n.title)}</span><span class="line-clamp-2 block text-xs text-ink-500">${esc(n.body || '')}</span><span class="mt-0.5 block text-[0.68rem] text-ink-400">${esc(n.ago)}</span></span></a>`).join('')
        : '<div class="empty-state py-10"><div class="empty-icon"><i data-lucide="bell-off" class="h-6 w-6"></i></div><p class="text-sm text-ink-500">You are all caught up.</p></div>';
      icons(list);
    }
  }
  if (nRoot) {
    pollNotifications(false);
    const secs = Math.max(30, parseInt(meta('poll-seconds'), 10) || 60);
    setInterval(() => pollNotifications(false), secs * 1000);
    nRoot.addEventListener('czx:open', () => pollNotifications(true));
    document.addEventListener('visibilitychange', () => { if (!document.hidden) pollNotifications(false); });
  }

  /* ---------------- Charts ---------------- */
  const PALETTE = ['#1248ff', '#14b8a6', '#f59e0b', '#ff1825', '#8b5cf6', '#0ea5e9', '#22c55e', '#ec4899', '#64748b', '#f97316'];
  const charts = [];
  function renderCharts(root = document) {
    if (!window.Chart) return;
    const dark = document.documentElement.classList.contains('dark');
    const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(15,23,42,.06)';
    const text = dark ? '#b0b7c6' : '#66718a';
    window.Chart.defaults.font.family = '"Plus Jakarta Sans", system-ui, sans-serif';
    window.Chart.defaults.color = text;
    charts.splice(0).forEach((c) => c.destroy());
    $$('canvas[data-chart]', root).forEach((cv) => {
      let cfg;
      try { cfg = JSON.parse(cv.dataset.chart); } catch { return; }
      const type = cfg.type || 'bar';
      const round = ['doughnut', 'pie'].includes(type);
      const money = cfg.format === 'inr';
      const fmt = (v) => money ? '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 0 }) : Number(v).toLocaleString('en-IN');
      const datasets = (cfg.datasets || []).map((d, i) => ({
        borderWidth: round ? 0 : 2, tension: 0.35, pointRadius: type === 'line' ? 2 : 0, borderRadius: type === 'bar' ? 6 : 0, maxBarThickness: 38,
        backgroundColor: round ? PALETTE : (type === 'line' ? PALETTE[i % 10] + '22' : PALETTE[i % 10]), borderColor: round ? undefined : PALETTE[i % 10], fill: type === 'line' && i === 0, ...d,
      }));
      if (!datasets.some((d) => d.data?.some((v) => Number(v) !== 0))) {
        cv.insertAdjacentHTML('afterend', '<div class="absolute inset-0 grid place-items-center text-sm text-ink-400">No data for this period</div>');
        cv.parentElement.classList.add('relative');
      }
      charts.push(new window.Chart(cv, {
        type, data: { labels: cfg.labels || [], datasets },
        options: {
          responsive: true, maintainAspectRatio: false, cutout: type === 'doughnut' ? '68%' : undefined, indexAxis: cfg.horizontal ? 'y' : 'x',
          plugins: { legend: { display: round || datasets.length > 1, position: 'bottom', labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true } },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label || c.label}: ${fmt(c.raw)}` } } },
          scales: round ? {} : { x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true } }, y: { grid: { color: grid }, beginAtZero: true, ticks: { callback: (v) => money ? (v >= 1e7 ? '₹' + v / 1e7 + 'Cr' : v >= 1e5 ? '₹' + v / 1e5 + 'L' : '₹' + v) : v } } },
          onClick: (evt, els) => { if (cfg.links && els[0]) { const href = cfg.links[els[0].index]; if (href) location.href = href; } },
        },
      }));
    });
  }

  /* ---------------- Kanban ---------------- */
  function initKanban(root) {
    $$('[data-kanban]', root).forEach((board) => {
      let dragged = null;
      $$('.kanban-card', board).forEach((c) => {
        c.addEventListener('dragstart', (e) => { dragged = c; e.dataTransfer.effectAllowed = 'move'; c.classList.add('opacity-50'); });
        c.addEventListener('dragend', () => { c.classList.remove('opacity-50'); $$('.kanban-col', board).forEach((x) => x.classList.remove('drag-over')); });
      });
      $$('.kanban-col', board).forEach((col) => {
        col.addEventListener('dragover', (e) => { e.preventDefault(); col.classList.add('drag-over'); });
        col.addEventListener('dragleave', () => col.classList.remove('drag-over'));
        col.addEventListener('drop', async (e) => {
          e.preventDefault(); col.classList.remove('drag-over');
          if (!dragged || dragged.closest('.kanban-col') === col) return;
          await moveCard(board, dragged, col);
        });
      });
      // Touch/keyboard fallback: "Move to" select on each card
      $$('select[data-move-to]', board).forEach((sel) => sel.addEventListener('change', async () => {
        const col = $(`.kanban-col[data-stage-id="${CSS.escape(sel.value)}"]`, board);
        if (col) await moveCard(board, sel.closest('.kanban-card'), col);
        sel.value = '';
      }));
    });
  }
  async function moveCard(board, card, col) {
    let remarks = '';
    if (col.dataset.requiresRemarks === '1') {
      remarks = await confirmDialog({ title: `Move to ${col.dataset.stageName}`, text: 'Remarks are required for this stage.', input: 'Remarks', inputRequired: true, ok: 'Move' });
      if (remarks === null) return;
    }
    const from = card.closest('.kanban-col');
    $('[data-col-cards]', col).prepend(card);
    const { ok, data } = await request(card.dataset.moveUrl, { method: 'POST', body: { stage_id: col.dataset.stageId, remarks } });
    if (!ok) { $('[data-col-cards]', from).prepend(card); toast(data?.error || 'Could not move this card.', 'error'); return; }
    toast(data.message || 'Stage updated.');
    [from, col].forEach((c) => { const n = $('[data-col-count]', c); if (n) n.textContent = $$('.kanban-card', c).length; });
  }

  /* ---------------- Misc enhancements ---------------- */
  function enhance(root = document) {
    icons(root);
    renderCharts(root === document ? document : root);
    initKanban(root);
    $$('[data-autosubmit]', root).forEach((el) => el.addEventListener('change', () => el.form && (el.form.requestSubmit ? el.form.requestSubmit() : el.form.submit())));
    // Conditional fields: data-show-when="field=value1,value2"
    $$('[data-show-when]', root).forEach((el) => {
      const [field, vals] = el.dataset.showWhen.split('=');
      const form = el.closest('form') || document;
      const inputs = $$(`[name="${CSS.escape(field)}"]`, form);
      const sync = () => {
        const cur = inputs.find((i) => (i.type === 'radio' || i.type === 'checkbox') ? i.checked : true);
        const v = cur ? (cur.type === 'checkbox' ? (cur.checked ? '1' : '0') : cur.value) : '';
        const show = vals.split(',').includes(v);
        el.classList.toggle('hidden', !show);
        $$('input,select,textarea', el).forEach((i) => (i.disabled = !show));
      };
      inputs.forEach((i) => i.addEventListener('change', sync));
      sync();
    });
    // Bulk selection
    $$('[data-bulk-all]', root).forEach((all) => {
      const scope = all.closest('[data-bulk-scope]') || document;
      const items = () => $$('[data-bulk-item]', scope);
      const bar = $('[data-bulk-bar]', scope);
      const sync = () => {
        const n = items().filter((i) => i.checked).length;
        if (bar) { bar.classList.toggle('hidden', n === 0); const c = $('[data-bulk-count]', bar); if (c) c.textContent = n; }
        $$('[data-bulk-ids]', scope).forEach((h) => (h.value = items().filter((i) => i.checked).map((i) => i.value).join(',')));
      };
      all.addEventListener('change', () => { items().forEach((i) => (i.checked = all.checked)); sync(); });
      scope.addEventListener('change', (e) => { if (e.target.matches('[data-bulk-item]')) sync(); });
    });
    // Column visibility (per-viewer convenience)
    $$('[data-col-toggle]', root).forEach((cb) => {
      const table = document.getElementById(cb.dataset.table);
      if (!table) return;
      const key = 'czx-cols-' + cb.dataset.table;
      let hidden = [];
      try { hidden = JSON.parse(localStorage.getItem(key) || '[]'); } catch { hidden = []; }
      const apply = () => $$(`[data-col="${CSS.escape(cb.value)}"]`, table).forEach((c) => c.classList.toggle('hidden', !cb.checked));
      cb.checked = !hidden.includes(cb.value);
      apply();
      cb.addEventListener('change', () => {
        hidden = cb.checked ? hidden.filter((h) => h !== cb.value) : [...new Set([...hidden, cb.value])];
        try { localStorage.setItem(key, JSON.stringify(hidden)); } catch { /* storage unavailable */ }
        apply();
      });
    });
    // Live duplicate mobile check on lead forms
    $$('[data-dup-check]', root).forEach((inp) => {
      inp.addEventListener('change', async () => {
        const dw = inp.closest('form')?.parentElement?.querySelector('#dup-warning');
        if (!dw || inp.value.replace(/\D/g, '').length < 10) return;
        const { ok, data } = await request(inp.dataset.dupCheck + '?mobile=' + encodeURIComponent(inp.value));
        if (!ok || !data.duplicates?.length) { dw.classList.add('hidden'); return; }
        dw.classList.remove('hidden');
        dw.innerHTML = '<strong>Heads up:</strong> this mobile already exists — ' + data.duplicates.map((d) => `<a class="link" target="_blank" href="${esc(d.url)}">${esc(d.code)} · ${esc(d.name)} (${esc(d.stage)}${d.owner ? ', ' + esc(d.owner) : ''})</a>`).join(', ');
      });
    });
    // Restore tab from hash
    if (location.hash) $(`[data-tab="${CSS.escape(location.hash.slice(1))}"]`, root)?.click();
  }

  document.addEventListener('click', (e) => {
    const c = e.target.closest('[data-copy]');
    if (c) { navigator.clipboard?.writeText(c.dataset.copy).then(() => toast('Copied to clipboard.', 'info')); }
    if (e.target.closest('[data-print]')) window.print();
    const row = e.target.closest('tr[data-href]');
    if (row && !e.target.closest('a,button,input,select,label')) location.href = row.dataset.href;
  });

  /* ---------------- Geolocation check-in ---------------- */
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-geo-submit]');
    if (!b) return;
    const form = b.form;
    if (!form || b.dataset.geoDone === '1') return;
    e.preventDefault();
    const required = b.dataset.geoRequired === '1';
    const submit = () => { b.dataset.geoDone = '1'; setBusy(form, true); form.requestSubmit ? form.requestSubmit(b) : form.submit(); };
    if (!navigator.geolocation) { if (required) { toast('Location is required but not supported by this browser.', 'error'); return; } submit(); return; }
    b.disabled = true;
    navigator.geolocation.getCurrentPosition((pos) => {
      form.querySelector('[name=lat]').value = pos.coords.latitude.toFixed(7);
      form.querySelector('[name=lng]').value = pos.coords.longitude.toFixed(7);
      b.disabled = false; submit();
    }, () => {
      b.disabled = false;
      if (required) toast('Please allow location access to mark attendance (required by your attendance policy).', 'error'); else submit();
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 });
  });

  /* ---------------- Boot ---------------- */
  document.addEventListener('DOMContentLoaded', () => {
    enhance(document);
    $$('[data-flash]').forEach((el) => { toast(el.textContent.trim(), el.dataset.flash === 'error' ? 'error' : el.dataset.flash); el.remove(); });
  });
})();
