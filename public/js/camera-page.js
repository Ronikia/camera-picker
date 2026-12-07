// Страница камеры: /cameras/{brand}/{slug}
import { getCamera, getLenses } from './api.js';
import {
    el, parsePath, num, yesNo, price, range, aperture, lensUrl, renderSpecGroups, renderHeading,
    renderCommon, renderRelatedItem, showDetail, showNotFound, handleError,
} from './detail.js';

const BODY_TYPES = {
    mirrorless: 'Беззеркальная',
    dslr: 'Зеркальная',
    rangefinder: 'Дальномерная',
    compact: 'Компакт',
};

const renderCamera = (camera) => {
    renderHeading(camera, 'Камера');

    const video = camera.video_max_resolution != null
        ? `${camera.video_max_resolution.toUpperCase()}${camera.video_max_fps != null ? ` ${camera.video_max_fps}p` : ''}`
        : null;
    let ibis = yesNo(camera.ibis);
    if (camera.ibis && camera.ibis_stops != null) {
        ibis = `да, ${camera.ibis_stops} ступ.`;
    }

    renderSpecGroups(document.getElementById('detail-specs'), [
        { title: 'Матрица', rows: [
            ['Формат', camera.sensor_format?.name],
            ['Разрешение', num(camera.megapixels, 'Мп')],
            ['Макс. ISO', camera.iso_max],
        ] },
        { title: 'Съёмка', rows: [
            ['Серия', num(camera.burst_fps, 'к/с')],
            ['Стабилизация матрицы', ibis],
        ] },
        { title: 'Видео', rows: [['Максимум', video]] },
        { title: 'Корпус', rows: [
            ['Тип', BODY_TYPES[camera.body_type] ?? camera.body_type],
            ['Байонет', camera.mount?.name ?? 'несъёмный объектив'],
            ['Защита от влаги и пыли', yesNo(camera.weather_sealed)],
            ['Вес', num(camera.weight_g, 'г')],
        ] },
        { title: 'Цена и год', rows: [
            ['Цена на старте', price(camera.price_usd)],
            ['Год выхода', camera.release_year],
        ] },
    ]);

    renderCommon(camera);
    showDetail();
};

const loadLenses = async (camera) => {
    // У компакта нет байонета — блока нет
    if (camera.mount == null) {
        return;
    }
    const section = document.getElementById('detail-related');
    const list = document.getElementById('detail-related-list');
    try {
        const response = await getLenses({ camera: `${camera.brand.slug}:${camera.slug}`, limit: 100 });
        for (const lens of response.data) {
            const focal = range(lens.focal_min_mm, lens.focal_max_mm, 'мм');
            list.append(renderRelatedItem(
                lensUrl(lens),
                `${lens.brand.name} ${lens.model}`,
                [focal, aperture(lens)].filter(Boolean).join(' · '),
                lens.compatibility,
            ));
        }
        document.getElementById('detail-related-count').textContent = `(${response.meta.total})`;
        if (response.data.length === 0) {
            list.append(el('li', 'related__empty', 'Совместимых объективов в каталоге пока нет.'));
        }
    } catch {
        list.append(el('li', 'related__empty', 'Не удалось загрузить список объективов.'));
    }
    section.hidden = false;
};

const init = async () => {
    const path = parsePath('cameras', 2);
    if (path === null) {
        showNotFound();
        return;
    }
    try {
        const { data } = await getCamera(path[0], path[1]);
        renderCamera(data);
        loadLenses(data);
    } catch (error) {
        handleError(error);
    }
};

init();
