# Разметка компонентов для JS

Стили в `public/css/app.css` рассчитаны на эту разметку. JS создаёт элементы и классы
ровно так, как описано ниже. Текст — только через `textContent`.

## Карточка сценария

Контейнер: `<div id="use-cases" class="scenarios">`. Данные приходят из `GET /api/use-cases`.

```html
<button type="button" class="scenario" data-slug="portrait" aria-pressed="false">
    <span class="scenario__icon" aria-hidden="true"></span>
    <span class="scenario__name">Портрет</span>
    <span class="scenario__desc">Боке, светосила, глаз-АФ</span>
</button>
```

- `data-slug` = `slug` сценария. По нему CSS подставляет иконку, рисовать её не нужно.
- Выбранный сценарий: `aria-pressed="true"`. Карточка станет тёмной, иконка оранжевой.
  Одновременно выбран не больше одного сценария. Повторный клик по выбранному может снимать выбор,
  тогда показываются все камеры. Решите сами.
- `aria-pressed` — это не только стиль. Так программы чтения экрана понимают, что кнопка «нажата».
  Атрибут ставится через `setAttribute`. В свойстве `dataset` его нет, потому что это не `data-*`.

## Карточка камеры

Контейнер: `<ul id="cameras" class="cards">`.

```html
<li class="card card--top">
    <div class="card__media">
        <span class="card__badge">96% под портрет</span>
    </div>
    <div class="card__body">
        <p class="card__meta">Камера · Sony E · Полный кадр</p>
        <h3 class="card__title">Sony Alpha 7 IV</h3>
        <dl class="card__specs">
            <div><dt>Матрица</dt><dd>33 Мп</dd></div>
            <div><dt>Видео</dt><dd>4K 60p</dd></div>
            <div><dt>Серия</dt><dd>10 к/с</dd></div>
        </dl>
        <div class="card__footer">
            <span class="card__price">$2499</span>
            <span class="card__year">2021</span>
        </div>
    </div>
</li>
```

- `card--top` ставится только первой карточке при выбранном сценарии (лучшее совпадение):
  она получает оранжевую рамку и бейдж.
- `card__badge` показывается только при выбранном сценарии. Без сценария `match` равен `null`.
- Иллюстрация камеры рисуется в CSS, `card__media` остаётся пустым, если не считать бейджа.
- `card__specs` вмещает **три** характеристики. Удобно подбирать их под сценарий: для спорта
  серия, для видео видео, для путешествий вес. Пустые (`null`) лучше пропустить или заменить другой.
- Внутри `card__specs` каждая пара `dt`/`dd` лежит в своём `<div>`. CSS покажет значение над подписью.
- Байонет: у компакта `mount` равен `null`, тогда в `card__meta` можно написать «несъёмный объектив».

Старая разметка (`h2`, `p.brand`, `dl`) тоже отображается нормально, переходить можно постепенно.

## Заголовок и статус

- `#results-title` — заголовок над списком: «Все камеры» или, например, «Портрет · 91 камера».
- `#status` — строка под заголовком: «Показано 10 из 91» или текст ошибки (класс `error`).

Окончания «камера / камеры / камер» — задача для `Intl.PluralRules('ru')`: он возвращает
`one` / `few` / `many` для числа.

## Панель фильтров (этап 2)

Данные для панели приходят из `getCameraFacets(фильтры)`. Передавайте те же фильтры, что и в `getCameras`,
и обновляйте счётчики после каждого изменения.

### Байонеты

Контейнер: `<div id="mount-options" class="check-list">`, один пункт на каждый элемент `facets.mounts`:

```html
<label class="check">
    <input type="checkbox" name="mount" value="sony-e">
    <span class="check__name">Sony E</span>
    <span class="check__count">21</span>
</label>
```

- Если `count` равен 0, добавьте к `label` класс `check--empty`: пункт станет бледным, но останется на месте.
- При перерисовке списка **сохраняйте отмеченные галочки**. Новые `input` создаются неотмеченными.
- Порядок байонетов в ответе постоянный, по общему числу камер, поэтому пункты не «прыгают».

