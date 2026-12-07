import { getCameras, getUseCases, getCameraFacets, getLenses, getLensFacets, compareCameras, compareLenses } from './api.js';
import { cameraUrl, lensUrl } from './detail.js';

//Работа с DOM.
//Формат данных и параметры API — docs/development.md.
//Готовые стили: .card, .brand, .status, .status.error (css/app.css).

const filters = document.getElementById('filters');
const status = document.getElementById('status');
const cameras = document.getElementById('cameras');
const nextCamersBtn = document.getElementById('nextCamersBtn');
const useCasesList = document.getElementById('use-cases'); 
const resultsTitle = document.getElementById('results-title');
const mountOptions = document.getElementById('mount-options');
const priceLabel = document.getElementById('price-label');
const priceRange = document.getElementById('price-range');
const priceMin = document.getElementById('price-min');
const priceMax = document.getElementById('price-max');
const activeFilters = document.getElementById('active-filters');
const filtersReset = document.getElementById('filters-reset');
const containerBtn = document.getElementById('catalog-tabs');
const sectionCatalog = document.getElementById('catalog');
const cameraFilter = document.getElementById('camera-filter');
const cameraFilterName = document.getElementById('camera-filter-name');
const cameraFilterClear = document.getElementById('camera-filter-clear');
const compareBar = document.getElementById('compare-bar');
const compareCount = document.getElementById('compare-count');
const compareOpen = document.getElementById('compare-open');
const compareClear = document.getElementById('compare-clear');
const compareDialog = document.getElementById('compare-dialog');
const compareClose = document.getElementById('compare-close');
const compareTable = document.getElementById('compare-table');
const lensCompareBar = document.getElementById('lens-compare-bar');
const lensCompareCount = document.getElementById('lens-compare-count');
const lensCompareOpen = document.getElementById('lens-compare-open');
const lensCompareClear = document.getElementById('lens-compare-clear');
const lensCompareDialog = document.getElementById('lens-compare-dialog');
const lensCompareClose = document.getElementById('lens-compare-close');
const lensCompareTable = document.getElementById('lens-compare-table');


const PAGE_SIZE = 10;
const MAX_COMPARE = 4;
const compareSelected = [];
const lensCompareSelected = [];
let scenatioTap;
let mode = 'cameras';
let selectedUseCaseName;
let priceReady = false; // границы бюджета выставлены (только при первой загрузке)
let selectedCamera;

//Создание елемента

const createEl = (teg, className = '', text = '') => {
    const retTeg = document.createElement(teg);
    if(className !== ''){
        retTeg.classList.add(className);
    }
    retTeg.textContent = text;

    return retTeg;
};

//Рендер описания

const renderSpecs = (camera) => {
    const dl = createEl('dl', 'card__specs');
    const rows = [
        ['Матрица', camera.megapixels != null ? `${camera.megapixels} Мп` : null],
        ['Видео', camera.video_max_resolution != null
            ? `${camera.video_max_resolution.toUpperCase()} ${camera.video_max_fps ?? ''}p`
            : null],
        ['Серия', camera.burst_fps != null ? `${camera.burst_fps} к/с` : null]
    ];
    for(const [key, value] of rows) {
        if (value == null) {
            continue;
        }
        const item = createEl('div');
        const dt = createEl('dt','',key);
        const dd = createEl('dd','',value);
        item.append(dt, dd);
        dl.append(item);
    }

    return dl;
};

//Рендер карточки

