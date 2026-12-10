// Pure helpers for the texts the interface shows. No DOM here, so they are unit-tested.

const MONTHS = ['янв.', 'фев.', 'мар.', 'апр.', 'мая', 'июн.', 'июл.', 'авг.', 'сент.', 'окт.', 'нояб.', 'дек.'];

export const PRIORITY_LABELS = { 3: 'Важно', 2: 'Обычное', 1: 'Когда-нибудь' };

export const SOURCE_LABELS = {
  telegram: 'Telegram', instagram: 'Instagram', youtube: 'YouTube', x: 'X', vk: 'ВКонтакте',
  tiktok: 'TikTok', reddit: 'Reddit', habr: 'Хабр', web: 'Сайт',
};

export const KIND_LABELS = { link: 'Ссылка', news: 'Новость', video: 'Видео', post: 'Пост' };

export const STATUS_LABELS = { new: 'Новое', done: 'Просмотрено' };

export const AGE_LABELS = { week: 'За неделю', month: 'За месяц', older3m: 'Старше 3 месяцев' };

export function priorityLabel(priority) {
  return PRIORITY_LABELS[priority] ?? '';
}

function startOfDay(date) {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate());
}

const two = (n) => String(n).padStart(2, '0');

/** «сегодня, 12:05», «вчера», «5 дн. назад», «1 нояб.», «30 дек. 2025». */
export function formatDate(iso, now = new Date()) {
  const date = new Date(iso);
  if (!iso || Number.isNaN(date.getTime())) return '';
  const days = Math.round((startOfDay(now).getTime() - startOfDay(date).getTime()) / 86400000);
  if (days <= 0) return `сегодня, ${two(date.getHours())}:${two(date.getMinutes())}`;
  if (days === 1) return 'вчера';
  if (days < 7) return `${days} дн. назад`;
  const label = `${date.getDate()} ${MONTHS[date.getMonth()]}`;
  return date.getFullYear() === now.getFullYear() ? label : `${label} ${date.getFullYear()}`;
}

/** Collapses whitespace and cuts to `max` characters at a word edge, adding «…». */
export function truncate(text, max) {
  const clean = String(text ?? '').replace(/\s+/g, ' ').trim();
  if (clean.length <= max) return clean;
  const head = clean.slice(0, max - 1);
  const space = head.lastIndexOf(' ');
  return (space > max * 0.6 ? head.slice(0, space) : head).trimEnd() + '…';
}

/** Host without `www.`; empty string when there is no usable address. */
export function domainOf(url) {
  if (!url) return '';
  try {
    return new URL(url).hostname.replace(/^www\./i, '').toLowerCase();
  } catch {
    return '';
  }
}

/** Deep link that pairs the Telegram bot with the owner; empty when the bot has no name yet. */
export function telegramLink(info) {
  if (!info || !info.botUsername) return '';
  return `https://t.me/${info.botUsername}?start=${encodeURIComponent(info.pairCode ?? '')}`;
}

// ---------- what a card shows ----------

/** The page preview of t.me profile pages: the same Telegram logo for every saved message. */
const TELEGRAM_LOGO = /^https?:\/\/telegram\.org\/img\/t_logo/i;
/** Texts a site returns for any of its pages, so they say nothing about the record. */
const GENERIC_DESCRIPTIONS = [
  /^You can contact @\w+ right away\.?$/i,
  /^Смотрите любимые видео, слушайте любимые песни/i,
];
const GENERIC_TITLES = [/^Telegram(: Contact @\w+)?$/i, /^- YouTube$/i, /^YouTube$/i, /^Instagram(: (пост|рилс|reels?|post))?$/i];
/** `[photo]`, `[link: Title]`, `[file: name]`… at the start of a message exported from Telegram. */
const MEDIA_MARK = /^\[(photo|video|file|link|media|contact|voice message|video message|audio|sticker|gif|poll|location)(?::\s*([^\]]*))?\]\s*/i;

export const MEDIA_LABELS = {
  photo: 'Фото', video: 'Видео', file: 'Файл', link: 'Ссылка', media: 'Медиа', contact: 'Контакт',
  'voice message': 'Голосовое', 'video message': 'Видеосообщение', audio: 'Аудио', sticker: 'Стикер',
  gif: 'GIF', poll: 'Опрос', location: 'Место',
};

/** Id of a YouTube video in any of its address forms; empty when the address is not a video. */
export function youtubeId(url) {
  if (!url) return '';
  try {
    const u = new URL(url);
    const host = u.hostname.replace(/^(www\.|m\.)/i, '').toLowerCase();
    let id = '';
    if (host === 'youtu.be') id = u.pathname.slice(1).split('/')[0];
    else if (host === 'youtube.com' || host === 'music.youtube.com') {
      id = u.searchParams.get('v') ?? '';
      const m = u.pathname.match(/^\/(shorts|embed|live)\/([^/]+)/);
      if (!id && m) id = m[2];
    }
    return /^[\w-]{6,20}$/.test(id) ? id : '';
  } catch {
    return '';
  }
}

/**
 * Title, text, picture and link a card shows. Records imported from Telegram «Избранное» carry the
 * profile page of the chat as their preview («Ivan Morozov», the Telegram logo) and the message itself
 * in the note; here the message becomes the card's title and text. Nothing is changed in the record.
 */
export function cardContent(item) {
  let title = String(item.title ?? '').trim();
  let description = String(item.description ?? '').trim();
  let image = item.image || null;
  let note = String(item.note ?? '').trim();
  let link = item.url || null;
  let media = '';

  if (image && TELEGRAM_LOGO.test(image)) image = null;
  const genericDescription = GENERIC_DESCRIPTIONS.some((re) => re.test(description));
  if (genericDescription) description = '';
  // the profile page names the chat owner: the title says nothing about the message either
  const genericTitle = !title || title === item.url || GENERIC_TITLES.some((re) => re.test(title))
    || (genericDescription && item.source === 'telegram');

  if (genericTitle && note) {
    let rest = note;
    let markTitle = '';
    const mark = rest.match(MEDIA_MARK);
    if (mark) {
      media = mark[1].toLowerCase();
      markTitle = (mark[2] ?? '').trim();
      rest = rest.slice(mark[0].length);
      if (media === 'link') {
        const url = rest.match(/^(https?:\/\/\S+)/);
        if (url) {
          if (!item.url || /^https?:\/\/t\.me\//i.test(item.url)) link = url[1];
          rest = rest.slice(url[0].length);
        }
      }
    }
    const lines = rest.split('\n').map((line) => line.trim()).filter(Boolean);
    // a lone address in the note is the link of the record
    if (!markTitle && lines.length && /^https?:\/\/\S+$/.test(lines[0])) {
      if (!item.url || /^https?:\/\/t\.me\//i.test(item.url)) link = lines[0];
      markTitle = domainOf(lines.shift());
    }
    title = markTitle || lines.shift() || (media ? `${MEDIA_LABELS[media] ?? media} без подписи` : title);
    description = lines.join('\n');
    note = '';
  } else if (genericTitle && /YouTube$/i.test(title)) {
    title = 'Видео на YouTube';
  }
  if (!title) title = item.url || 'Без названия';

  if (!image) {
    const video = youtubeId(link) || youtubeId(item.url);
    if (video) image = `https://i.ytimg.com/vi/${video}/hqdefault.jpg`;
  }
  return { title, description, image, note, link, media, cleaned: genericTitle || genericDescription };
}