### Сенсор и тип

Они уже есть в HTML: флажки `name="sensor"` и `name="type"`, оформленные как кнопки (`.pill`).
Отмеченный флажок подсвечивается через CSS сам.

**Важно:** `Object.fromEntries(new FormData(form))` при нескольких отмеченных флажках с одним `name`
оставит **только последний**. Чтобы получить все значения массивом, используйте метод `getAll`
у объекта `FormData`. `getCameras` и `getCameraFacets` принимают массивы: `{ mount: ['sony-e', 'canon-rf'] }`.

### Бюджет

```html
<output id="price-label" class="range-label"></output>   <!-- «$800 – $2500» -->
<div id="price-range" class="range">
    <input id="price-min" type="range" step="100">
    <input id="price-max" type="range" step="100">
</div>
```

- Границы `min` и `max` у **обоих** ползунков берите из `facets.price`, при необходимости округлив до 100.
- У ползунков **нет `name`**: в запрос `price_min` и `price_max` добавляйте сами и **только если** ползунок
  сдвинут с края. Иначе фильтр по полному диапазону уберёт камеры без цены.
- «От» не должен заходить за «до» и наоборот, это проверяет JS.
- `value` у range — **строка**. Перед сравнением превратите её в число.
- Событие `input` срабатывает при каждом движении (удобно обновлять подпись), `change` — когда отпустили
  (удобно перезагружать список). Оба всплывают до формы `#filters`.
- По желанию закрасьте участок между ползунками: `priceRange.style.setProperty('--from', '20%')` и `'--to'`.
  Проценты считаются от положения в диапазоне min…max.

### Чипы выбранных фильтров и «Сбросить»

Контейнер: `<div id="active-filters" class="chips">`. Пока он пуст, он скрыт.

```html
<button type="button" class="chip" data-name="mount" data-value="sony-e">Sony E</button>
```

- Крестик рисует CSS, в тексте только название.
- `data-name` и `data-value` нужны, чтобы по клику понять, какой фильтр снять. Удобно повесить один
  обработчик на контейнер, как со сценариями.
- Для бюджета подойдёт `data-name="price"` и текст «$800 – $2500». Для выбранного сценария — `data-name="use_case"`.
- Кнопка «Сбросить» — `#filters-reset`. У формы есть метод, который возвращает все поля в исходное состояние.
  Но ползунки и выбранный сценарий придётся сбросить отдельно.

## Объективы (этап 3)

### Переключатель «Камеры | Объективы»

Уже есть в HTML над заголовком результатов:

```html
<div id="catalog-tabs" class="tabs" role="group" aria-label="Что показывать">
    <button type="button" class="tab" data-mode="cameras" aria-pressed="true">Камеры</button>
    <button type="button" class="tab" data-mode="lenses" aria-pressed="false">Объективы</button>
</div>
```

- Выбранная кнопка: `aria-pressed="true"` (как у сценариев). Режим берите из `data-mode` кнопки.
- Режим нужно записать в `data-mode` у `<section id="catalog">`: `cameras` или `lenses`.
  CSS по нему сам прячет фильтры, которые не относятся к режиму (у них `data-only="cameras"` / `data-only="lenses"`):
  в режиме объективов не видно «Сенсор» и «Тип», зато видно «Вид» (флажки `name="kind"`: `prime`, `zoom`).
- Сценарий общий: выбранный сценарий работает и для камер, и для объективов.

**Что поменять в JS при смене режима:**