const renderCard = (camera) => {
    const li = createEl('li','card');

    const media = createEl('div', 'card__media');
    if (camera.match != null) {
        media.append(createEl('span', 'card__badge', `${camera.match}% ${selectedUseCaseName}`));
    }
    media.append(renderCompareToggle(`${camera.brand.slug}:${camera.slug}`));

    const body = createEl('div', 'card__body');
    const mount = camera.mount?.name ?? 'несъёмный объектив';
    const meta = createEl('p', 'card__meta', `Камера · ${mount} · ${camera.sensor_format.name}`);
    const title = createEl('h3', 'card__title');
    const titleLink = createEl('a', '', `${camera.brand.name} ${camera.model}`);
    titleLink.href = cameraUrl(camera);
    title.append(titleLink);

    const footer = createEl('div', 'card__footer');
    const price = createEl('span', 'card__price', camera.price_usd != null ? `$${camera.price_usd}` : '');
    const year = createEl('span', 'card__year', camera.release_year ?? '');
    footer.append(price, year);

    body.append(meta, title, renderSpecs(camera), footer);

    if (camera.mount != null) {
        const action = createEl('button', 'card__action', 'Объективы к камере');
        action.type = 'button';
        action.dataset.camera = `${camera.brand.slug}:${camera.slug}`;
        body.append(action);
    }

    li.append(media, body);

    return li;
};

//Флажок «Сравнить»

const renderCompareToggle = (key) => {
    const label = createEl('label', 'compare-toggle');
    const input = createEl('input');
    input.type = 'checkbox';
    input.dataset.camera = key;
    input.checked = compareSelected.includes(key);
    input.disabled = !input.checked && compareSelected.length >= MAX_COMPARE;

    label.append(input, createEl('span', '', 'Сравнить'));
    return label;
};

//Рендер кейса

const renderUseCase = (useCase) => {
    const btn = createEl('button', 'scenario');
    btn.type = 'button';
    btn.dataset.slug = useCase.slug;
    btn.setAttribute('aria-pressed', 'false');

    const icon = createEl('span', 'scenario__icon');
    icon.setAttribute('aria-hidden', 'true');
    const name = createEl('span', 'scenario__name', useCase.name);
    const desc = createEl('span', 'scenario__desc', useCase.description ?? '');

    btn.append(icon, name, desc);
    return btn;
};

//Рендер байонета

const renderMount = (mount, selected) => {
    const label = createEl('label', 'check');
    if (mount.count === 0) {
        label.classList.add('check--empty');
    }

    const input = createEl('input');
    input.type = 'checkbox';
    input.name = 'mount';
    input.value = mount.slug;
    input.checked = selected.includes(mount.slug);

    const name = createEl('span', 'check__name', mount.name);
    const count = createEl('span', 'check__count', mount.count);

    label.append(input, name, count);
    return label;
};

//Рендер объектива

const renderLensCompareToggle = (key) => {
    const label = createEl('label', 'lens-compare-toggle');
    const input = createEl('input');
    input.type = 'checkbox';
    input.dataset.lens = key;
    input.checked = lensCompareSelected.includes(key);
    input.disabled = !input.checked && lensCompareSelected.length >= MAX_COMPARE;

    label.append(input, createEl('span', '', 'Сравнить'));
    return label;
};

const formatFocal = (lens) => {
    if (lens.focal_min_mm === lens.focal_max_mm) {
        return `${lens.focal_min_mm} мм`;
    }
    return `${lens.focal_min_mm}–${lens.focal_max_mm} мм`;
};

const formatAperture = (lens) => {
    if (lens.aperture_wide === lens.aperture_tele) {
        return `f/${lens.aperture_wide}`;
    }
    return `f/${lens.aperture_wide}–${lens.aperture_tele}`;
};

const renderLensSpecs = (lens) => {
    const dl = createEl('dl', 'card__specs');
    const rows = [
        ['Фокусное', formatFocal(lens)],
        ['Диафрагма', formatAperture(lens)],
        ['Вес', lens.weight_g != null ? `${lens.weight_g} г` : null]
    ];
    for (const [key, value] of rows) {
        if (value == null) {
            continue;
        }
        const item = createEl('div');
        item.append(createEl('dt', '', key), createEl('dd', '', value));
        dl.append(item);
    }

    return dl;
};

