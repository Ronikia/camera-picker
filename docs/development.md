# Разработка: запуск, API, команды

## Локальная установка (Ubuntu / WSL)

```bash
# 1. Системные пакеты
sudo apt update
sudo apt install -y php-cli php-pgsql php-mbstring composer postgresql postgresql-contrib
sudo systemctl enable --now postgresql

# 2. База данных и пользователь (пароль замените на свой)
sudo -u postgres psql -c "CREATE ROLE camera_catalog LOGIN PASSWORD 'dev_password';"
sudo -u postgres createdb -O camera_catalog camera_catalog
sudo -u postgres psql -d camera_catalog -c "CREATE EXTENSION IF NOT EXISTS pg_trgm;"

# 3. Проект
composer install
cp .env.example .env          # затем впишите DB_PASSWORD
composer migrate              # создать таблицы
composer seed                 # тестовые данные
```

## Запуск

```bash
composer serve                # http://localhost:8000
```

Из Windows сайт открывается по тому же адресу: WSL пробрасывает localhost.

Проверка API:

```bash
curl 'http://localhost:8000/api/cameras?type=mirrorless&sensor=full_frame'
```

## API

### `GET /api/use-cases`

Сценарии съёмки по порядку:

```json
{ "data": [ { "slug": "portrait", "name": "Портрет", "description": "Боке, светосила, глаз-АФ", "cameras_count": 91 } ] }
```

`cameras_count` — сколько камер подходит сценарию (соответствие ≥ 60%).

### `GET /api/cameras`

| Параметр | Пример | |
|---|---|---|
| `use_case` | `portrait` | только камеры, подходящие сценарию (≥ 60%), по убыванию соответствия |
| `brand` | `sony` | слаг бренда |
| `mount` | `sony-e,canon-rf` | слаги байонетов через запятую (любой из) |
| `type` | `mirrorless,dslr` | `mirrorless` \| `dslr` \| `rangefinder` \| `compact`, через запятую |
| `sensor` | `full_frame,aps_c` | `medium_format` \| `full_frame` \| `aps_c` (вместе с APS-C Canon) \| `m43` \| `one_inch`, через запятую |
| `price_min`, `price_max` | `800`, `2500` | бюджет в USD; камеры без цены при заданном бюджете не показываются |
| `lens` | `sony:sony-e:fe-85-f1-8` | `бренд:байонет:slug` объектива — только камеры, принимающие его без переходников (свой байонет; камеры Canon EF-S принимают и EF). Компакты не попадают. Неизвестный объектив — 400 |
| `limit`, `offset` | `20`, `40` | пагинация, `limit` ≤ 100 |

Ответ имеет вид `{ "data": [...], "meta": { "total", "limit", "offset" } }`, ошибка возвращается как `{ "error": { "status", "message" } }`.

У каждой камеры есть поле `match` — процент соответствия сценарию (0–100), или `null`, если `use_case` не задан.
Как он считается: `src/Scoring/CameraMatcher.php` (веса по сценариям в константе `WEIGHTS`).

С `lens` у каждой камеры добавляется `compatibility` — та же структура, что у объективов при `camera`
(`via: "native"`, `crop_mode`, `megapixels_on_camera`, `focal_on_camera_min_mm`, `focal_on_camera_max_mm`);
расчёт — `src/Scoring/LensFit.php`. Без `lens` поля `compatibility` у камер нет. Фильтр работает и в `/api/cameras/facets`.

### `GET /api/cameras/{brand}/{slug}`

Карточка камеры: `{ "data": {...} }`. Поля — как у элемента `/api/cameras` (без `match`), плюс `description`,
`source_url` (строка или `null`), `updated_at` (ISO 8601) и `use_cases` — все сценарии по `sort_order`:
`[{ "slug", "name", "match": 0..100, "score": 1..5|null }]`. Неверный slug — 400, нет такой камеры — 404 `Camera not found`.

### `GET /api/cameras/facets`

Счётчики для панели фильтров. Принимает те же параметры фильтров, что `/api/cameras`:

```json
{ "data": {
    "mounts":  [ { "slug": "sony-e", "name": "Sony E", "count": 21 } ],
    "sensors": [ { "code": "full_frame", "name": "Полный кадр", "count": 50 } ],
    "types":   [ { "code": "mirrorless", "name": "Беззеркальная", "count": 91 } ],
    "price":   { "min": 449, "max": 8995 }
} }
```