- Список: `getLenses` вместо `getCameras`, карточка объектива вместо карточки камеры.
- Байонеты: `getLensFacets` вместо `getCameraFacets` — у объективов свой набор байонетов и свои счётчики.
- Фильтры: для объективов в запрос нужен `kind`, а `sensor` и `type` — не нужны.
- Бюджет: у объективов другой диапазон цен (примерно $125–$5000), границы ползунков нужно выставить заново.
- Спрятанные фильтры **остаются в форме**: если в режиме камер отмечен «Полный кадр», а потом переключились на объективы,
  флажок всё ещё отмечен — его увидят `FormData` и `:checked` (а значит, и чипы). Решите, что делать: сбрасывать
  фильтры при переключении или читать только нужные для режима поля.
- Байонет, отмеченный у камер, может отсутствовать у объективов (и наоборот) — после перерисовки галочка просто пропадёт.

### Карточка объектива

Та же разметка, что у камеры, плюс класс `card--lens` (другая иллюстрация):

```html
<li class="card card--lens">
    <div class="card__media">
        <span class="card__badge">94% Портрет</span>
    </div>
    <div class="card__body">
        <p class="card__meta">Объектив · Sony E · Полный кадр</p>
        <h3 class="card__title">Sony FE 85mm F1.8</h3>
        <dl class="card__specs">
            <div><dt>Фокусное</dt><dd>85 мм</dd></div>
            <div><dt>Диафрагма</dt><dd>f/1.8</dd></div>
            <div><dt>Вес</dt><dd>371 г</dd></div>
        </dl>
        <div class="card__footer">
            <span class="card__price">$599</span>
            <span class="card__year">2017</span>
        </div>
    </div>
</li>
```

- `card__meta`: байонет — `lens.mount.name`, формат — `lens.designed_for_format.name`. У объектива `mount` всегда есть.
- Фокусное: у фикса `focal_min_mm === focal_max_mm` (или `kind === 'prime'`) → «85 мм», у зума «24–70 мм».
  Если `focal_equiv_*` отличается от настоящего (объектив под кроп), можно добавить «экв. 85 мм».
- Диафрагма: у зума с переменной светосилой `aperture_wide !== aperture_tele` → «f/3.5–5.6», иначе «f/2.8».
- Для макро интереснее увеличение: `max_magnification` 1 → «1:1», 0.5 → «1:2».
- `card--top` и бейдж — как у камер.

Кнопка «Показать ещё» (`#nextCamersBtn`) общая для обоих режимов.

## Совместимость (этап 4)

Сценарий: на карточке камеры кнопка «Объективы к камере» → каталог переключается на объективы,
в списке только те, что подходят к этой камере, сверху плашка «Подбор для: Sony Alpha 7 IV ×».

### Кнопка на карточке камеры

Последним элементом в `card__body`, после `card__footer`:

```html
<button type="button" class="card__action" data-camera="sony:a7-iv">Объективы к камере</button>
```

- `data-camera` — `бренд:slug`: `${camera.brand.slug}:${camera.slug}`. Ровно это значение уходит в API как `camera`.
- У компакта (`camera.mount === null`) объектив несъёмный — кнопку **не создавайте** (API ответит 400).
- Кнопки в каждой карточке — удобно один обработчик на `#cameras` + `closest('.card__action')`.
  Он же будет ловить клики и по карточкам объективов — у них такой кнопки нет, `closest` вернёт `null`.

### Запрос

`getLenses({ ...фильтры, camera: 'sony:a7-iv' })` и `getLensFacets` с тем же `camera` — счётчики байонетов
тоже станут только по совместимым. Сценарий и остальные фильтры работают вместе с камерой.

### Плашка «Подбор для»

Уже есть в HTML (скрыта атрибутом `hidden`):

```html
<div id="camera-filter" class="for-camera" hidden>
    <span class="for-camera__label">Подбор для:</span>
    <strong id="camera-filter-name" class="for-camera__name"></strong>
    <button id="camera-filter-clear" class="for-camera__clear" type="button" aria-label="Показать все объективы"></button>
</div>
```

- Показать: `hidden = false`, имя камеры — в `#camera-filter-name`. Имя есть в ответе: `meta.camera.brand.name` + `meta.camera.model`
  (или возьмите из карточки, по которой кликнули).