const renderCompatibility = (compatibility) => {
    const tags = createEl('ul', 'tags');

    if (compatibility.via === 'native') {
        tags.append(createEl('li', 'tag', 'Родной байонет'));
        tags.lastElementChild.classList.add('tag--ok');
    }

    if (compatibility.crop_mode === true) {
        let text = 'Кроп-режим';
        if (compatibility.megapixels_on_camera != null) {
            text = `Кроп-режим · ${compatibility.megapixels_on_camera} Мп`;
        }
        tags.append(createEl('li', 'tag', text));
        tags.lastElementChild.classList.add('tag--warn');
    }

    return tags;
};

const renderLens = (lens) => {
    const li = createEl('li', 'card');
    li.classList.add('card--lens');

    const media = createEl('div', 'card__media');
    if (lens.match != null) {
        media.append(createEl('span', 'card__badge', `${lens.match}% ${selectedUseCaseName}`));
    }
    media.append(renderLensCompareToggle(`${lens.brand.slug}:${lens.mount.slug}:${lens.slug}`));

    const body = createEl('div', 'card__body');
    const meta = createEl('p', 'card__meta', `Объектив · ${lens.mount.name} · ${lens.designed_for_format.name}`);
    const title = createEl('h3', 'card__title');
    const titleLink = createEl('a', '', `${lens.brand.name} ${lens.model}`);
    titleLink.href = lensUrl(lens);
    title.append(titleLink);

    const footer = createEl('div', 'card__footer');
    const price = createEl('span', 'card__price', lens.price_usd != null ? `$${lens.price_usd}` : '');
    const year = createEl('span', 'card__year', lens.release_year ?? '');
    footer.append(price, year);

    body.append(meta, title);
    if (lens.compatibility != null) {
        body.append(renderCompatibility(lens.compatibility));
    }
    body.append(renderLensSpecs(lens), footer);
    li.append(media, body);

    return li;
};

//Выгрузка камер

const loadCameras = async (append = false) => {
    const params = getFilters();

    if (append !== true) renderChips(params); // при «Загрузить ещё» фильтры не менялись
    params.limit = PAGE_SIZE;
    if (append === true) params.offset = cameras.children.length;
    status.classList.remove('error');
    status.textContent = 'Загрузка, подождите';
    const isLenses = mode === 'lenses';
    let responseCameras;
    try {
        responseCameras = isLenses ? await getLenses(params) : await getCameras(params);
    } catch (error) {
        status.textContent = error.message;
        status.classList.add('error');
        return;
    }
    if (append !== true) cameras.replaceChildren();
    for (const dataCamera of responseCameras.data) {
        const render = isLenses ? renderLens(dataCamera) : renderCard(dataCamera);

        if (cameras.children.length === 0 && scenatioTap !== undefined) {
        render.classList.add('card--top');
        }

        cameras.append(render);
    }
 
    status.textContent = `Показанно: ${cameras.children.length} из ${responseCameras.meta.total}`;

    nextCamersBtn.hidden = (cameras.children.length >= responseCameras.meta.total);

    const noun = isLenses ? 'объективов' : 'камер';
    if (selectedUseCaseName !== undefined) {
        resultsTitle.textContent = `${selectedUseCaseName} · ${noun}: ${responseCameras.meta.total}`;
    } else {
        resultsTitle.textContent = isLenses ? 'Все объективы' : 'Все камеры';
    }
    
};

const loadCases = async () => {
    const useCases = await getUseCases();
    for (const dataCase of useCases.data) {
        useCasesList.append(renderUseCase(dataCase));
    }
}

//Выгрузка байонетов

const loadMounts = async () => {
    const params = getFilters();
    const facets = mode === 'lenses' ? await getLensFacets(params) : await getCameraFacets(params);
    if (priceReady === false) initPrice(facets.data.price);
    mountOptions.replaceChildren();
    for (const mount of facets.data.mounts) {
        mountOptions.append(renderMount(mount, params.mount));
    }
};

//Обработчик смены фильтра

filters.addEventListener("change", () => {
    loadCameras();
    loadMounts();
});

//Обработчик нажатии на кнопку nextCamersBtn для загрузки новых камер

