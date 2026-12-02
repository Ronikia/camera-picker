import { getCameras, getUseCases } from './api.js';

//Работа с DOM.
//Формат данных и параметры API — docs/development.md.
//Готовые стили: .card, .brand, .status, .status.error (css/app.css).

const filters = document.getElementById('filters');
const status = document.getElementById('status');
const cameras = document.getElementById('cameras');
const nextCamersBtn = document.getElementById('nextCamersBtn');
const useCasesList = document.getElementById('use-cases'); 
const resultsTitle = document.getElementById('results-title');

const PAGE_SIZE = 10;
let scenatioTap;
let selectedUseCaseName;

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

    const body = createEl('div', 'card__body');
    const mount = camera.mount?.name ?? 'несъёмный объектив';
    const meta = createEl('p', 'card__meta', `Камера · ${mount} · ${camera.sensor_format.name}`);
    const title = createEl('h3', 'card__title', `${camera.brand.name} ${camera.model}`);

    const footer = createEl('div', 'card__footer');
    const price = createEl('span', 'card__price', camera.price_usd != null ? `$${camera.price_usd}` : '');
    const year = createEl('span', 'card__year', camera.release_year ?? '');
    footer.append(price, year);

    body.append(meta, title, renderSpecs(camera), footer);
    li.append(media, body);

    return li;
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


//Выгрузка камер

const loadCameras = async (append = false) => {
    const params = Object.fromEntries(new FormData(filters));
    params.limit = PAGE_SIZE;
    params.use_case = scenatioTap;
    if (append === true) params.offset = cameras.children.length; 
    status.classList.remove('error');
    status.textContent = 'Загрузка, подождите';
    let responseCameras;
    try {
        responseCameras = await getCameras(params);
    } catch (error) {
        status.textContent = error.message;
        status.classList.add('error');
        return;
    }
    if (append !== true) cameras.replaceChildren();
    for (const dataCamera of responseCameras.data) {
        const render = renderCard(dataCamera);

        if (cameras.children.length === 0 && scenatioTap !== undefined) {
        render.classList.add('card--top');
        }

        cameras.append(render);
    }
 
    status.textContent = `Показанно: ${cameras.children.length} из ${responseCameras.meta.total}`;

    nextCamersBtn.hidden = (cameras.children.length >= responseCameras.meta.total);

    if (selectedUseCaseName !== undefined) resultsTitle.textContent = `${selectedUseCaseName} · камер: ${responseCameras.meta.total}`;
    
};

const loadCases = async () => {
    const useCases = await getUseCases();
    for (const dataCase of useCases.data) {
        useCasesList.append(renderUseCase(dataCase));
    }
}

//Обработчик смены фильтра

filters.addEventListener("change", () => {
    loadCameras();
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
    }
    
});

loadCameras();

loadCases();