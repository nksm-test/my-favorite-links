import {
  PAGE_SIZE, SOURCES, KINDS, STATUSES, AGES, defaultFilters, parseFilters, filtersToSearch, apiQuery, hasFilters,
} from './query.js';
import {
  AGE_LABELS, KIND_LABELS, PRIORITY_LABELS, SOURCE_LABELS, STATUS_LABELS,
  MEDIA_LABELS, cardContent, domainOf, formatDate, priorityLabel, telegramLink, truncate,
} from './format.js';
import { apiFetch, loginUrl, setToken } from './config.js';

const OTHER_CATEGORY = 'Другое';
const VIEWS = ['feed', 'cleanup', 'trash', 'categories', 'channels'];

// How the feed is shown. «Группы» puts the cards into translucent boxes, one per section/source/…
const LAYOUTS = [
  { id: 'groups', label: 'Группы', icon: '◫' },
  { id: 'grid', label: 'Плитка', icon: '▦' },
  { id: 'list', label: 'Список', icon: '☰' },
  { id: 'compact', label: 'Компактно', icon: '≡' },
];
const GROUP_KEYS = { category: 'по разделам', source: 'по площадкам', priority: 'по приоритету', kind: 'по виду' };
const GROUP_PREVIEW = 8; // cards shown in one group before «Показать все»

const SOURCE_GLYPHS = {
  telegram: '✈', instagram: '◎', youtube: '▶', x: '𝕏', vk: 'VK', tiktok: '♪', reddit: '◉', habr: 'Х', web: '↗',
};
const MEDIA_GLYPHS = {
  photo: '📷', video: '🎬', file: '📎', link: '🔗', media: '🖼', contact: '👤', 'voice message': '🎙',
  'video message': '🎥', audio: '🎵', sticker: '✨', gif: '🎞', poll: '📊', location: '📍',
};
const MEDIA_HUES = { photo: 195, video: 340, file: 35, link: 155, media: 270, 'voice message': 290, 'video message': 315 };
const SOURCE_HUES = { telegram: 200, instagram: 320, youtube: 0, x: 230, vk: 215, tiktok: 175, reddit: 18, habr: 205, web: 150 };
const PRIORITY_HUES = { 3: 355, 2: 222, 1: 40 };
const KIND_HUES = { link: 210, news: 28, video: 0, post: 265 };

function readPref(key, allowed, fallback) {
  try {
    const value = globalThis.localStorage?.getItem(key);
    return allowed.includes(value) ? value : fallback;
  } catch {
    return fallback;
  }
}

function writePref(key, value) {
  try { globalThis.localStorage?.setItem(key, value); } catch { /* private mode: the choice lasts until reload */ }
}

/** A stable colour (0–359) for any name, so a section keeps its colour everywhere. */
function hueOf(text) {
  let hue = 7;
  for (const ch of String(text ?? '')) hue = (hue * 31 + ch.codePointAt(0)) % 360;
  return hue;
}

const viewBox = document.getElementById('view');
const toastBox = document.getElementById('toasts');
const offlineBox = document.getElementById('offline');

const state = {
  filters: parseFilters(location.search),
  categories: [],
  facets: { categories: [], tags: [], sources: [] },
  selectMode: false,
  selected: new Set(),
  stop: null, // stops timers and observers of the open view
  installPrompt: null,
  classic: readPref('gl-ui', ['classic', 'new'], 'new') === 'classic',
  layout: readPref('gl-layout', LAYOUTS.map((l) => l.id), 'groups'),
  groupBy: readPref('gl-group', Object.keys(GROUP_KEYS), 'category'),
  collapsed: new Set(),
};

/** «Группы» with the grouping key already chosen as a filter shows that one group as tiles. */
function groupOpened() {
  return !state.classic && state.layout === 'groups' && Boolean(state.filters[state.groupBy]);
}

/** «Недавние»: newest saves first across every section, so groups give way to one flat feed. */
function recentFirst() {
  return state.filters.sort === 'date';
}

function currentLayout() {
  if (state.classic) return 'classic';
  if (state.layout === 'groups') return groupOpened() || recentFirst() ? 'grid' : 'groups';
  return state.layout;
}

// ---------- small helpers ----------

function h(tag, props = {}, ...kids) {
  const el = document.createElement(tag);
  let value;
  for (const [key, val] of Object.entries(props)) {
    if (val == null || val === false) continue;
    if (key === 'class') el.className = val;
    else if (key === 'value') value = val;
    else if (key.startsWith('on')) el.addEventListener(key.slice(2), val);
    else if (val === true) el.setAttribute(key, '');
    else el.setAttribute(key, val);
  }
  el.append(...kids.flat().filter((kid) => kid != null && kid !== false));
  if (value !== undefined) el.value = value;
  return el;
}

class ApiError extends Error {}

function setOffline(offline) {
  offlineBox.hidden = !offline;
}

async function api(path, options = {}) {
  const init = { method: options.method ?? 'GET', headers: {} };
  if (options.body !== undefined) {
    init.headers['content-type'] = 'application/json';
    init.body = JSON.stringify(options.body);
  }
  let res;
  try {
    res = await apiFetch(path, init);
  } catch {
    setOffline(true);
    throw new ApiError('Нет связи с сервером');
  }
  if (res.status === 401) {
    setToken('');
    location.href = loginUrl();
    throw new ApiError('Нужно войти');
  }
  if (init.method === 'GET') setOffline(res.headers.get('x-offline') === '1');
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new ApiError((data && data.error) || 'Не получилось, попробуй ещё раз');
  return data;
}

function toast(message, opts = {}) {
  const box = h('div', { class: 'toast' + (opts.error ? ' error' : ''), role: 'status' }, h('span', {}, message));
  if (opts.action) {
    box.append(h('button', {
      type: 'button',
      onclick: async () => {
        box.remove();
        try { await opts.action.run(); } catch (err) { toast(err.message, { error: true }); }
      },
    }, opts.action.label));
  }
  toastBox.append(box);
  setTimeout(() => box.remove(), opts.action ? 8000 : 3500);
}

const fail = (err) => toast(err.message || 'Не получилось', { error: true });

function safeHref(url) {
  return url && /^https?:\/\//i.test(url) ? url : null;
}

function plural(n, one, few, many) {
  const mod10 = n % 10;
  const mod100 = n % 100;
  if (mod10 === 1 && mod100 !== 11) return one;
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20)) return few;
  return many;
}

async function loadMeta() {
  const [categories, facets] = await Promise.all([api('/api/categories'), api('/api/facets')]);
  state.categories = categories;
  state.facets = facets;
}

function syncAddress() {
  history.replaceState(null, '', location.pathname + filtersToSearch(state.filters) + location.hash);
}

// ---------- cards ----------

function optionList(values, labelOf, current, empty) {
  const list = [...values];
  if (current && !list.includes(current)) list.push(current);
  const options = list.map((v) => h('option', { value: v }, labelOf(v)));
  if (empty !== undefined) options.unshift(h('option', { value: '' }, empty));
  return options;
}