nextCamersBtn.addEventListener("click", () => {
    loadCameras(true);
});

//Обработчки на useCasesList

useCasesList.addEventListener("click", (event) => {
    const card = event.target.closest('.scenario');
    if (card !== null) {
        scenatioTap = card.dataset.slug;
        selectedUseCaseName = card.querySelector('.scenario__name').textContent;

        const scenarioAll = useCasesList.querySelectorAll('.scenario')
        for (const scenarioOne of scenarioAll) {
            scenarioOne.setAttribute('aria-pressed', 'false');
        }

        card.setAttribute('aria-pressed', 'true');
        loadCameras();
        loadMounts();
    }
    
});

const setMode = (newMode) => {
    mode = newMode;

    for (const one of containerBtn.querySelectorAll('.tab')) {
        one.setAttribute('aria-pressed', String(one.dataset.mode === mode));
    }

    sectionCatalog.dataset.mode = mode;

    filters.reset();
    priceReady = false;
};

const clearCamera = () => {
    selectedCamera = undefined;
    cameraFilter.hidden = true;
};

containerBtn.addEventListener("click", (event) => {
    const tab = event.target.closest('.tab');
    if (tab !== null && tab.dataset.mode !== mode) {
        clearCamera();
        setMode(tab.dataset.mode);
        loadCameras();
        loadMounts();
    }
});

cameras.addEventListener('click', (event) => {
    const action = event.target.closest('.card__action');
    if (action === null) return;

    selectedCamera = action.dataset.camera;
    cameraFilterName.textContent = action.closest('.card').querySelector('.card__title').textContent;
    cameraFilter.hidden = false;

    setMode('lenses');
    loadCameras();
    loadMounts();
});

cameraFilterClear.addEventListener('click', () => {
    clearCamera();
    priceReady = false;
    loadCameras();
    loadMounts();
});

const getFilters = () => {
    const formData = new FormData(filters);
    const params = Object.fromEntries(formData);
    if (mode === 'lenses') {
        params.kind = formData.getAll('kind');
        delete params.sensor;
        delete params.type;
    } else {
        params.sensor = formData.getAll('sensor');
        params.type = formData.getAll('type');
        delete params.kind;
    }
    params.mount = formData.getAll('mount');
    params.use_case = scenatioTap;
    if (mode === 'lenses') params.camera = selectedCamera;

    //Бюджет
    if (priceReady === true) {
        if (Number(priceMin.value) > Number(priceMin.min)) params.price_min = priceMin.value;
        if (Number(priceMax.value) < Number(priceMax.max)) params.price_max = priceMax.value;
    }

    return params;
};

//Бюджет подпись и закраска между ползунками

const updatePrice = () => {
    const min = Number(priceMin.min);
    const max = Number(priceMin.max);
    const from = Number(priceMin.value);
    const to = Number(priceMax.value);

    priceLabel.textContent = `$${from} – $${to}`;

    //Положение в диапазоне min-max в процентах
    priceRange.style.setProperty('--from', `${(from - min) / (max - min) * 100}%`);
    priceRange.style.setProperty('--to', `${(to - min) / (max - min) * 100}%`);
};

//Бюджет

const initPrice = (price) => {
    if (price.min == null || price.max == null) return;

    //Округляем до шага 100
    const min = Math.floor(price.min / 100) * 100;
    const max = Math.ceil(price.max / 100) * 100;

    for (const input of [priceMin, priceMax]) {
        input.min = min;
        input.max = max;
    }
    priceMin.value = min;
    priceMax.value = max;

    priceReady = true;
    updatePrice();
};

//Обработчик движения ползунков

priceRange.addEventListener('input', (event) => {
    const from = Number(priceMin.value);
    const to = Number(priceMax.value);

    if (from > to) {
        //От - до
        if (event.target === priceMin) {
            priceMin.value = to;
        } else {
            priceMax.value = from;
        }
    }

    updatePrice();
});

//Сброс бюджета (Ползунки)