- Крестик рисует CSS. Клик по `#camera-filter-clear` — убрать камеру из фильтра, спрятать плашку, перезагрузить.
- При переключении на «Камеры» камеру тоже логично сбросить.

### Метки на карточке объектива

Когда в ответе `compatibility` не `null` — список меток после `card__title`:

```html
<ul class="tags">
    <li class="tag tag--ok">Родной байонет</li>
    <li class="tag tag--warn">Кроп-режим · 14.1 Мп</li>
</ul>
```

- `compatibility.via === 'native'` → «Родной байонет», класс `tag--ok` (зелёная). Переходники появятся позже.
- `compatibility.crop_mode === true` → «Кроп-режим · X Мп», класс `tag--warn` (оранжевая);
  X — `compatibility.megapixels_on_camera` (может быть `null` — тогда просто «Кроп-режим»).
- Фокусное на этой камере: `focal_on_camera_min_mm` / `_max_mm`. Если отличается от настоящего фокусного —
  можно написать в характеристиках «85 мм (≈130 на камере)» или отдельной меткой без модификатора: `<li class="tag">≈130 мм на камере</li>`.

## Сравнение камер (этап 5)

Сценарий: на карточках камер флажок «Сравнить» → внизу панель «Сравнение: 2 из 4 · Сравнить · Очистить» →
по «Сравнить» окно с таблицей. Выбор хранится в JS и не сбрасывается при смене фильтров и сценария.
Объективы сравниваются отдельно — см. «Сравнение объективов» ниже.

### Флажок на карточке камеры

Внутри `card__media` (CSS прижмёт его к правому верхнему углу; бейдж процента — в левом):

```html
<label class="compare-toggle">
    <input type="checkbox" data-camera="sony:a7-iv">
    <span>Сравнить</span>
</label>
```

- `data-camera` — тот же ключ `бренд:slug`, что у кнопки «Объективы к камере».
- При перерисовке списка флажок должен быть отмечен, если камера уже выбрана (как галочки байонетов).
- Карточки не внутри формы `#filters`, поэтому `change` флажка **не** перезагрузит список — обработчик нужен свой
  (удобно один на `#cameras`, событие `change` всплывает).
- Выбрано 4 — остальным флажкам `disabled = true` (CSS сделает их бледными), меньше 4 — снова `false`.

### Панель внизу

Уже есть в HTML, скрыта:

```html
<div id="compare-bar" class="compare-bar" hidden>
    <span class="compare-bar__text">Сравнение: <strong id="compare-count">0</strong> из 4</span>
    <button id="compare-open" class="compare-bar__open" type="button">Сравнить</button>
    <button id="compare-clear" class="compare-bar__clear" type="button">Очистить</button>
</div>
```

- Выбрана хотя бы одна камера — `hidden = false`, число — в `#compare-count`.
- Сравнивать одну камеру не с чем: при одной можно `disabled` на `#compare-open`.
- «Очистить» — забыть выбор, снять флажки в карточках, спрятать панель.

### Окно

```html
<dialog id="compare-dialog" class="compare-dialog">
    ...
    <table id="compare-table" class="compare-table"></table>
</dialog>
```

- Открыть: `compareDialog.showModal()`, закрыть: `compareDialog.close()` (кнопка `#compare-close`).
  Esc и затемнение фона браузер делает сам.
- Данные: `compareCameras(['sony:a7-iv', 'nikon:z6-iii'])` из `api.js`. Ответ описан в development.md:
  `data` — камеры, `meta.rows` — строки характеристик, `meta.use_cases` — строки сценариев.

### Таблица

Создаётся заново при каждом открытии (`replaceChildren`):

