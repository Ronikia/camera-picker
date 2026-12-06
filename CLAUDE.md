# CLAUDE.md

## Проект

Веб-каталог фотокамер и объективов. Главная идея — подбор техники «под случай»
(сценарии съёмки: portrait, landscape, street, sport, wildlife, event, video, travel, macro, astro)
и совместимость объективов с камерами по байонету. Данные собираются с помощью ИИ
и загружаются JSON-файлами через валидирующий импорт.

Владелец — разработчик среднего уровня: ключевые решения объяснять кратко, без воды.

## Стек (не менять без согласия владельца)

- Фронтенд: чистый HTML + CSS + JS (без фреймворков и сборщиков), `fetch` к API.
- Бэкенд: PHP 8.2+ (локально 8.5), простой REST API (JSON), без фреймворков. Composer, PSR-4 `App\` → `src/`.
- БД: PostgreSQL, только PDO с подготовленными запросами. Поиск средствами PostgreSQL (`pg_trgm`, FTS).
- Зависимости: `vlucas/phpdotenv`, `opis/json-schema`; dev: `phpunit/phpunit`.
- Окружение: Ubuntu в WSL, Postgres нативно через apt (без Docker).

## Структура

```
public/              веб-корень: index.php (фронт-контроллер и router для php -S), index.html, css/, js/, img/
src/Database.php     единственное место создания PDO
src/Http/            Router, JsonResponse, HttpException (ошибки 4xx для клиента), QueryParams (валидация query)
src/Controller/      разбор и валидация параметров запроса → вызов репозитория → JsonResponse
src/Repository/      весь SQL; NUMERIC из PDO приводить к float при выдаче
src/Import/          SchemaValidator (JSON Schema) + CatalogImporter (смысловые проверки, upsert)
src/Scoring/         CameraMatcher, LensMatcher (процент соответствия сценарию) + MatchRecalculator (пишет в БД)
config/bootstrap.php автозагрузка + .env; подключается вебом и всеми скриптами
database/migrations/ NNN_name.sql, применяются по порядку имён скриптом scripts/migrate.php
database/seeds/      тестовые данные в формате импорта
data/schema/         catalog.schema.json (формат импорта) и example.json
data/import/         JSON от ИИ для импорта
scripts/             migrate.php, import.php, recalc-match.php
tests/               PHPUnit
deploy/              конфиг nginx (за Cloudflare), deploy.sh (обновление на сервере), backup.sh (pg_dump)
docs/                development.md (запуск, API, команды), frontend-markup.md (разметка для JS), import-format.md,
                     deploy.md (выкладка на VPS: Ubuntu 24.04, PHP 8.3, без UDP), roadmap.md
```

## Команды

```bash
composer serve                          # dev-сервер http://localhost:8000
composer migrate                        # применить новые миграции
composer migrate -- --status
composer seed                           # загрузить database/seeds/
php scripts/import.php [--dry-run] [--force] <file|dir> ...
php scripts/recalc-match.php            # после правки весов в CameraMatcher / LensMatcher
composer test
PGPASSWORD=dev_password psql -h 127.0.0.1 -U camera_catalog camera_catalog   # консоль БД
```

## Модель данных (кратко)

`brands`, `mounts`, `sensor_formats` (справочник с crop_factor), `cameras`, `lenses`, `use_cases`,
`camera_use_cases` / `lens_use_cases` (оценка ИИ `score` 1–5).

- `camera_use_cases.match` (0–100) — расчётный процент соответствия: 60% оценки ИИ + 40% характеристик,
  без оценки ИИ — только характеристики. Строка есть для каждой пары камера × сценарий (`score` может быть NULL).
  Пересчёт: `MatchRecalculator` — автоматически в import.php (та же транзакция) и `scripts/recalc-match.php`.
  «Подходит сценарию» = `match >= CameraMatcher::RELEVANT_MIN` (60).
- `lens_use_cases.match` — то же для объективов (`LensMatcher`, порог `LensMatcher::RELEVANT_MIN`);
  главный фактор — эквивалентное фокусное (фокусное × кроп `designed_for_format`).

- Естественные ключи: brand/mount/use_case — `slug`; camera — `(brand_id, slug)`; lens — `(brand_id, mount_id, slug)`.
- `body_type`: mirrorless | dslr | rangefinder | compact. У компакта `mount_id IS NULL` (CHECK). `system_type` байонета должен совпадать с `body_type` камеры (проверяет импорт).
- Объектив: `focal_min_mm = focal_max_mm` у фикса; `aperture_wide/tele` — f-число на концах; `designed_for_format` — для совместимости/кропа; `filter_mm` NUMERIC(4,1) (бывает 40.5).
- У основных таблиц: `source_url`, `verified`, `created_at`, `updated_at` (триггер `set_updated_at`).
- `price_usd` — цена на старте продаж, целое. Деньги и характеристики — `INTEGER`/`NUMERIC`, не float.

## Импорт (важные правила)

- Поле отсутствует в JSON → не трогаем; `null` → очищаем. `use_cases` заменяют набор целиком.
- `verified = true` не перезаписывается без `--force`; изменение импортом сбрасывает `verified` в false.
- Файл импортируется в одной транзакции; любая ошибка → файл не пишется. Ошибки с путём `cameras[3].weight_g`.
- При добавлении поля в БД: миграция + `catalog.schema.json` + `*_COLUMNS` в CatalogImporter + docs/import-format.md.

## Правила кода

- Код, имена, сообщения API/CLI — на английском. Комментарии в коде и объяснения владельцу — на русском.
- `declare(strict_types=1);`, `final` классы, типизированные свойства и сигнатуры.
- Только подготовленные запросы. Имена колонок/таблиц в SQL — только из whitelist-констант в коде, никогда из ввода.
- Все входные параметры API валидировать в контроллере (whitelist значений, слаги по regex, лимиты); ошибка → `HttpException(400)`.
- Клиенту не отдавать детали исключений (только при `APP_DEBUG=1`); 500 → `error_log`.
- Фронтенд: вывод данных только через `textContent` / `createElement`, без `innerHTML` с данными (DOM-код пишет владелец, см. ниже).
- Схема БД меняется только новой миграцией; старые миграции не редактировать после коммита.
- Не делать лишнего сверх задачи; идеи на будущее — в `docs/roadmap.md`.

## Фронтенд: DOM пишет владелец (учебная практика)

Владелец учится и всю работу с DOM API делает **сам**: поиск/создание элементов, рендер списков и карточек,
обработчики событий, формы и фильтры на странице (`public/js/`).

- Не писать и не править DOM-код в `public/js/`, даже «чтобы проверить» — только по прямой просьбе.
- Можно: бэкенд, API, SQL, импорт; описывать контракт API (эндпоинты, параметры, формат JSON);
  `public/js/api.js` — функции запросов к API без работы с DOM.
- Когда владелец просит подсказку — давать подсказку, а не готовое решение: направление, нужные методы
  DOM API, на что обратить внимание, вопрос-наводку. Готовый код — только если явно попросит.
- Ревью его JS — по просьбе: ошибки, безопасность (вывод через `textContent`, не `innerHTML` с данными),
  понятность; объяснять почему, а не переписывать за него.

## Порядок работы

Сначала план и уточняющие вопросы, код — после «ок». Работать поэтапно: после шага кратко сказать,
что сделано и как проверить. Изменения схемы БД показывать до создания миграции.