function parseTags(text) {
  return [...new Set(text.split(/[\s,]+/).map((t) => t.replace(/^#+/, '').trim().toLowerCase()).filter(Boolean))];
}

/** The feed card as it was before the card layouts («Старый вид»). */
function renderClassicCard(item, hooks) {
  const href = safeHref(item.url);
  const selected = state.selected.has(item.id);
  const card = h('article', { class: 'card' + (item.status === 'done' ? ' done' : '') + (selected ? ' selected' : ''), 'data-id': item.id });

  if (state.selectMode) {
    card.append(h('input', {
      class: 'pick', type: 'checkbox', checked: selected, 'aria-label': 'Выбрать запись',
      onchange: (ev) => hooks.onSelect(item, ev.target.checked, card),
    }));
  }

  const body = h('div', { class: 'card-body' });
  const domain = domainOf(item.url);
  body.append(h('div', { class: 'card-meta' },
    h('span', { class: 'chip source' }, SOURCE_LABELS[item.source] ?? item.source),
    domain && domain !== (SOURCE_LABELS[item.source] ?? '').toLowerCase() ? h('span', {}, domain) : null,
    h('span', { class: 'chip kind' }, KIND_LABELS[item.kind] ?? item.kind),
    item.status === 'done' ? h('span', { class: 'chip status-done' }, '✓ Просмотрено') : null,
    h('span', {}, formatDate(item.bumpedAt || item.createdAt)),
  ));

  const titleText = item.title || item.url || 'Без названия';
  body.append(h('h3', { class: 'card-title' }, href ? h('a', { href, target: '_blank', rel: 'noopener noreferrer' }, titleText) : titleText));

  const desc = item.description || (item.kind === 'news' || !href ? item.text : '');
  if (desc && desc !== titleText) body.append(h('p', { class: 'card-desc' }, truncate(desc, 300)));

  if (item.enrichState === 'pending') {
    body.append(h('div', { class: 'card-state pending' }, h('span', { class: 'spinner' }), 'разбираю…'));
  } else if (item.enrichState === 'failed') {
    body.append(h('div', { class: 'card-state failed' }, 'не удалось загрузить страницу'));
  }

  // priority and category: manual change removes the «авто» mark (the server sets *By='user')
  const prioritySelect = h('select', {
    class: 'p' + item.priority, 'aria-label': 'Приоритет', value: String(item.priority),
    onchange: (ev) => hooks.patch(item, { priority: Number(ev.target.value) }),
  }, [3, 2, 1].map((p) => h('option', { value: String(p) }, priorityLabel(p))));
  prioritySelect.value = String(item.priority);
  const categorySelect = h('select', {
    'aria-label': 'Раздел', onchange: (ev) => hooks.patch(item, { category: ev.target.value }),
  }, optionList(state.categories, (c) => c, item.category));
  categorySelect.value = item.category;
  body.append(h('div', { class: 'card-classify' },
    prioritySelect, item.priorityBy !== 'user' ? h('span', { class: 'auto', title: 'Приоритет поставлен автоматически' }, 'авто') : null,
    categorySelect, item.categoryBy !== 'user' ? h('span', { class: 'auto', title: 'Раздел выбран автоматически' }, 'авто') : null,
  ));

  if (item.tags.length) {
    body.append(h('div', { class: 'tags' }, item.tags.map((tag) => h('button', {
      class: 'chip tag', type: 'button', title: 'Показать записи с этим тегом', onclick: () => hooks.filterTag(tag),
    }, '#' + tag))));
  }
  if (item.note) body.append(h('p', { class: 'card-note' }, item.note));

  const actions = h('div', { class: 'card-actions' });
  if (href) actions.append(h('a', { class: 'button', href, target: '_blank', rel: 'noopener noreferrer' }, 'Открыть'));
  actions.append(
    h('button', { class: 'small', type: 'button', onclick: () => hooks.patch(item, { status: item.status === 'done' ? 'new' : 'done' }) },
      item.status === 'done' ? 'Вернуть в новое' : 'Просмотрено'),
    h('button', { class: 'small', type: 'button', onclick: () => openEditor(item, card, (editor) => body.querySelector('.card-actions').before(editor), hooks) }, 'Править'),
    h('button', { class: 'small', type: 'button', onclick: () => hooks.reprocess(item) }, 'Разобрать заново'),
    h('button', { class: 'small danger', type: 'button', onclick: () => hooks.remove(item) }, 'Удалить'),
  );
  body.append(actions);
  card.append(body);

  if (item.image && safeHref(item.image)) {
    card.append(h('img', {
      class: 'card-thumb classic-thumb', src: item.image, alt: '', loading: 'lazy', referrerpolicy: 'no-referrer',
      onerror: (ev) => ev.target.remove(),
    }));
  }
  return card;
}

/** The picture of a card: the page preview, or a coloured tile with the source sign when there is none. */
function cardVisual(item, content, small) {
  const source = SOURCE_LABELS[item.source] ?? '';
  const label = content.media
    ? [MEDIA_LABELS[content.media] ?? content.media, source].filter(Boolean).join(' · ')
    : domainOf(content.link) || source;
  const hue = MEDIA_HUES[content.media] ?? SOURCE_HUES[item.source] ?? hueOf(item.source);
  const placeholder = () => h('div', { class: 'ph', 'aria-hidden': 'true', style: `--h:${hue}` },
    h('span', { class: 'ph-glyph' }, MEDIA_GLYPHS[content.media] ?? SOURCE_GLYPHS[item.source] ?? '↗'),
    small ? null : h('span', { class: 'ph-label' }, label));
  const src = safeHref(content.image);
  if (!src) return h('div', { class: 'card-visual' }, placeholder());
  const img = h('img', { src, alt: '', loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer' });
  img.addEventListener('error', () => img.replaceWith(placeholder()));
  return h('div', { class: 'card-visual' }, img);
}

/** One feed card, drawn for the current layout. `hooks`: patch, reprocess, remove, filterTag, filterCategory, onSelect. */
function renderCard(item, hooks) {
  const layout = currentLayout();
  if (layout === 'classic') return renderClassicCard(item, hooks);
  const tile = layout === 'grid' || layout === 'groups';
  const content = cardContent(item);
  const href = safeHref(content.link);
  const selected = state.selected.has(item.id);
  const card = h('article', {
    class: `card card-${tile ? 'tile' : layout}` + (item.status === 'done' ? ' done' : '') + (selected ? ' selected' : ''),
    'data-id': item.id, style: `--h:${hueOf(item.category)}`,
  });

  if (state.selectMode) {
    card.append(h('input', {
      class: 'pick', type: 'checkbox', checked: selected, 'aria-label': 'Выбрать запись',
      onchange: (ev) => hooks.onSelect(item, ev.target.checked, card),
    }));
  }

  const titleText = content.title;
  const titleLink = href ? h('a', { href, target: '_blank', rel: 'noopener noreferrer' }, titleText) : titleText;
  const categoryBadge = h('button', {
    class: 'chip cat', type: 'button', title: 'Показать весь раздел', onclick: () => hooks.filterCategory(item.category),
  }, item.category);
  const priorityBadge = item.priority === 3 ? h('span', { class: 'chip prio p3', title: 'Приоритет' }, '★ Важно')
    : item.priority === 1 ? h('span', { class: 'chip prio p1', title: 'Приоритет' }, 'Когда-нибудь') : null;

  const domain = domainOf(content.link);
  const meta = h('div', { class: 'card-meta' },
    h('span', { class: 'chip source' }, SOURCE_LABELS[item.source] ?? item.source),
    domain && domain !== 't.me' && domain !== (SOURCE_LABELS[item.source] ?? '').toLowerCase() ? h('span', { class: 'domain' }, domain) : null,
    h('span', { class: 'chip kind' }, KIND_LABELS[item.kind] ?? item.kind),
    item.status === 'done' ? h('span', { class: 'chip status-done' }, '✓ Просмотрено') : null,
    h('span', { class: 'date' }, formatDate(item.bumpedAt || item.createdAt)),
  );

  const desc = content.description || (!content.cleaned && (item.kind === 'news' || !href) ? item.text : '');
  const descEl = desc && desc !== titleText ? h('p', { class: 'card-desc' }, truncate(desc, tile ? 220 : 300)) : null;

  let stateEl = null;
  if (item.enrichState === 'pending') {
    stateEl = h('div', { class: 'card-state pending' }, h('span', { class: 'spinner' }), 'разбираю…');
  } else if (item.enrichState === 'failed') {
    stateEl = h('div', { class: 'card-state failed' }, 'не удалось загрузить страницу');
  }

  // priority and category: manual change removes the «авто» mark (the server sets *By='user')
  const prioritySelect = h('select', {
    class: 'p' + item.priority, 'aria-label': 'Приоритет', value: String(item.priority),
    onchange: (ev) => hooks.patch(item, { priority: Number(ev.target.value) }),
  }, [3, 2, 1].map((p) => h('option', { value: String(p) }, priorityLabel(p))));
  prioritySelect.value = String(item.priority);
  const categorySelect = h('select', {
    'aria-label': 'Раздел', onchange: (ev) => hooks.patch(item, { category: ev.target.value }),
  }, optionList(state.categories, (c) => c, item.category));
  categorySelect.value = item.category;
  const classify = h('div', { class: 'card-classify' },
    prioritySelect, item.priorityBy !== 'user' ? h('span', { class: 'auto', title: 'Приоритет поставлен автоматически' }, 'авто') : null,
    categorySelect, item.categoryBy !== 'user' ? h('span', { class: 'auto', title: 'Раздел выбран автоматически' }, 'авто') : null,
  );

  const tags = item.tags.length ? h('div', { class: 'tags' }, item.tags.map((tag) => h('button', {
    class: 'chip tag', type: 'button', title: 'Показать записи с этим тегом', onclick: () => hooks.filterTag(tag),
  }, '#' + tag))) : null;
  const note = content.note ? h('p', { class: 'card-note' }, content.note) : null;

  const openLink = href ? h('a', { class: 'button', href, target: '_blank', rel: 'noopener noreferrer' }, 'Открыть') : null;
  const doneButton = h('button', {
    class: 'small', type: 'button', title: item.status === 'done' ? 'Вернуть в новое' : 'Отметить просмотренным',
    onclick: () => hooks.patch(item, { status: item.status === 'done' ? 'new' : 'done' }),
  }, tile || layout === 'compact' ? (item.status === 'done' ? '↺' : '✓') : (item.status === 'done' ? 'Вернуть в новое' : 'Просмотрено'));
  let placeEditor;
  const editButton = h('button', { class: 'small', type: 'button', onclick: () => openEditor(item, card, placeEditor, hooks) }, 'Править');
  const reprocessButton = h('button', { class: 'small', type: 'button', onclick: () => hooks.reprocess(item) }, 'Разобрать заново');
  const deleteButton = h('button', { class: 'small danger', type: 'button', onclick: () => hooks.remove(item) }, 'Удалить');

  if (layout === 'list') {
    const body = h('div', { class: 'card-body' }, meta,
      h('h3', { class: 'card-title' }, titleLink), descEl, stateEl, classify, tags, note);
    const actions = h('div', { class: 'card-actions' }, openLink, doneButton, editButton, reprocessButton, deleteButton);
    body.append(actions);
    placeEditor = (editor) => actions.before(editor);
    card.append(cardVisual(item, content, true), body);
    return card;
  }

  // grid, groups and compact keep the rarely used controls behind «⋯»
  const more = h('details', { class: 'card-more' },
    h('summary', { title: 'Ещё действия', 'aria-label': 'Ещё действия' }, '⋯'),
    h('div', { class: 'more-panel' }, classify, h('div', { class: 'card-actions' }, editButton, reprocessButton, deleteButton)));
  // a click outside closes the open menu
  more.addEventListener('toggle', () => {
    if (!more.open) return;
    const close = (ev) => { if (!more.contains(ev.target)) { more.open = false; document.removeEventListener('click', close); } };
    setTimeout(() => document.addEventListener('click', close), 0);
  });
  placeEditor = (editor) => { more.open = false; card.append(editor); };

  if (layout === 'compact') {
    card.append(...[cardVisual(item, content, true),
      h('div', { class: 'card-line' }, h('div', { class: 'card-title' }, titleLink),
        h('div', { class: 'card-meta' }, categoryBadge, priorityBadge, ...meta.children)),
      stateEl, doneButton, more].filter(Boolean));
    return card;
  }

  const visual = cardVisual(item, content, false);
  visual.append(h('div', { class: 'visual-badges' }, categoryBadge, priorityBadge));
  card.append(visual, h('div', { class: 'card-body' }, meta,
    h('h3', { class: 'card-title' }, titleLink), descEl, stateEl, tags, note,
    h('div', { class: 'card-foot' }, openLink, doneButton, h('span', { class: 'spacer' }), more)));
  return card;
}

function openEditor(item, card, placeEditor, hooks) {
  if (card.querySelector('.editor')) return;
  const note = h('textarea', { 'aria-label': 'Заметка', placeholder: 'Заметка' });
  note.value = item.note;
  const tags = h('input', { type: 'text', 'aria-label': 'Теги', placeholder: 'теги через пробел или запятую' });
  tags.value = item.tags.join(' ');
  const editor = h('div', { class: 'editor' },
    h('label', {}, 'Заметка'), note,
    h('label', {}, 'Теги'), tags,
    h('div', { class: 'row' },
      h('button', {
        class: 'small primary', type: 'button',
        onclick: () => hooks.patch(item, { note: note.value.trim(), tags: parseTags(tags.value) }),
      }, 'Сохранить'),
      h('button', { class: 'small', type: 'button', onclick: () => editor.remove() }, 'Отмена'),
    ),
  );
  placeEditor(editor);
  note.focus();
}

// ---------- feed view ----------

function filterOption(value, label) {
  return h('option', { value }, label);
}

function withCurrent(values, current) {
  return current && !values.includes(current) ? [...values, current] : values;
}

function renderFeed() {
  const ctx = { alive: true, gen: 0, loaded: 0, total: null, loading: false, finished: false, cards: new Map() };
  const filters = state.filters;
  state.selected.clear();

  // add field
  const addInput = h('input', {
    type: 'text', name: 'add', placeholder: 'Вставь ссылку или текст и нажми Enter', autocomplete: 'off',
    enterkeyhint: 'send', 'aria-label': 'Добавить ссылку или текст',
  });
  const addError = h('p', { class: 'form-error', role: 'alert' });
  const addButton = h('button', { class: 'primary', type: 'submit' }, 'Добавить');
  addInput.addEventListener('input', () => { addError.textContent = ''; });
  const addForm = h('form', { class: 'add-form', onsubmit: onAdd }, addInput, addButton);

  // filters
  const search = h('input', { class: 'search', type: 'search', placeholder: 'Поиск по заголовку, тексту, заметке, адресу', 'aria-label': 'Поиск' });
  search.value = filters.q;
  let searchTimer;
  search.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setFilter('q', search.value.trim()), 300);
  });
  const selects = {};
  const makeSelect = (key, label, optionsFn) => {
    const select = h('select', { 'aria-label': label, onchange: (ev) => setFilter(key, ev.target.value) });
    selects[key] = { select, optionsFn };
    return select;
  };
  const sourceCount = (name) => state.facets.sources.find((s) => s.name === name)?.count;
  const filterBar = h('div', { class: 'filters' },
    search,
    makeSelect('category', 'Раздел', () => [filterOption('', 'Все разделы'), ...withCurrent(state.categories, state.filters.category).map((name) => {
      const count = state.facets.categories.find((c) => c.name === name)?.count;
      return filterOption(name, count ? `${name} (${count})` : name);
    })]),
    makeSelect('priority', 'Приоритет', () => [filterOption('', 'Приоритет'), ...[3, 2, 1].map((p) => filterOption(String(p), PRIORITY_LABELS[p]))]),
    makeSelect('source', 'Площадка', () => [filterOption('', 'Все площадки'),
      ...SOURCES.filter((s) => sourceCount(s) || s === state.filters.source).map((s) => filterOption(s, `${SOURCE_LABELS[s]}${sourceCount(s) ? ` (${sourceCount(s)})` : ''}`))]),
    makeSelect('kind', 'Вид', () => [filterOption('', 'Вид'), ...KINDS.map((k) => filterOption(k, KIND_LABELS[k]))]),
    makeSelect('status', 'Статус', () => [filterOption('', 'Статус'), ...STATUSES.map((s) => filterOption(s, STATUS_LABELS[s]))]),
    makeSelect('tag', 'Тег', () => [filterOption('', 'Тег'), ...withCurrent(state.facets.tags.map((t) => t.name), state.filters.tag).map((name) => filterOption(name, '#' + name))]),
    makeSelect('age', 'Сохранено', () => [filterOption('', 'Сохранено'), ...AGES.map((a) => filterOption(a, AGE_LABELS[a]))]),
    makeSelect('sort', 'Сортировка', () => [filterOption('priority', 'Важное сверху'), filterOption('date', 'По дате')]),
  );
  function syncSelects() {
    for (const [key, { select, optionsFn }] of Object.entries(selects)) {
      select.replaceChildren(...optionsFn());
      select.value = state.filters[key];
    }
    search.value = state.filters.q;
  }

  // summary row and selection bar
  const summary = h('span', {}, '');
  const resetButton = h('button', { class: 'small', type: 'button', onclick: resetFilters }, 'Сбросить фильтры');
  const selectToggle = h('button', { class: 'small', type: 'button', onclick: toggleSelectMode }, state.selectMode ? 'Отмена выбора' : 'Выбрать');
  const summaryRow = h('div', { class: 'summary-row' }, summary, h('span', { class: 'spacer' }), resetButton, selectToggle);

  const selectionCount = h('span', { class: 'count' });
  const doneButton = h('button', { class: 'small', type: 'button', onclick: () => bulk('done') }, 'Отметить просмотренными');
  const deleteButton = h('button', { class: 'small danger', type: 'button', onclick: () => bulk('delete') }, 'Удалить выбранные');
  const selectionBar = h('div', { class: 'selection-bar' }, selectionCount,
    h('button', { class: 'small', type: 'button', onclick: selectAll }, 'Выбрать все на экране'),
    doneButton, deleteButton,
  );

  // order switch: important first / recently added first (also in «Старый вид»)
  const sortButtons = [
    { id: 'priority', icon: '★', label: 'Важное', title: 'Сначала важное, по разделам' },
    { id: 'date', icon: '🕒', label: 'Недавние', title: 'Недавно добавленные — все разделы, новые сверху' },
  ].map((s) => h('button', {
    class: 'small', type: 'button', title: s.title, 'data-sort': s.id, onclick: () => setFilter('sort', s.id),
  }, h('span', { class: 'ico', 'aria-hidden': 'true' }, s.icon), h('span', { class: 'lbl' }, s.label)));
  const sortSwitch = h('div', { class: 'layout-switch sort-switch', role: 'group', 'aria-label': 'Порядок ленты' }, sortButtons);

  // layout switch: groups / tiles / list / compact
  const layoutButtons = LAYOUTS.map((l) => h('button', {
    class: 'small', type: 'button', title: l.label, 'data-layout': l.id, onclick: () => setLayout(l.id),
  }, h('span', { class: 'ico', 'aria-hidden': 'true' }, l.icon), h('span', { class: 'lbl' }, l.label)));
  const layoutSwitch = h('div', { class: 'layout-switch', role: 'group', 'aria-label': 'Вид ленты' }, layoutButtons);
  const groupSelect = h('select', {
    class: 'group-by', 'aria-label': 'Группировать',
    onchange: (ev) => {
      state.groupBy = ev.target.value;
      writePref('gl-group', state.groupBy);
      applyLayout();
    },
  }, Object.entries(GROUP_KEYS).map(([key, label]) => h('option', { value: key }, 'Группы ' + label)));
  groupSelect.value = state.groupBy;
  const backToGroups = h('button', { class: 'small', type: 'button', onclick: () => setFilter(state.groupBy, '') }, '← Все группы');
  const viewBar = h('div', { class: 'view-bar' }, sortSwitch, layoutSwitch, groupSelect, backToGroups);

  const list = h('div', { class: 'list' });
  const notice = h('div');
  const sentinel = h('div', { class: 'sentinel' });
  const more = h('div', { class: 'loading-more', hidden: true }, 'Загружаю…');

  viewBox.replaceChildren(addForm, addError, filterBar, viewBar, summaryRow, selectionBar, list, notice, more, sentinel);

  function refreshChrome() {
    const layout = currentLayout();
    for (const button of layoutButtons) {
      const on = button.getAttribute('data-layout') === state.layout;
      button.classList.toggle('active', on);
      button.setAttribute('aria-pressed', String(on));
    }
    for (const button of sortButtons) {
      const on = button.getAttribute('data-sort') === state.filters.sort;
      button.classList.toggle('active', on);
      button.setAttribute('aria-pressed', String(on));
    }
    layoutSwitch.hidden = state.classic;
    groupSelect.hidden = state.classic || state.layout !== 'groups' || recentFirst();
    backToGroups.hidden = !groupOpened();
    document.body.classList.toggle('wide', layout !== 'list' && layout !== 'classic');
    resetButton.hidden = !hasFilters(state.filters);
    selectionBar.hidden = !state.selectMode;
    selectionCount.textContent = `Выбрано: ${state.selected.size}`;
    doneButton.disabled = deleteButton.disabled = state.selected.size === 0;
    document.body.classList.toggle('selecting', state.selectMode);
    if (ctx.total !== null) {
      summary.textContent = ctx.total === 0 ? '' : `${ctx.total} ${plural(ctx.total, 'запись', 'записи', 'записей')}`
        + (state.filters[state.groupBy] && groupOpened() ? ` · ${groupLabel(state.groupBy, state.filters[state.groupBy])}` : '');
    }
  }

  function showEmptyIfNeeded() {
    notice.replaceChildren();
    if (ctx.total === null || ctx.cards.size > 0 || !ctx.finished) return;
    if (hasFilters(state.filters)) {
      notice.append(h('div', { class: 'empty' },
        h('h2', {}, 'Ничего не нашлось'),
        h('p', { class: 'muted' }, 'Попробуй изменить поиск или фильтры.'),
        h('button', { type: 'button', onclick: resetFilters }, 'Сбросить фильтры'),
      ));
    } else {
      notice.append(h('div', { class: 'empty' },
        h('h2', {}, 'Пока пусто'),
        h('p', { class: 'muted' }, 'Вставь ссылку или текст в поле выше и нажми Enter.'),
        h('p', {}, 'Сохранять можно и кнопкой «Поделиться», и из браузера, и через Telegram-бота — ',
          h('a', { href: '#channels' }, 'как это настроить'), '.'),
      ));
    }
  }

  const hooks = {
    patch: async (item, patch) => {
      try {
        replaceCard(await api(`/api/items/${item.id}`, { method: 'PATCH', body: patch }));
        if (patch.category) refreshMeta();
      } catch (err) { fail(err); }
    },
    reprocess: async (item) => {
      try {
        const data = await api(`/api/items/${item.id}/reprocess`, { method: 'POST' });
        replaceCard(data.item);
        toast('Разбираю заново…');
      } catch (err) { fail(err); }
    },
    remove: (item) => removeItems([item.id]),
    filterTag: (tag) => setFilter('tag', tag),
    filterCategory: (name) => setFilter('category', name),
    onSelect: (item, checked, card) => {
      if (checked) state.selected.add(item.id); else state.selected.delete(item.id);
      card.classList.toggle('selected', checked);
      refreshChrome();
    },
  };

  function addCard(item, { top = false } = {}) {
    const el = renderCard(item, hooks);
    const entry = { item, el };
    ctx.cards.set(item.id, entry);
    if (top) list.prepend(el); else list.append(el);
  }

  // ---------- groups ----------

  function groupValues(key) {
    if (key === 'priority') return ['3', '2', '1'];
    if (key === 'kind') return [...KINDS];
    if (key === 'source') return [...SOURCES];
    const names = [...state.categories];
    for (const c of state.facets.categories) if (!names.includes(c.name)) names.push(c.name);
    return names;
  }

  function groupLabel(key, value) {
    if (key === 'priority') return PRIORITY_LABELS[value] ?? value;
    if (key === 'kind') return KIND_LABELS[value] ?? value;
    if (key === 'source') return SOURCE_LABELS[value] ?? value;
    return value;
  }

  function groupHue(key, value) {
    if (key === 'priority') return PRIORITY_HUES[value] ?? 220;
    if (key === 'kind') return KIND_HUES[value] ?? 220;
    if (key === 'source') return SOURCE_HUES[value] ?? hueOf(value);
    return hueOf(value);
  }

  function renderGroup(key, group) {
    const name = `${key}:${group.value}`;
    const grid = h('div', { class: 'group-grid' });
    for (const item of group.items) {
      if (ctx.cards.has(item.id)) continue;
      const el = renderCard(item, hooks);
      ctx.cards.set(item.id, { item, el });
      grid.append(el);
    }
    const section = h('section', { class: 'group' + (state.collapsed.has(name) ? ' collapsed' : ''), style: `--h:${groupHue(key, group.value)}` });
    const toggle = h('button', {
      class: 'group-toggle', type: 'button', 'aria-expanded': String(!state.collapsed.has(name)), title: 'Свернуть или развернуть',
      onclick: () => {
        const collapsed = !state.collapsed.has(name);
        if (collapsed) state.collapsed.add(name); else state.collapsed.delete(name);
        section.classList.toggle('collapsed', collapsed);
        toggle.setAttribute('aria-expanded', String(!collapsed));
      },
    },
    h('span', { class: 'chev', 'aria-hidden': 'true' }, '▾'),
    h('span', { class: 'group-dot', 'aria-hidden': 'true' }, key === 'source' ? (SOURCE_GLYPHS[group.value] ?? '') : ''),
    h('span', { class: 'group-name' }, groupLabel(key, group.value)),
    h('span', { class: 'group-count' }, String(group.total)));
    const openAll = h('button', { class: 'small group-all', type: 'button', onclick: () => setFilter(key, group.value) },
      group.total > group.items.length ? `Показать все ${group.total} →` : 'Открыть →');
    section.append(h('header', { class: 'group-head' }, toggle, h('span', { class: 'spacer' }), openAll), grid);
    return section;
  }

  async function loadGroups() {
    const gen = ctx.gen;
    const key = state.groupBy;
    ctx.loading = true;
    more.hidden = false;
    try {
      const results = await Promise.all(groupValues(key).map(async (value) => {
        const data = await api('/api/items?' + apiQuery({ ...state.filters, [key]: value }, { limit: GROUP_PREVIEW }));
        return { value, items: data.items, total: data.total };
      }));
      if (!ctx.alive || gen !== ctx.gen) return;
      const groups = results.filter((g) => g.total > 0);
      if (key === 'category' || key === 'source') {
        groups.sort((a, b) => (a.value === OTHER_CATEGORY) - (b.value === OTHER_CATEGORY) || b.total - a.total);
      }
      const sections = groups.map((g) => ({ g, el: renderGroup(key, g) }));
      if (sections.length > 1) {
        list.append(h('nav', { class: 'group-nav', 'aria-label': 'Перейти к группе' }, sections.map(({ g, el }) => h('button', {
          class: 'chip group-chip', type: 'button', style: `--h:${groupHue(key, g.value)}`,
          onclick: () => el.scrollIntoView({ behavior: 'smooth', block: 'start' }),
        }, groupLabel(key, g.value), h('span', { class: 'n' }, String(g.total))))));
      }
      for (const { el } of sections) list.append(el);
      ctx.total = groups.reduce((sum, g) => sum + g.total, 0);
      ctx.loaded = ctx.cards.size;
      ctx.finished = true;
      refreshChrome();
      showEmptyIfNeeded();
    } catch (err) {
      if (!ctx.alive || gen !== ctx.gen) return;
      notice.replaceChildren(h('div', { class: 'empty' },
        h('p', {}, err.message),
        h('button', { type: 'button', onclick: () => loadFirstPage() }, 'Повторить')));
      ctx.finished = true;
    } finally {
      if (gen === ctx.gen) {
        ctx.loading = false;
        more.hidden = true;
      }
    }
  }

  function setLayout(id) {
    if (state.layout === id) return;
    state.layout = id;
    writePref('gl-layout', id);
    applyLayout();
  }

  function applyLayout() {
    refreshChrome();
    loadFirstPage();
  }

  function replaceCard(item) {
    const entry = ctx.cards.get(item.id);
    if (!entry) return;
    const el = renderCard(item, hooks);
    entry.el.replaceWith(el);
    ctx.cards.set(item.id, { item, el });
  }

  async function removeItems(ids) {
    try {
      const data = await api('/api/items/bulk', { method: 'POST', body: { ids, action: 'delete' } });
      for (const id of ids) {
        const entry = ctx.cards.get(id);
        if (!entry) continue;
        entry.el.remove();
        ctx.cards.delete(id);
        state.selected.delete(id);
        ctx.loaded = Math.max(0, ctx.loaded - 1);
        if (ctx.total !== null) ctx.total = Math.max(0, ctx.total - 1);
      }
      refreshChrome();
      showEmptyIfNeeded();
      toast(`В корзину: ${data.count}`, {
        action: {
          label: 'Отменить',
          run: async () => {
            await api('/api/items/bulk', { method: 'POST', body: { ids, action: 'restore' } });
            if (ctx.alive) loadFirstPage(); // the restored cards come back in their places
          },
        },
      });
      refreshMeta();
    } catch (err) { fail(err); }
  }

  async function bulk(action) {
    const ids = [...state.selected];
    if (!ids.length) return;
    if (action === 'delete') {
      await removeItems(ids);
      return;
    }
    try {
      await api('/api/items/bulk', { method: 'POST', body: { ids, action } });
      for (const id of ids) {
        const entry = ctx.cards.get(id);
        if (entry) replaceCard({ ...entry.item, status: action });
      }
      toast(action === 'done' ? 'Отмечено просмотренным' : 'Возвращено в новое');
    } catch (err) { fail(err); }
  }

  function selectAll() {
    for (const id of ctx.cards.keys()) state.selected.add(id);
    for (const entry of ctx.cards.values()) replaceCard(entry.item);
    refreshChrome();
  }

  function toggleSelectMode() {
    state.selectMode = !state.selectMode;
    state.selected.clear();
    selectToggle.textContent = state.selectMode ? 'Отмена выбора' : 'Выбрать';
    for (const entry of [...ctx.cards.values()]) replaceCard(entry.item);
    refreshChrome();
  }

  function applyFilters() {
    syncAddress();
    syncSelects();
    refreshChrome();
    loadFirstPage();
  }

  function setFilter(key, value) {
    if (state.filters[key] === value) return;
    state.filters = { ...state.filters, [key]: value };
    applyFilters();
  }

  function resetFilters() {
    state.filters = { ...defaultFilters(), sort: state.filters.sort };
    applyFilters();
  }

  // counts and the tag list change after saving, deleting or moving records
  function refreshMeta() {
    loadMeta().then(() => { if (ctx.alive) syncSelects(); }).catch(() => {});
  }

  async function onAdd(event) {
    event.preventDefault();
    const text = addInput.value.trim();
    addError.textContent = '';
    if (!text) {
      addError.textContent = 'Нечего сохранять: нужна ссылка или текст';
      return;
    }
    addButton.disabled = true;
    try {
      const data = await api('/api/items', { method: 'POST', body: { text } });
      addInput.value = '';
      if (currentLayout() === 'groups') {
        loadFirstPage(); // the new card lands in its group
        toast(data.duplicate ? 'Уже было в избранном' : 'Сохранено');
        refreshMeta();
        return;
      }
      const existing = ctx.cards.get(data.item.id);
      if (existing) {
        existing.el.remove();
        ctx.cards.delete(data.item.id);
      } else {
        ctx.loaded += 1;
        ctx.total = (ctx.total ?? 0) + 1;
      }
      addCard(data.item, { top: true });
      notice.replaceChildren();
      refreshChrome();
      toast(data.duplicate ? 'Уже было в избранном' : 'Сохранено');
      refreshMeta();
    } catch (err) {
      addError.textContent = err.message;
    } finally {
      addButton.disabled = false;
      addInput.focus();
    }
  }

  async function loadMore() {
    if (ctx.loading || ctx.finished || !ctx.alive || currentLayout() === 'groups') return;
    const gen = ctx.gen;
    ctx.loading = true;
    more.hidden = false;
    try {
      const data = await api('/api/items?' + apiQuery(state.filters, { offset: ctx.loaded }));
      if (!ctx.alive || gen !== ctx.gen) return;
      ctx.total = data.total;
      for (const item of data.items) if (!ctx.cards.has(item.id)) addCard(item);
      ctx.loaded += data.items.length;
      if (data.items.length < PAGE_SIZE || ctx.loaded >= data.total) ctx.finished = true;
      refreshChrome();
      showEmptyIfNeeded();
    } catch (err) {
      if (!ctx.alive || gen !== ctx.gen) return;
      notice.replaceChildren(h('div', { class: 'empty' },
        h('p', {}, err.message),
        h('button', { type: 'button', onclick: () => { notice.replaceChildren(); ctx.finished = false; loadMore(); } }, 'Повторить')));
      ctx.finished = true;
    } finally {
      if (gen === ctx.gen) {
        ctx.loading = false;
        more.hidden = true;
      }
    }
    if (ctx.alive && gen === ctx.gen && !ctx.finished) fillViewport();
  }

  function loadFirstPage() {
    ctx.gen += 1;
    ctx.loading = false;
    list.replaceChildren();
    list.className = 'list list-' + currentLayout() + (currentLayout() === 'groups' ? ' by-' + state.groupBy : '');
    notice.replaceChildren();
    ctx.cards.clear();
    ctx.loaded = 0;
    ctx.total = null;
    ctx.finished = false;
    if (currentLayout() === 'groups') loadGroups(); else loadMore();
  }

  // load the next 50 while the end of the list is close to the screen
  function fillViewport() {
    const rect = sentinel.getBoundingClientRect();
    if (rect.top < window.innerHeight + 400) loadMore();
  }
  const observer = new IntersectionObserver((entries) => {
    if (entries.some((e) => e.isIntersecting)) loadMore();
  }, { rootMargin: '400px' });
  observer.observe(sentinel);

  // cards still being parsed are refreshed until the server is done with them
  const poll = setInterval(async () => {
    const pending = [...ctx.cards.values()].filter((e) => e.item.enrichState === 'pending').slice(0, 10);
    for (const entry of pending) {
      try {
        const fresh = await api(`/api/items/${entry.item.id}`);
        if (!ctx.alive) return;
        if (fresh.enrichState !== 'pending' || fresh.updatedAt !== entry.item.updatedAt) replaceCard(fresh);
      } catch {
        return;
      }
    }
  }, 2500);

  state.stop = () => {
    ctx.alive = false;
    clearInterval(poll);
    clearTimeout(searchTimer);
    observer.disconnect();
    document.body.classList.remove('selecting', 'wide');
  };

  syncSelects();
  refreshChrome();
  loadFirstPage();
}

// ---------- cleanup view ----------

async function renderCleanup() {
  const candidates = await api('/api/cleanup');
  const chosen = new Set(candidates.map((c) => c.item.id));

  const root = h('div');
  viewBox.replaceChildren(root);

  function draw() {
    root.replaceChildren();
    root.append(h('div', { class: 'page-head' }, h('h1', {}, 'Почистить')));
    if (!candidates.length) {
      root.append(h('div', { class: 'empty' }, h('h2', {}, 'Чистить нечего'),
        h('p', { class: 'muted' }, 'Просмотренное старше 90 дней, новости старше 30 дней и «Когда-нибудь» старше 60 дней появятся здесь.')));
      return;
    }
    root.append(h('p', { class: 'muted' }, 'Эти записи давно лежат и, скорее всего, уже не нужны. Сама система ничего не удаляет: сними галочки с того, что оставить, и удали остальное — оно уйдёт в корзину.'));
    const removeButton = h('button', { class: 'danger', type: 'button', disabled: chosen.size === 0, onclick: removeChosen }, 'Удалить всё отмеченное');
    root.append(h('div', { class: 'page-head' },
      h('span', { class: 'muted' }, `Отмечено ${chosen.size} из ${candidates.length}`),
      h('span', { style: 'flex:1' }),
      h('button', { class: 'small', type: 'button', onclick: () => { if (chosen.size === candidates.length) chosen.clear(); else candidates.forEach((c) => chosen.add(c.item.id)); draw(); } },
        chosen.size === candidates.length ? 'Снять все' : 'Отметить все'),
      removeButton,
    ));
    const panel = h('div', { class: 'panel' });
    for (const { item, reason } of candidates) {
      panel.append(h('label', { class: 'row-item' },
        h('input', { type: 'checkbox', checked: chosen.has(item.id), onchange: (ev) => { if (ev.target.checked) chosen.add(item.id); else chosen.delete(item.id); draw(); } }),
        h('div', { class: 'grow' },
          h('div', { class: 'row-title' }, item.title || item.url),
          h('div', { class: 'row-sub' }, [SOURCE_LABELS[item.source], item.category, `сохранено ${formatDate(item.bumpedAt || item.createdAt)}`].filter(Boolean).join(' · ')),
          h('div', { class: 'reason' }, reason),
        ),
      ));
    }
    root.append(panel);
  }

  async function removeChosen() {
    const ids = [...chosen];
    if (!ids.length) return;
    try {
      const data = await api('/api/items/bulk', { method: 'POST', body: { ids, action: 'delete' } });
      toast(`В корзину: ${data.count}`, {
        action: { label: 'Отменить', run: async () => { await api('/api/items/bulk', { method: 'POST', body: { ids, action: 'restore' } }); render(); } },
      });
      render();
    } catch (err) { fail(err); }
  }

  draw();
}

// ---------- trash view ----------

async function renderTrash() {
  const root = h('div');
  const list = h('div', { class: 'panel' });
  const more = h('button', { type: 'button', hidden: true }, 'Показать ещё');
  const emptyButton = h('button', { class: 'danger', type: 'button', onclick: emptyTrash }, 'Очистить корзину');
  const head = h('div', { class: 'page-head' }, h('h1', {}, 'Корзина'), emptyButton);
  const hint = h('p', { class: 'muted' }, 'Удалённое лежит здесь 30 дней, потом исчезает само. Отсюда запись можно вернуть.');
  const empty = h('div', { class: 'empty', hidden: true }, h('h2', {}, 'Корзина пуста'));
  root.append(head, hint, list, more, empty);
  viewBox.replaceChildren(root);

  let loaded = 0;
  let total = 0;

  function sync() {
    const none = total === 0;
    empty.hidden = !none;
    list.hidden = none;
    emptyButton.hidden = none;
    hint.hidden = none;
    more.hidden = loaded >= total;
  }

  async function loadPage() {
    const data = await api('/api/items?' + apiQuery({ ...defaultFilters(), sort: 'date' }, { trash: true, offset: loaded }));
    total = data.total;
    for (const item of data.items) {
      const row = h('div', { class: 'row-item' },
        h('div', { class: 'grow' },
          h('div', { class: 'row-title' }, item.title || item.url),
          h('div', { class: 'row-sub' }, [SOURCE_LABELS[item.source], domainOf(item.url), item.deletedAt ? `удалено ${formatDate(item.deletedAt)}` : ''].filter(Boolean).join(' · ')),
        ),
        h('div', { class: 'actions' }, h('button', {
          class: 'small', type: 'button',
          onclick: async () => {
            try {
              await api('/api/items/bulk', { method: 'POST', body: { ids: [item.id], action: 'restore' } });
              row.remove();
              loaded -= 1; total -= 1;
              sync();
              toast('Восстановлено');
            } catch (err) { fail(err); }
          },
        }, 'Восстановить')),
      );
      list.append(row);
    }
    loaded += data.items.length;
    sync();
  }

  async function emptyTrash() {
    if (!confirm(`Удалить из корзины всё навсегда (${total})? Это нельзя отменить.`)) return;
    try {
      const data = await api('/api/trash', { method: 'DELETE' });
      toast(`Корзина очищена: ${data.count}`);
      renderTrash();
    } catch (err) { fail(err); }
  }

  more.addEventListener('click', () => loadPage().catch(fail));
  await loadPage();
}

// ---------- categories view ----------

async function renderCategories() {
  await loadMeta();
  const root = h('div');
  viewBox.replaceChildren(root);

  const count = (name) => state.facets.categories.find((c) => c.name === name)?.count ?? 0;

  async function run(request, okMessage) {
    try {
      state.categories = await request();
      if (okMessage) toast(okMessage);
      await loadMeta();
      draw();
    } catch (err) { fail(err); }
  }

  function draw() {
    root.replaceChildren(h('div', { class: 'page-head' }, h('h1', {}, 'Разделы')));
    const nameInput = h('input', { type: 'text', placeholder: 'Новый раздел', 'aria-label': 'Название нового раздела', maxlength: '60' });
    root.append(h('form', {
      class: 'add-form',
      onsubmit: (ev) => {
        ev.preventDefault();
        const name = nameInput.value.trim();
        if (!name) return;
        run(() => api('/api/categories', { method: 'POST', body: { name } }), 'Раздел добавлен');
      },
    }, nameInput, h('button', { class: 'primary', type: 'submit' }, 'Добавить')));

    const panel = h('div', { class: 'panel' });
    for (const name of state.categories) {
      const row = h('div', { class: 'row-item' });
      const label = h('div', { class: 'grow' }, h('div', { class: 'row-title' }, name),
        h('div', { class: 'row-sub' }, `${count(name)} ${plural(count(name), 'запись', 'записи', 'записей')}`));
      row.append(label);
      if (name !== OTHER_CATEGORY) {
        row.append(h('div', { class: 'actions' },
          h('button', { class: 'small', type: 'button', onclick: () => startRename(row, name) }, 'Переименовать'),
          h('button', {
            class: 'small danger', type: 'button',
            onclick: () => {
              if (!confirm(`Удалить раздел «${name}»? Его записи перейдут в «${OTHER_CATEGORY}».`)) return;
              run(() => api(`/api/categories/${encodeURIComponent(name)}`, { method: 'DELETE' }), 'Раздел удалён');
            },
          }, 'Удалить'),
        ));
      } else {
        row.append(h('span', { class: 'row-sub' }, 'основной, не удаляется'));
      }
      panel.append(row);
    }
    root.append(panel);
  }

  function startRename(row, name) {
    const input = h('input', { type: 'text', 'aria-label': 'Новое название', maxlength: '60' });
    input.value = name;
    const save = () => {
      const next = input.value.trim();
      if (!next || next === name) { draw(); return; }
      run(() => api(`/api/categories/${encodeURIComponent(name)}`, { method: 'PATCH', body: { name: next } }), 'Раздел переименован');
    };
    input.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') save(); if (ev.key === 'Escape') draw(); });
    row.replaceChildren(
      input,
      h('div', { class: 'actions' },
        h('button', { class: 'small primary', type: 'button', onclick: save }, 'Сохранить'),
        h('button', { class: 'small', type: 'button', onclick: draw }, 'Отмена')),
    );
    input.focus();
    input.select();
  }

  draw();
}

// ---------- channels view ----------

function copyField(text) {
  const input = h('input', { type: 'text', readonly: true, 'aria-label': 'Значение для копирования' });
  input.value = text;
  input.addEventListener('focus', () => input.select());
  const button = h('button', {
    class: 'small', type: 'button',
    onclick: async () => {
      try {
        await navigator.clipboard.writeText(text);
      } catch {
        input.select();
        document.execCommand('copy');
      }
      toast('Скопировано');
    },
  }, 'Скопировать');
  return h('div', { class: 'copy-field' }, input, button);
}

async function renderChannels() {
  const info = await api('/api/channels');
  const root = h('div');
  root.append(h('div', { class: 'page-head' }, h('h1', {}, 'Каналы')),
    h('p', { class: 'muted' }, 'Все способы добавить ссылку или новость в одно касание. Ничего вводить вручную не нужно: ссылка и/или текст, остальное система разберёт сама.'));

  // 1. bookmarklet
  const bookmarklet = h('a', { class: 'bookmarklet', href: '#', draggable: 'true', title: 'Перетащи на панель закладок' }, '★ В GreatLinks');
  bookmarklet.setAttribute('href', info.bookmarklet);
  bookmarklet.addEventListener('click', (ev) => { ev.preventDefault(); toast('Перетащи кнопку на панель закладок, а не нажимай здесь'); });
  root.append(h('section', { class: 'panel' },
    h('h2', {}, 'Кнопка в браузере (компьютер)'),
    h('p', {}, 'Перетащи кнопку на панель закладок. Потом на любой странице один клик по ней сохраняет страницу и показывает «Сохранено».'),
    h('p', {}, bookmarklet),
    h('p', { class: 'muted' }, 'Панели закладок не видно? В Chrome: Ctrl/⌘ + Shift + B.')));

  // 2. PWA
  const installButton = h('button', {
    class: 'primary', type: 'button', hidden: !state.installPrompt,
    onclick: async () => {
      if (!state.installPrompt) return;
      state.installPrompt.prompt();
      await state.installPrompt.userChoice.catch(() => {});
      state.installPrompt = null;
      installButton.hidden = true;
    },
  }, 'Установить приложение');
  root.append(h('section', { class: 'panel' },
    h('h2', {}, 'Приложение на телефоне и компьютере'),
    h('p', {}, 'Установи GreatLinks как приложение: он появится в меню «Поделиться» (Android и Chrome на компьютере), а лента будет открываться и без сети.'),
    h('p', {}, installButton),
    h('ul', {},
      h('li', {}, 'Android (Chrome): меню ⋮ → «Установить приложение». Дальше в любом приложении: «Поделиться» → GreatLinks.'),
      h('li', {}, 'Компьютер (Chrome, Edge): значок установки в адресной строке.'),
      h('li', {}, 'iPhone (Safari): «Поделиться» → «На экран „Домой“». Сохранять с iPhone удобнее Командой — см. ниже.'))));

  // 3. iOS Shortcut
  root.append(h('section', { class: 'panel' },
    h('h2', {}, 'Команда iOS («Поделиться» на iPhone)'),
    h('p', {}, 'Один раз собери команду в приложении «Команды», и в меню «Поделиться» появится пункт «В GreatLinks».'),
    h('ol', {},
      h('li', {}, 'Приложение «Команды» → «+» (новая команда), назови её «В GreatLinks».'),
      h('li', {}, 'Кнопка ⓘ → включи «Показывать в меню „Поделиться“», типы оставь «URL» и «Текст».'),
      h('li', {}, 'Добавь действие «Получить содержимое URL» и впиши в поле URL:'),
    ),
    copyField(info.captureUrl),
    h('ol', { start: '4' },
      h('li', {}, 'Раскрой «Показать больше». Метод: POST.'),
      h('li', {}, 'Заголовки → «Добавить заголовок»: ключ Authorization, значение:'),
    ),
    copyField('Bearer ' + info.captureToken),
    h('ol', { start: '6' },
      h('li', {}, 'Тело запроса: «JSON». Добавь поле «Текст» с именем text и значением — переменная «Вход команды» («Ввод команды»). Ещё одно поле «Текст»: via = shortcut.'),
      h('li', {}, 'Готово: в Safari, Instagram или любом приложении «Поделиться» → «В GreatLinks».'),
    ),
    h('p', { class: 'muted' }, 'Тот же адрес и токен подойдут для любых своих скриптов: POST на этот адрес с заголовком Authorization и телом {"url": "…"} или {"text": "…"}.')));

  // 4. token
  const tokenPanel = h('section', { class: 'panel' },
    h('h2', {}, 'Личный токен'),
    h('p', {}, 'Токен позволяет только добавлять записи: прочитать или удалить избранное им нельзя. Если он утёк — перевыпусти, а Команду и букмарклет обнови.'),
    copyField(info.captureToken),
    h('button', {
      class: 'danger', type: 'button',
      onclick: async () => {
        if (!confirm('Перевыпустить токен? Команда iOS и букмарклет со старым токеном перестанут работать, их нужно будет обновить.')) return;
        try {
          await api('/api/channels/rotate-token', { method: 'POST' });
          toast('Токен перевыпущен — обнови Команду и букмарклет');
          renderChannels();
        } catch (err) { fail(err); }
      },
    }, 'Перевыпустить токен'));
  root.append(tokenPanel);

  // 5. Telegram
  const tg = info.telegram;
  const link = telegramLink(tg);
  const telegram = h('section', { class: 'panel' }, h('h2', {}, 'Telegram-бот'));
  if (!tg.enabled) {
    telegram.append(h('p', {}, h('span', { class: 'badge-off' }, 'Бот выключен'), ' — впиши ', h('code', {}, 'TELEGRAM_BOT_TOKEN'), ' в настройки сервера (секреты репозитория на GitHub).'));
  } else if (tg.ownerLinked) {
    telegram.append(h('p', {}, h('span', { class: 'badge-ok' }, 'Бот работает и привязан к тебе'), tg.botUsername ? ` (@${tg.botUsername})` : '', '.'),
      h('p', { class: 'muted' }, 'Пересылай боту ссылки, посты и просто текст — он сохранит всё без команд и ответит «Сохранено».'));
  } else {
    telegram.append(h('p', {}, h('span', { class: 'badge-off' }, 'Бот включён, но ещё не привязан'), tg.botUsername ? ` (@${tg.botUsername})` : '', '. Бот принимает сообщения только от владельца.'));
    if (link) telegram.append(h('p', {}, h('a', { class: 'button', href: link, target: '_blank', rel: 'noopener noreferrer' }, 'Привязать в Telegram')));
    telegram.append(h('p', { class: 'muted' }, 'Или отправь боту сообщение с кодом привязки:'), copyField(`/start ${tg.pairCode}`));
  }
  root.append(telegram);

  viewBox.replaceChildren(root);
}

// ---------- routing ----------

function currentView() {
  const name = location.hash.replace(/^#/, '');
  return VIEWS.includes(name) ? name : 'feed';
}

async function render() {
  state.stop?.();
  state.stop = null;
  const view = currentView();
  for (const link of document.querySelectorAll('#nav a')) link.classList.toggle('active', link.dataset.view === view);
  window.scrollTo(0, 0);
  try {
    if (view === 'feed') {
      viewBox.replaceChildren(h('p', { class: 'muted' }, 'Загружаю…'));
      await loadMeta().catch(() => {});
      renderFeed();
    } else if (view === 'cleanup') await renderCleanup();
    else if (view === 'trash') await renderTrash();
    else if (view === 'categories') await renderCategories();
    else if (view === 'channels') await renderChannels();
  } catch (err) {
    viewBox.replaceChildren(h('div', { class: 'empty' }, h('p', {}, err.message), h('button', { type: 'button', onclick: render }, 'Повторить')));
  }
}

// ---------- start ----------

window.addEventListener('hashchange', render);
window.addEventListener('online', render);
window.addEventListener('beforeinstallprompt', (ev) => { ev.preventDefault(); state.installPrompt = ev; });

// «Старый вид / Новый вид»: the feed as it was before the card layouts, kept on request
const uiToggle = document.getElementById('ui-toggle');
function syncUiToggle() {
  if (!uiToggle) return;
  uiToggle.textContent = state.classic ? 'Новый вид' : 'Старый вид';
  uiToggle.title = state.classic ? 'Включить карточки и группы' : 'Вернуть прежний вид ленты';
}
uiToggle?.addEventListener('click', () => {
  state.classic = !state.classic;
  writePref('gl-ui', state.classic ? 'classic' : 'new');
  syncUiToggle();
  if (currentView() === 'feed') render(); else location.hash = '#feed';
});
syncUiToggle();

document.getElementById('logout').addEventListener('click', async () => {
  try { await api('/api/logout', { method: 'POST' }); } catch { /* offline: the token is dropped here anyway */ }
  setToken('');
  // the saved list belongs to the signed-in owner: drop it with the session
  if ('caches' in window) await caches.keys().then((keys) => Promise.all(keys.map((key) => caches.delete(key)))).catch(() => {});
  location.href = 'login.html';
});

if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});

render();