const resetPrice = () => {
    if (priceReady === false) return;
    priceMin.value = priceMin.min;
    priceMax.value = priceMax.max;
    updatePrice();
};

//Сброс сценария

const resetScenario = () => {
    scenatioTap = undefined;
    selectedUseCaseName = undefined;
    for (const scenarioOne of useCasesList.querySelectorAll('.scenario')) {
        scenarioOne.setAttribute('aria-pressed', 'false');
    }
    resultsTitle.textContent = 'Все камеры';
};

//Чипы выбранных фильтров

const createChip = (name, value, text) => {
    const chip = createEl('button', 'chip', text);
    chip.type = 'button';
    chip.dataset.name = name;
    chip.dataset.value = value;
    return chip;
};

const renderChips = (params) => {
    activeFilters.replaceChildren();

    if (scenatioTap !== undefined) {
        activeFilters.append(createChip('use_case', scenatioTap, selectedUseCaseName));
    }

    //Отмеченные флажки
    for (const input of filters.querySelectorAll('input[type="checkbox"]:checked')) {
        activeFilters.append(createChip(input.name, input.value, input.nextElementSibling.textContent));
    }

    if (params.price_min !== undefined || params.price_max !== undefined) {
        activeFilters.append(createChip('price', '', priceLabel.textContent));
    }
};

//Клик по чипу

activeFilters.addEventListener('click', (event) => {
    const chip = event.target.closest('.chip');
    if (chip === null) return;

    const { name, value } = chip.dataset;
    if (name === 'price') {
        resetPrice();
    } else if (name === 'use_case') {
        resetScenario();
    } else {
        //Поиск флажока
        for (const input of filters.elements) {
            if (input.name === name && input.value === value) input.checked = false;
        }
    }

    loadCameras();
    loadMounts();
});

//Кнопка Сбросить

filtersReset.addEventListener('click', () => {
    filters.reset(); //снимает галочки
    resetPrice();
    resetScenario();
    clearCamera();
    priceReady = false;
    loadCameras();
    loadMounts();
});


//Сравнение: панель и флажки в карточках

const updateCompare = () => {
    compareBar.hidden = compareSelected.length === 0;
    compareCount.textContent = compareSelected.length;
    compareOpen.disabled = compareSelected.length < 2;

    for (const input of cameras.querySelectorAll('.compare-toggle input')) {
        input.checked = compareSelected.includes(input.dataset.camera);
        input.disabled = !input.checked && compareSelected.length >= MAX_COMPARE;
    }
};

const removeFromCompare = (key) => {
    const index = compareSelected.indexOf(key);
    if (index !== -1) compareSelected.splice(index, 1);
};

cameras.addEventListener('change', (event) => {
    const input = event.target.closest('.compare-toggle input');
    if (input === null) return;

    if (input.checked) {
        compareSelected.push(input.dataset.camera);
    } else {
        removeFromCompare(input.dataset.camera);
    }
    updateCompare();
});

compareClear.addEventListener('click', () => {
    compareSelected.length = 0;
    updateCompare();
});

//Сравнение: значения в таблице

const formatCompareValue = (row, camera) => {
    const value = camera[row.key];

    if (value == null) return '—';
    if (typeof value === 'boolean') return value ? 'Да' : 'Нет';
    if (row.key === 'sensor_format' || row.key === 'mount') return value.name;
    if (row.key === 'video_max_resolution') {
        return `${value.toUpperCase()} ${camera.video_max_fps ?? ''}p`;
    }
    if (row.unit === '$') return `$${value}`;
    if (row.unit != null) return `${value} ${row.unit}`;
    return String(value);
};

const bestIndexes = (values, better) => {
    if (better == null) return [];

    const known = values.filter((value) => value != null);
    if (known.length < 2) return [];

    const target = better === 'higher' ? Math.max(...known) : Math.min(...known);
    if (known.every((value) => value === target)) return [];

    const result = [];
    values.forEach((value, index) => {
        if (value === target) result.push(index);
    });
    return result;
};

