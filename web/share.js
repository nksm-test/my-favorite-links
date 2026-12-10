// «Поделиться» → GreatLinks (installed app): saves what was shared and says where it went.
import { apiFetch, getToken, loginUrl } from './config.js';

const heading = document.getElementById('heading');
const message = document.getElementById('message');
const show = (title, text) => { heading.textContent = title; message.textContent = text || ''; };

async function save() {
  if (!getToken()) { location.replace(loginUrl()); return; }
  const q = new URLSearchParams(location.search);
  const body = { url: q.get('url') || undefined, text: q.get('text') || undefined, title: q.get('title') || undefined, via: 'share' };
  try {
    const res = await apiFetch('/api/items', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) });
    if (res.status === 401) { location.replace(loginUrl()); return; }
    const data = await res.json().catch(() => ({}));
    if (!res.ok) { show('Не сохранено', data.error || 'Попробуй ещё раз'); return; }
    show(data.duplicate ? 'Уже было в избранном' : 'Сохранено', data.item?.title);
  } catch {
    show('Не сохранено', 'Нет связи с сервером');
  }
}

// A link on another site must not save into the list behind the owner's back: then ask first.
let cross = false;
try { cross = !!document.referrer && new URL(document.referrer).origin !== location.origin; } catch { cross = true; }
if (cross) {
  show('Сохранить в GreatLinks?', new URLSearchParams(location.search).get('url') || '');
  const button = document.createElement('button');
  button.className = 'primary';
  button.type = 'button';
  button.textContent = 'Сохранить';
  button.onclick = () => { button.remove(); show('Сохраняю…'); save(); };
  message.after(button);
} else {
  save();
}