Счётчик каждой группы учитывает все **остальные** фильтры, кроме своей группы: число у байонета
показывает, сколько камер будет, если отметить и его. В `mounts` перечислены все байонеты, у которых есть камеры,
даже если сейчас у них 0. Порядок постоянный. `price` — диапазон цен без учёта бюджета, для границ слайдера.

### `GET /api/cameras/compare`

`items` — ключи камер `бренд:slug` через запятую, от 1 до 4: `?items=sony:a7-iv,nikon:z6-iii`.
Камеры приходят в порядке `items`; неизвестная камера → 400.

```json
{ "data": [ { "slug": "a7-iv", "model": "Alpha 7 IV", "...": "те же поля, что в /api/cameras, без match",
              "matches": { "portrait": 91, "landscape": 75, "sport": 55 } } ],
  "meta": {
    "rows": [ { "key": "weight_g", "label": "Вес", "unit": "г", "better": "lower" } ],
    "use_cases": [ { "slug": "portrait", "name": "Портрет" } ]
  } }
```

- `rows` — строки таблицы по порядку: `key` — поле камеры, `better` — какое значение лучше
  (`higher` | `lower` | `null` — не сравнивается; для да/нет `higher` = «да» лучше).
  Список строк — `CameraController::COMPARE_ROWS`.
- `use_cases` — строки процентов по сценариям; значение берётся из `matches[slug]`, больше — лучше.

### `GET /api/lenses`

| Параметр | Пример | |
|---|---|---|
| `use_case` | `portrait` | только объективы, подходящие сценарию (≥ 60%), по убыванию соответствия |
| `brand` | `sigma` | слаг бренда |
| `mount` | `sony-e,canon-rf` | слаги байонетов через запятую (любой из) |
| `kind` | `prime` | `prime` (фикс) \| `zoom`, через запятую |
| `price_min`, `price_max` | `200`, `1500` | бюджет в USD |
| `camera` | `sony:a7-iv` | `бренд:slug` камеры — только совместимые с ней объективы |
| `limit`, `offset` | `20`, `40` | пагинация, `limit` ≤ 100 |

Ответ того же вида, что у камер. Поля объектива:

```json
{ "slug": "fe-85mm-f1-8", "model": "FE 85mm F1.8",
  "brand": { "slug": "sony", "name": "Sony" }, "mount": { "slug": "sony-e", "name": "Sony E" },
  "designed_for_format": { "code": "full_frame", "name": "Полный кадр" },
  "kind": "prime", "focal_equiv_min_mm": 85, "focal_equiv_max_mm": 85,
  "focal_min_mm": 85.0, "focal_max_mm": 85.0, "aperture_wide": 1.8, "aperture_tele": 1.8,
  "autofocus": true, "stabilization": false, "weather_sealed": true,
  "min_focus_m": 0.8, "max_magnification": 0.13, "filter_mm": 67.0,
  "weight_g": 371, "price_usd": 599, "release_year": 2017, "verified": false, "match": 96 }
```

`focal_equiv_*` — эквивалентное фокусное на полном кадре (фокусное × кроп формата, под который сделан объектив).
`match` считает `src/Scoring/LensMatcher.php`: главное — попадание эквивалентного фокусного в диапазон сценария
(`FOCAL_RANGES`), дальше светосила, стабилизация, вес, увеличение (для макро).

#### Совместимость (`camera`)

Совместимы объективы с байонетом камеры; камеры Canon EF-S принимают ещё и EF
(`LensRepository::EXTRA_LENS_MOUNTS`). Переходники пока не учитываются. Камера с несъёмным объективом → 400.

С `camera` у каждого объектива заполнено `compatibility` (без него — `null`), а в `meta.camera` — сама камера:

```json
"compatibility": { "via": "native", "crop_mode": true, "megapixels_on_camera": 14.1,
                   "focal_on_camera_min_mm": 28, "focal_on_camera_max_mm": 77 },
"meta": { "total": 14, "limit": 10, "offset": 0,
          "camera": { "slug": "a7-iv", "model": "Alpha 7 IV", "brand": { "slug": "sony", "name": "Sony" },
                      "mount": { "slug": "sony-e", "name": "Sony E" }, "megapixels": 33.0 } }
```