const compareNumber = (value) => {
    if (value == null) return null;
    return Number(value);
};

//Сравнение: таблица

const renderCompareSection = (title, columns) => {
    const tr = createEl('tr', 'compare-table__section');
    const th = createEl('th', '', title);
    th.colSpan = columns;
    tr.append(th);
    return tr;
};

const renderCompareRow = (label, texts, values, better) => {
    const tr = createEl('tr');
    const th = createEl('th', '', label);
    th.scope = 'row';
    tr.append(th);

    const best = bestIndexes(values, better);
    texts.forEach((text, index) => {
        const td = createEl('td', '', text);
        if (best.includes(index)) td.classList.add('is-best');
        tr.append(td);
    });
    return tr;
};

const renderCompareTable = (response) => {
    const list = response.data;
    const columns = list.length + 1;

    const thead = createEl('thead');
    const headRow = createEl('tr');
    const corner = createEl('th');
    corner.scope = 'col';
    headRow.append(corner);
    for (const camera of list) {
        const th = createEl('th', '', `${camera.brand.name} ${camera.model}`);
        th.scope = 'col';
        const remove = createEl('button', 'compare-remove');
        remove.type = 'button';
        remove.dataset.camera = `${camera.brand.slug}:${camera.slug}`;
        remove.setAttribute('aria-label', 'Убрать');
        th.append(remove);
        headRow.append(th);
    }
    thead.append(headRow);

    const tbody = createEl('tbody');
    tbody.append(renderCompareSection('Характеристики', columns));
    for (const row of response.meta.rows) {
        tbody.append(renderCompareRow(
            row.label,
            list.map((camera) => formatCompareValue(row, camera)),
            list.map((camera) => compareNumber(camera[row.key])),
            row.better,
        ));
    }

    tbody.append(renderCompareSection('Соответствие сценариям', columns));
    for (const useCase of response.meta.use_cases) {
        const values = list.map((camera) => camera.matches[useCase.slug] ?? null);
        tbody.append(renderCompareRow(
            useCase.name,
            values.map((value) => (value == null ? '—' : `${value}%`)),
            values,
            'higher',
        ));
    }

    compareTable.replaceChildren(thead, tbody);
};

const loadCompare = async () => {
    compareTable.replaceChildren(createEl('caption', '', 'Загрузка, подождите'));
    try {
        renderCompareTable(await compareCameras(compareSelected));
    } catch (error) {
        compareTable.replaceChildren(createEl('caption', '', error.message));
    }
};

//Сравнение: окно

compareOpen.addEventListener('click', () => {
    compareDialog.showModal();
    loadCompare();
});

compareClose.addEventListener('click', () => {
    compareDialog.close();
});

compareTable.addEventListener('click', (event) => {
    const remove = event.target.closest('.compare-remove');
    if (remove === null) return;

    removeFromCompare(remove.dataset.camera);
    updateCompare();

    if (compareSelected.length < 2) {
        compareDialog.close();
    } else {
        loadCompare();
    }
});


//Сравнение объективов: панель и флажки
const updateLensCompare = () => {
    lensCompareBar.hidden = lensCompareSelected.length === 0;
    lensCompareCount.textContent = lensCompareSelected.length;
    lensCompareOpen.disabled = lensCompareSelected.length < 2;

    for (const input of cameras.querySelectorAll('.lens-compare-toggle input')) {
        input.checked = lensCompareSelected.includes(input.dataset.lens);
        input.disabled = !input.checked && lensCompareSelected.length >= MAX_COMPARE;
    }
};

const removeFromLensCompare = (key) => {
    const index = lensCompareSelected.indexOf(key);
    if (index !== -1) lensCompareSelected.splice(index, 1);
};

cameras.addEventListener('change', (event) => {
    const input = event.target.closest('.lens-compare-toggle input');
    if (input === null) return;

    if (input.checked) {
        lensCompareSelected.push(input.dataset.lens);
    } else {
        removeFromLensCompare(input.dataset.lens);
    }
    updateLensCompare();
});

