import { API_BASE, apiFetch, getToken, setToken } from './config.js';

const form = document.getElementById('form');
const errorBox = document.getElementById('error');
const submit = document.getElementById('submit');
const home = new URL('./', location.href);

// Only an address on this site is accepted as the place to go after signing in.
function nextPath() {
  const next = new URLSearchParams(location.search).get('next');
  if (next) {
    try {
      const url = new URL(next, location.origin);
      if (url.origin === location.origin && url.pathname.startsWith(home.pathname)) return url.pathname + url.search + url.hash;
    } catch {
      // not an address at all
    }
  }
  return home.pathname;
}

async function checkState() {
  try {
    const me = await (await apiFetch('/api/me')).json();
    if (me.authenticated) location.replace(nextPath());
    else {
      if (getToken()) setToken('');
      if (!me.passwordConfigured) {
        errorBox.textContent = 'Вход закрыт: на сервере не задан пароль (APP_PASSWORD).';
        submit.disabled = true;
      }
    }
  } catch {
    // Offline or the server is unreachable: the form stays, the error appears on sign-in.
  }
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  errorBox.textContent = '';
  submit.disabled = true;
  try {
    const res = await fetch(API_BASE + '/api/login', {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ password: form.password.value }),
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.token) {
      setToken(data.token);
      location.replace(nextPath());
      return;
    }
    errorBox.textContent = data.error || 'Не удалось войти';
  } catch {
    errorBox.textContent = 'Нет связи с сервером';
  }
  submit.disabled = false;
  form.password.select();
});

checkState();
