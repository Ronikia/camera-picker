// Страница объектива: /lenses/{brand}/{mount}/{slug}
import { getLens, getCameras } from './api.js';
import {
    el, parsePath, num, yesNo, price, range, aperture, cameraUrl, renderSpecGroups, renderHeading,
    renderCommon, renderRelatedItem, showDetail, showNotFound, handleError,
} from './detail.js';

const KINDS = { prime: 'Фикс', zoom: 'Зум' };

const renderLens = (lens) => {
    renderHeading(lens, 'Объектив');

    renderSpecGroups(document.getElementById('detail-specs'), [
        { title: 'Оптика', rows: [
            ['Тип', KINDS[lens.kind] ?? lens.kind],
            ['Фокусное', range(lens.focal_min_mm, lens.focal_max_mm, 'мм')],
            ['Эквивалент (35 мм)', range(lens.focal_equiv_min_mm, lens.focal_equiv_max_mm, 'мм')],
            ['Светосила', aperture(lens)],
            ['Рассчитан на формат', lens.designed_for_format?.name],
            ['Байонет', lens.mount?.name],
        ] },
        { title: 'Фокусировка', rows: [
            ['Автофокус', yesNo(lens.autofocus)],
            ['Мин. дистанция', num(lens.min_focus_m, 'м')],
            ['Макс. увеличение', lens.max_magnification != null ? `${lens.max_magnification}×` : null],
        ] },
        { title: 'Корпус', rows: [
            ['Стабилизация', yesNo(lens.stabilization)],
            ['Защита от влаги и пыли', yesNo(lens.weather_sealed)],
            ['Диаметр фильтра', num(lens.filter_mm, 'мм')],
            ['Вес', num(lens.weight_g, 'г')],
        ] },
        { title: 'Цена и год', rows: [
            ['Цена на старте', price(lens.price_usd)],
            ['Год выхода', lens.release_year],
        ] },
    ]);

    renderCommon(lens);
    showDetail();
};

const loadCameras = async (lens) => {
    const section = document.getElementById('detail-related');
    const list = document.getElementById('detail-related-list');
    try {
        const response = await getCameras({
            lens: `${lens.brand.slug}:${lens.mount.slug}:${lens.slug}`,
            limit: 100,
        });
        for (const camera of response.data) {
            list.append(renderRelatedItem(
                cameraUrl(camera),
                `${camera.brand.name} ${camera.model}`,
                [camera.sensor_format?.name, num(camera.megapixels, 'Мп')].filter(Boolean).join(' · '),
                camera.compatibility,
            ));
        }
        document.getElementById('detail-related-count').textContent = `(${response.meta.total})`;
        if (response.data.length === 0) {
            list.append(el('li', 'related__empty', 'Совместимых камер в каталоге пока нет.'));
        }
    } catch {
        list.append(el('li', 'related__empty', 'Не удалось загрузить список камер.'));
    }
    section.hidden = false;
};

const init = async () => {
    const path = parsePath('lenses', 3);
    if (path === null) {
        showNotFound();
        return;
    }
    try {
        const { data } = await getLens(path[0], path[1], path[2]);
        renderLens(data);
        loadCameras(data);
    } catch (error) {
        handleError(error);
    }
};

init();