lensCompareClear.addEventListener('click', () => {
    lensCompareSelected.length = 0;
    updateLensCompare();
});


//Сравнение объективов: значения в таблице
const formatLensCompareValue = (row, lens) => {
    if (row.key === 'focal') {
        return lens.focal_min_mm == null ? '—' : formatFocal(lens);
    }
    if (row.key === 'focal_equiv') {
        if (lens.focal_equiv_min_mm == null) return '—';
        return formatFocal({ focal_min_mm: lens.focal_equiv_min_mm, focal_max_mm: lens.focal_equiv_max_mm });
    }
    if (row.key === 'aperture_wide') {
        return lens.aperture_wide == null ? '—' : formatAperture(lens);
    }

    const value = lens[row.key];
    if (value == null) return '—';
    if (typeof value === 'boolean') return value ? 'Да' : 'Нет';
    if (row.key === 'designed_for_format' || row.key === 'mount') return value.name;
    if (row.unit === '$') return `$${value}`;
    if (row.unit != null) return `${value} ${row.unit}`;
    return String(value);
};

const lensCompareValue = (row, lens) => {
    if (row.key === 'focal') return compareNumber(lens.focal_min_mm);
    if (row.key === 'focal_equiv') return compareNumber(lens.focal_equiv_min_mm);
    const value = lens[row.key];
    if (typeof value === 'boolean') return Number(value);
    if (typeof value === 'object' && value !== null) return null;
    return compareNumber(value);
};


//Сравнение объективов: таблица
const renderLensCompareTable = (response) => {
    const list = response.data;
    const columns = list.length + 1;

    const thead = createEl('thead');
    const headRow = createEl('tr');
    const corner = createEl('th');
    corner.scope = 'col';
    headRow.append(corner);
    for (const lens of list) {
        const th = createEl('th', '', `${lens.brand.name} ${lens.model}`);
        th.scope = 'col';
        const remove = createEl('button', 'compare-remove');
        remove.type = 'button';
        remove.dataset.lens = `${lens.brand.slug}:${lens.mount.slug}:${lens.slug}`;
        remove.setAttribute('aria-label', 'Убрать');
        th.append(remove);
        headRow.append(th);
    }
    thead.append(headRow);

    const tbody = createEl('tbody');
    tbody.append(renderCompareSection('Характеристики', columns));
    for (const row of response.meta.rows) {
        tbody.append(renderCompareRow(
            row.label,
            list.map((lens) => formatLensCompareValue(row, lens)),
            list.map((lens) => lensCompareValue(row, lens)),
            row.better,
        ));
    }

    tbody.append(renderCompareSection('Соответствие сценариям', columns));
    for (const useCase of response.meta.use_cases) {
        const values = list.map((lens) => lens.matches[useCase.slug] ?? null);
        tbody.append(renderCompareRow(
            useCase.name,
            values.map((value) => (value == null ? '—' : `${value}%`)),
            values,
            'higher',
        ));
    }

    lensCompareTable.replaceChildren(thead, tbody);
};

const loadLensCompare = async () => {
    lensCompareTable.replaceChildren(createEl('caption', '', 'Загрузка, подождите'));
    try {
        renderLensCompareTable(await compareLenses(lensCompareSelected));
    } catch (error) {
        lensCompareTable.replaceChildren(createEl('caption', '', error.message));
    }
};


//Сравнение объективов: окно
lensCompareOpen.addEventListener('click', () => {
    lensCompareDialog.showModal();
    loadLensCompare();
});

lensCompareClose.addEventListener('click', () => {
    lensCompareDialog.close();
});

lensCompareTable.addEventListener('click', (event) => {
    const remove = event.target.closest('.compare-remove');
    if (remove === null) return;

    removeFromLensCompare(remove.dataset.lens);
    updateLensCompare();

    if (lensCompareSelected.length < 2) {
        lensCompareDialog.close();
    } else {
        loadLensCompare();
    }
});


loadCameras();

loadCases();

loadMounts();