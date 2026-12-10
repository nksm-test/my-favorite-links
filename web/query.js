// Pure helpers: filters <-> page address <-> API query. No DOM here, so they are unit-tested.

export const PAGE_SIZE = 50;

export const SOURCES = ['telegram', 'instagram', 'youtube', 'x', 'vk', 'tiktok', 'reddit', 'habr', 'web'];
export const KINDS = ['link', 'news', 'video', 'post'];
export const STATUSES = ['new', 'done'];
export const AGES = ['week', 'month', 'older3m'];
export const PRIORITIES = ['1', '2', '3'];

/** Filter keys in the order they appear in the address. */
export const FILTER_KEYS = ['q', 'category', 'priority', 'source', 'kind', 'status', 'tag', 'age'];

const ALLOWED = {
  priority: PRIORITIES,
  source: SOURCES,
  kind: KINDS,
  status: STATUSES,
  age: AGES,
};

export function defaultFilters() {
  return { q: '', category: '', priority: '', source: '', kind: '', status: '', tag: '', age: '', sort: 'priority' };
}

/** Reads the filters from `location.search`; values the API would not accept are dropped. */
export function parseFilters(search) {
  const params = new URLSearchParams(search || '');
  const filters = defaultFilters();
  for (const key of FILTER_KEYS) {
    const value = (params.get(key) ?? '').trim();
    if (!value) continue;
    const allowed = ALLOWED[key];
    if (allowed && !allowed.includes(value)) continue;
    filters[key] = value;
  }
  if (params.get('sort') === 'date') filters.sort = 'date';
  return filters;
}

/** `?a=b&c=d` for the address bar; empty string when nothing differs from the defaults. */
export function filtersToSearch(filters) {
  const params = new URLSearchParams();
  for (const key of FILTER_KEYS) {
    if (filters[key]) params.set(key, filters[key]);
  }
  if (filters.sort === 'date') params.set('sort', 'date');
  const text = params.toString();
  return text ? `?${text}` : '';
}

/** Query string for GET /api/items. */
export function apiQuery(filters, opts = {}) {
  const params = new URLSearchParams();
  for (const key of FILTER_KEYS) {
    if (filters[key]) params.set(key, filters[key]);
  }
  params.set('sort', filters.sort === 'date' ? 'date' : 'priority');
  if (opts.trash) params.set('trash', '1');
  params.set('limit', String(opts.limit ?? PAGE_SIZE));
  params.set('offset', String(opts.offset ?? 0));
  return params.toString();
}

/** True when any filter or search is set (the sort order is not a filter). */
export function hasFilters(filters) {
  return FILTER_KEYS.some((key) => Boolean(filters[key]));
}