```html
<table id="compare-table" class="compare-table">
    <thead>
        <tr>
            <th scope="col"></th>
            <th scope="col">Sony Alpha 7 IV <button type="button" class="compare-remove" data-camera="sony:a7-iv" aria-label="Убрать"></button></th>
            <th scope="col">Nikon Z6 III <button type="button" class="compare-remove" data-camera="nikon:z6-iii" aria-label="Убрать"></button></th>
        </tr>
    </thead>
    <tbody>
        <tr class="compare-table__section"><th colspan="3">Характеристики</th></tr>
        <tr><th scope="row">Вес</th><td class="is-best">658 г</td><td>760 г</td></tr>
        ...
        <tr class="compare-table__section"><th colspan="3">Соответствие сценариям</th></tr>
        <tr><th scope="row">Портрет</th><td>91%</td><td class="is-best">92%</td></tr>
        ...
    </tbody>
</table>
```

- `colspan` у подзаголовка = число камер + 1.
- Строки характеристик — по `meta.rows`: значение `camera[row.key]`. Особые поля:
  `sensor_format` и `mount` — объекты, выводите `.name` (у компакта `mount` = `null`);
  `ibis` / `weather_sealed` — «Да» / «Нет»; `null` — «—»; `row.unit` — после числа (у `$` — перед).
- `is-best`: для `better: 'higher'` — у максимального значения в строке, `'lower'` — у минимального,
  `null` — ни у кого. `null`-значения не участвуют. Если все значения равны — подсвечивать нечего.
  Да/нет — это `true`/`false`: для сравнения их удобно превратить в 1/0 (`Number(true)` → 1).
- Строки сценариев — по `meta.use_cases`: значение `camera.matches[useCase.slug]` + «%», больше — лучше.
- `compare-remove` («×» рисует CSS) — убрать камеру из сравнения; если осталась одна — окно можно закрыть.

## Сравнение объективов

Работает так же, как сравнение камер, но выбор и панель отдельные: выбранные камеры и объективы хранятся
в разных списках, смена вкладки ни один не сбрасывает. Внизу показана панель только текущей вкладки.
Максимум 4 объектива. Совместимость с камерой в таблице не показывается.

### Флажок на карточке объектива

Внутри `card__media`. Класс **`lens-compare-toggle`**, а не `compare-toggle`: оба списка рисуются в `#cameras`,
и обработчик камер (`.compare-toggle input`) не должен ловить флажки объективов. Стили общие.

```html
<label class="lens-compare-toggle">
    <input type="checkbox" data-lens="sony:sony-e:fe-85-f1-8">
    <span>Сравнить</span>
</label>
```

- `data-lens` — ключ `бренд:байонет:slug` (`${lens.brand.slug}:${lens.mount.slug}:${lens.slug}`):
  slug объектива уникален только в этой тройке.
- Выбрано 4 — остальные флажки `disabled`.

### Панель и окно

Отдельная разметка с теми же CSS-классами `compare-*`:

```html
<div id="lens-compare-bar" class="compare-bar" hidden>
    Сравнение: <strong id="lens-compare-count">0</strong> из 4
    <button id="lens-compare-open">Сравнить</button>
    <button id="lens-compare-clear">Очистить</button>
</div>

<dialog id="lens-compare-dialog" class="compare-dialog">
    ... <button id="lens-compare-close"> ...
    <table id="lens-compare-table" class="compare-table"></table>
</dialog>
```

- `hidden` ставит JS (есть выбранные объективы). Какую панель показывать, решает CSS по `data-mode` у `#catalog`
  (`body:has(#catalog[data-mode="lenses"]) #compare-bar { display: none }` и наоборот).

### Таблица

Данные: `compareLenses(['sony:sony-e:fe-85-f1-8', ...])` → `GET /api/lenses/compare?items=...`.
Структура как у камер (шапка с `compare-remove`, секции «Характеристики» и «Соответствие сценариям», `td.is-best`),
`compare-remove` хранит ключ в `data-lens`. Особые строки `meta.rows`:

