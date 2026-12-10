// Where the GreatLinks server (API) lives. The site itself is served by GitHub Pages.
export const API_BASE = 'https://api.signalmuseum.space';

const TOKEN_KEY = 'gl-session';

export function getToken() {
  try { return localStorage.getItem(TOKEN_KEY) || ''; } catch { return ''; }
}

export function setToken(token) {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token);
    else localStorage.removeItem(TOKEN_KEY);
  } catch { /* private mode: the session lasts until the tab closes */ }
}

/** fetch() to the API with the session token. */
export function apiFetch(path, init = {}) {
  const headers = { ...(init.headers || {}) };
  const token = getToken();
  if (token) headers['x-gl-token'] = token;
  return fetch(API_BASE + path, { ...init, headers, credentials: 'omit' });
}

/** The login page, remembering where to come back to. */
export function loginUrl() {
  const here = location.pathname + location.search + location.hash;
  return new URL('login.html?next=' + encodeURIComponent(here), location.href).href;
}