- `crop_mode` — объектив рассчитан на меньший кадр, чем матрица (APS-C объектив на полнокадровой камере):
  камера снимает с обрезкой, `megapixels_on_camera` — сколько мегапикселей остаётся.
- `focal_on_camera_*` — эквивалентное фокусное на этой камере (FE 85 на A6400 ≈ 130 мм).
- Процент `match` пока считается по самому объективу, без учёта камеры.

### `GET /api/lenses/{brand}/{mount}/{slug}`

Карточка объектива: `{ "data": {...} }`. Поля — как у элемента `/api/lenses` (`compatibility: null`, без `match`),
плюс `description`, `source_url`, `updated_at` и `use_cases` (как у камеры, из `lens_use_cases`).
Неверный slug — 400, нет такого объектива — 404 `Lens not found`.

### `GET /api/lenses/facets`

Те же параметры фильтров, что у `/api/lenses` (включая `camera`); правила счётчиков как у камер:

```json
{ "data": {
    "mounts": [ { "slug": "sony-e", "name": "Sony E", "count": 14 } ],
    "kinds":  [ { "code": "prime", "name": "Фикс", "count": 26 }, { "code": "zoom", "name": "Зум", "count": 35 } ],
    "price":  { "min": 125, "max": 4995 }
} }
```

### `GET /api/lenses/compare`

`items` — ключи объективов `бренд:байонет:slug` через запятую, от 1 до 4:
`?items=canon:canon-ef:ef-50mm-f1-8-stm,canon:canon-ef:ef-24-70mm-f2-8l-ii-usm` (slug уникален только в паре с брендом и байонетом).
Объективы приходят в порядке `items`; неизвестный объектив → 400 `Unknown lens "<key>"`.

```json
{ "data": [ { "slug": "ef-50mm-f1-8-stm", "...": "те же поля, что в /api/lenses (compatibility = null), без match",
              "matches": { "portrait": 87, "landscape": 40 } } ],
  "meta": {
    "rows": [ { "key": "weight_g", "label": "Вес", "unit": "г", "better": "lower" } ],
    "use_cases": [ { "slug": "portrait", "name": "Портрет" } ]
  } }
```

Строки `focal` и `focal_equiv` в `meta.rows` составные: отдельных полей в данных нет, диапазон собирается из
`focal_min_mm`/`focal_max_mm` и `focal_equiv_min_mm`/`focal_equiv_max_mm`.

`rows` и `better` работают как у камер, `key` — поле объектива; полный список — `LensController::COMPARE_ROWS`.

Разметка для элементов, которые создаёт JS, описана в [frontend-markup.md](frontend-markup.md).

## Страницы

| Адрес | Файл |
|---|---|
| `/` | `public/index.html` |
| `/cameras/{brand}/{slug}` | `public/camera.html` |
| `/lenses/{brand}/{mount}/{slug}` | `public/lens.html` |

Dev-сервер (`public/index.php`) и nginx (`deploy/nginx/camera-picker.conf`) отдают HTML по префиксу `/cameras/`, `/lenses/`;
данные страница берёт из `/api/cameras/{brand}/{slug}` и `/api/lenses/{brand}/{mount}/{slug}`.
Роутер API поддерживает сегменты `{name}` в шаблонах (статический маршрут приоритетнее шаблонного).

## Импорт данных

```bash
php scripts/import.php --dry-run data/import/    # только проверить
php scripts/import.php data/import/              # импортировать все *.json из папки
php scripts/import.php --force data/import/      # перезаписать и verified-записи
```

Формат и правила описаны в [import-format.md](import-format.md), схема лежит в [../data/schema/catalog.schema.json](../data/schema/catalog.schema.json).

## Прочие команды

```bash
composer migrate              # применить новые миграции
composer migrate -- --status  # какие миграции применены
composer seed                 # загрузить database/seeds/
php scripts/recalc-match.php  # пересчитать проценты соответствия камер и объективов (после правки весов)
composer test                 # тесты PHPUnit
PGPASSWORD=dev_password psql -h 127.0.0.1 -U camera_catalog camera_catalog   # консоль БД
```
