# GreatLinks — единое избранное

Ссылки и новости из Telegram, Instagram, YouTube и любых сайтов в одном месте: сами встают в раздел с приоритетом, старое легко выбросить.

- **Сайт:** https://nksm-test.github.io/my-favorite-links/ (GitHub Pages, папка `web/`)
- **Сервер:** PHP + SQLite на хостинге reg.ru (папка `api/`), адрес задан в `web/config.js`

## Как устроено

```
браузер ──► nksm-test.github.io/my-favorite-links  (web/: страницы, стили, скрипты)
        └─► API_BASE (api/index.php)  ──►  ../greatlinks-data/greatlinks.db
```

Вход по паролю выдаёт токен, браузер хранит его и шлёт в заголовке `x-gl-token`.
Сервер отвечает только сайту из `ALLOWED_ORIGINS` (CORS). Пароль, токен бота и ключ Jev хранятся
в секретах репозитория и попадают на хостинг в `greatlinks-data/config.php` — вне папки сайта.

Разбор записи (загрузка страницы, раздел, приоритет) идёт сразу после ответа на запрос.
Telegram-бот работает через webhook: адрес регистрируется сам при открытии страницы «Каналы».

## Публикация

- `web/` → GitHub Pages: workflow «Сайт на GitHub Pages» при каждом изменении в `web/`.
- `api/` → reg.ru по FTP: workflow «Сервер на reg.ru». Нужные секреты перечислены в начале
  `.github/workflows/deploy-api.yml`.

На хостинге:

1. Поддомен для сервера с PHP 8.1 или новее и бесплатным SSL (Let's Encrypt).
2. Папка `www/greatlinks-data/` рядом с папкой сайта; туда один раз кладётся база `greatlinks.db`
   (её копия с Мака: `data/greatlinks.db`). Без базы сервер создаст пустую.

Проверка сервера: `GET /api/health`.