- `designed_for_format`, `mount` — объекты, выводится `.name`.
- `focal`, `focal_equiv` — составные: из `focal_min_mm`/`focal_max_mm` и `focal_equiv_min_mm`/`focal_equiv_max_mm`
  («85 мм» у фикса, «24–70 мм» у зума); не сравниваются (`better: null`), без подсветки.
- `aperture_wide` — «f/1.8» или «f/2.8–4» (пара wide/tele); лучшее считается по `aperture_wide`.
- `autofocus`, `stabilization`, `weather_sealed` — «Да» / «Нет», для подсветки `true` = 1; `null` — «—».

## Страницы камеры и объектива

Файлы: `public/camera.html` + `js/camera-page.js` (`/cameras/{brand}/{slug}`),
`public/lens.html` + `js/lens-page.js` (`/lenses/{brand}/{mount}/{slug}`). Общий код — `js/detail.js`.
Страница лежит на «глубоком» пути, поэтому css/js/ссылки в HTML абсолютные (`/css/app.css`, `/#catalog`).
Путь разбирается из `location.pathname`; плохой путь или 404 от API → «Страница не найдена» + ссылка в каталог.
Ссылки на страницы строят `cameraUrl()` / `lensUrl()` из `detail.js` (сегменты через `encodeURIComponent`);
их же использует каталог: название модели в `.card__title` — ссылка `<a>`.

Каркас (одинаковый у обеих страниц, статичный; JS заполняет только помеченное):

```html
<p id="detail-status" class="detail-status">Загрузка…</p>   <!-- сообщение; JS скрывает при успехе -->
<article id="detail" hidden>                                <!-- JS снимает hidden -->
    <p id="detail-kind" class="kicker"></p>                 <!-- «Камера» / «Объектив» -->
    <h1 id="detail-title" class="detail__title"></h1>       <!-- бренд + модель, внутри span.tag--ok «проверено» -->
    <div id="detail-specs" class="spec-groups"></div>       <!-- группы характеристик -->
    <section id="detail-description">…</section>            <!-- JS добавляет <p> или скрывает секцию -->
    <section id="detail-related" hidden>                    <!-- совместимые объективы/камеры; hidden снимает JS -->
        <span id="detail-related-count"></span>             <!-- «(N)» -->
        <ul id="detail-related-list" class="related"></ul>
    </section>
    <div id="detail-usecases"></div>                        <!-- сценарии -->
    <p id="detail-source" class="detail__source"></p>       <!-- ссылка «Источник» и «Обновлено» -->
</article>
```

Что создаёт JS:

```html
<!-- группа характеристик (пустые значения и пустые группы пропускаются) -->
<section class="spec-group">
    <h3 class="spec-group__title">Матрица</h3>
    <dl class="spec-list"><div><dt>Разрешение</dt><dd>33 Мп</dd></div></dl>
</section>

<!-- сценарии: по убыванию match; ширина .fit__fill = match% -->
<ul class="fit-list"><li class="fit">
    <div class="fit__head"><span class="fit__name">Портрет</span><span class="fit__value">91% · ИИ 5/5</span></div>
    <div class="fit__bar"><span class="fit__fill" style="width:91%"></span></div>
</li></ul>

<!-- совместимость: ссылка, подпись, метки (.tags/.tag как на карточке объектива) -->
<li class="related__item">
    <a class="related__link" href="/lenses/sony/sony-e/fe-85-f1-8">Sony FE 85mm F1.8</a>
    <span class="related__meta">85 мм · f/1.8</span>
    <ul class="tags"><li class="tag tag--ok">Родной байонет</li><li class="tag tag--warn">Кроп-режим · 10 Мп</li><li class="tag">На камере: 85 мм</li></ul>
</li>
```

- Значение `null` → строка характеристики не показывается.
- Ссылка «Источник» — только `http:`/`https:` (проверка через `new URL`), `target="_blank" rel="noopener noreferrer"`.
- У компакта (`mount: null`) блок «Совместимые объективы» остаётся скрытым.
- Данные — только через `textContent`, `innerHTML` не используется.
