(() => {
  'use strict';
  const form = document.querySelector('[data-draft-form]');
  if (!form) return;
  const type = form.dataset.draftType;
  const key = form.dataset.draftKey;
  const token = form.querySelector('input[name="csrf_token"]')?.value || '';
  const status = document.querySelector('[data-draft-status]');
  const endpoint = 'save_form_draft.php';
  let timer = null;
  let lastPayload = '';
  let saving = false;

  function collect() {
    const data = {};
    for (const [name, value] of new FormData(form).entries()) {
      if (!name || name === 'csrf_token' || name === 'profile_picture' || name === 'submit') continue;
      if (typeof value === 'string') data[name] = value;
    }
    return data;
  }
  function setStatus(message, state) {
    if (!status) return;
    status.textContent = message;
    status.dataset.state = state || '';
  }
  async function saveDraft(useBeacon = false) {
    if (saving && !useBeacon) return;
    const data = collect();
    const json = JSON.stringify(data);
    if (json === lastPayload) return;
    const body = new URLSearchParams({
      csrf_token: token,
      form_type: type,
      record_key: key,
      action: 'save',
      draft_data: json
    });
    if (useBeacon && navigator.sendBeacon) {
      const sent = navigator.sendBeacon(endpoint, new Blob([body.toString()], { type: 'application/x-www-form-urlencoded;charset=UTF-8' }));
      if (sent) { lastPayload = json; return; }
    }
    saving = true;
    setStatus('Saving draft…', 'saving');
    try {
      const response = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        body: body.toString(),
        credentials: 'same-origin'
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.message || 'Draft save failed');
      lastPayload = json;
      setStatus('Draft saved automatically.', 'saved');
    } catch (error) {
      setStatus('Draft could not be saved. Keep this page open and try again.', 'error');
    } finally {
      saving = false;
    }
  }
  function scheduleSave() {
    window.clearTimeout(timer);
    timer = window.setTimeout(() => saveDraft(false), 650);
  }
  form.addEventListener('input', scheduleSave);
  form.addEventListener('change', scheduleSave);
  form.addEventListener('submit', () => window.clearTimeout(timer));
  window.addEventListener('pagehide', () => {
    window.clearTimeout(timer);
    saveDraft(true);
  });
  document.querySelector('[data-discard-draft]')?.addEventListener('click', async () => {
    if (!window.confirm('Discard this saved draft? This will not delete an existing resident record.')) return;
    const body = new URLSearchParams({ csrf_token: token, form_type: type, record_key: key, action: 'delete' });
    try {
      const response = await fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }, body: body.toString(), credentials: 'same-origin' });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error('Delete failed');
      window.location.reload();
    } catch (_) {
      setStatus('Could not discard the draft. Please try again.', 'error');
    }
  });
})();
