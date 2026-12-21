(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const cfg = window.APP_CONFIG || {};
  $('appVersionText').textContent = `v${cfg.appVersion || '1.8.6'}`;
  $('appAuthorText').textContent = cfg.authorName || 'xorse.it';
  $('splashVersionText').textContent = `Versione ${cfg.appVersion || '1.8.6'} · ${cfg.authorName || 'xorse.it'}`;

  const hideSplash = () => {
    const splash = $('splashScreen');
    if (!splash) return;
    splash.classList.add('splash-hide');
    setTimeout(() => splash.classList.add('hidden'), 280);
  };

  async function api(path, options = {}) {
    const headers = options.headers || {};
    if (options.body) headers['Content-Type'] = 'application/json';
    const response = await fetch(`${cfg.apiBase}${path}`, { ...options, headers });
    const data = await response.json().catch(() => ({ error: 'Risposta non valida dal server' }));
    if (!response.ok) throw new Error(data.error || `Errore HTTP ${response.status}`);
    return data;
  }

  $('loginForm').addEventListener('submit', async e => {
    e.preventDefault();
    $('loginError').textContent = '';
    const btn = $('loginSubmitBtn');
    btn.disabled = true;
    try {
      const r = await api('/login', {
        method: 'POST',
        body: JSON.stringify({
          email: $('email').value.trim(),
          password: $('password').value,
        }),
      });
      sessionStorage.setItem('obs_token', r.token);
      location.replace('./app.html');
    } catch (err) {
      $('loginError').textContent = err.message;
      btn.disabled = false;
    }
  });

  if ('serviceWorker' in navigator && cfg.serviceWorkerUrl) {
    navigator.serviceWorker.register(cfg.serviceWorkerUrl).catch(() => {});
  }

  (async () => {
    const token = sessionStorage.getItem('obs_token') || '';
    if (!token) {
      setTimeout(hideSplash, 380);
      return;
    }
    try {
      await api('/me', { headers: { Authorization: `Bearer ${token}` } });
      location.replace('./app.html');
    } catch {
      sessionStorage.removeItem('obs_token');
      hideSplash();
    }
  })();
})();
