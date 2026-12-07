// Общий код страниц камеры и объектива. Данные выводятся только через textContent.

/** Создать элемент: el('p', 'class', 'текст') */
export const el = (tag, className = '', text = '') => {
    const node = document.createElement(tag);
    if (className !== '') {
        node.className = className;
    }
    node.textContent = text;
    return node;
};

/**
 * Разобрать путь вида /cameras/brand/slug.
 * @returns {?string[]} сегменты после префикса или null, если путь не подходит
 */
export const parsePath = (prefix, count) => {
    const parts = location.pathname.split('/').filter((part) => part !== '');
    if (parts[0] !== prefix || parts.length !== count + 1) {
        return null;
    }
    try {
        return parts.slice(1).map(decodeURIComponent);
    } catch {
        return null; // битая %-последовательность
    }
};

// Форматирование: null → null (строка не показывается)
export const num = (value, unit) => (value == null ? null : `${value} ${unit}`);
export const yesNo = (value) => (value == null ? null : (value ? 'да' : 'нет'));
export const price = (value) => (value == null ? null : `$${value}`);

export const range = (min, max, unit) => {
    if (min == null || max == null) {
        return null;
    }
    return min === max ? `${min} ${unit}` : `${min}–${max} ${unit}`;
};

export const aperture = (lens) => {
    if (lens.aperture_wide == null || lens.aperture_tele == null) {
        return null;
    }
    return lens.aperture_wide === lens.aperture_tele
        ? `f/${lens.aperture_wide}`
        : `f/${lens.aperture_wide}–${lens.aperture_tele}`;
};

/** Ссылки на страницы деталей */
export const cameraUrl = (camera) =>
    `/cameras/${encodeURIComponent(camera.brand.slug)}/${encodeURIComponent(camera.slug)}`;
export const lensUrl = (lens) =>
    `/lenses/${[lens.brand.slug, lens.mount.slug, lens.slug].map(encodeURIComponent).join('/')}`;

/** Группы характеристик: [{title, rows: [[подпись, значение|null], ...]}]; пустые строки и группы пропускаются */
export const renderSpecGroups = (container, groups) => {
    for (const group of groups) {
        const rows = group.rows.filter(([, value]) => value != null && value !== '');
        if (rows.length === 0) {
            continue;
        }
        const section = el('section', 'spec-group');
        section.append(el('h3', 'spec-group__title', group.title));
        const dl = el('dl', 'spec-list');
        for (const [label, value] of rows) {
            const row = el('div');
            row.append(el('dt', '', label), el('dd', '', String(value)));
            dl.append(row);
        }
        section.append(dl);
        container.append(section);
    }
};

/** Сценарии: полоска match и оценка ИИ, по убыванию match */
export const renderUseCases = (container, useCases) => {
    const sorted = [...useCases].sort((a, b) => b.match - a.match);
    const list = el('ul', 'fit-list');
    for (const useCase of sorted) {
        const item = el('li', 'fit');
        const head = el('div', 'fit__head');
        head.append(el('span', 'fit__name', useCase.name));
        const value = `${useCase.match}%` + (useCase.score != null ? ` · ИИ ${useCase.score}/5` : '');
        head.append(el('span', 'fit__value', value));

        const bar = el('div', 'fit__bar');
        bar.setAttribute('role', 'img');
        bar.setAttribute('aria-label', `${useCase.name}: ${useCase.match}%`);
        const fill = el('span', 'fit__fill');
        fill.style.width = `${Math.max(0, Math.min(100, Number(useCase.match) || 0))}%`;
        bar.append(fill);

        item.append(head, bar);
        list.append(item);
    }
    container.append(list);
};

/** Метки совместимости: кроп-режим, Мп и фокусное на камере */
export const renderCompatTags = (compat) => {
    const tags = el('ul', 'tags');
    if (compat.via === 'native') {
        tags.append(el('li', 'tag tag--ok', 'Родной байонет'));
    } else if (compat.via != null) {
        tags.append(el('li', 'tag', 'Через адаптер'));
    }
    if (compat.crop_mode === true) {
        tags.append(el('li', 'tag tag--warn',
            compat.megapixels_on_camera != null
                ? `Кроп-режим · ${compat.megapixels_on_camera} Мп`
                : 'Кроп-режим'));
    }
    const focal = range(compat.focal_on_camera_min_mm, compat.focal_on_camera_max_mm, 'мм');
    if (focal !== null) {
        tags.append(el('li', 'tag', `На камере: ${focal}`));
    }
    return tags;
};

/** Строка списка совместимости: ссылка + название + метки */
export const renderRelatedItem = (url, title, subtitle, compat) => {
    const li = el('li', 'related__item');
    const link = el('a', 'related__link', title);
    link.href = url;
    li.append(link);
    if (subtitle) {
        li.append(el('span', 'related__meta', subtitle));
    }
    if (compat != null) {
        li.append(renderCompatTags(compat));
    }
    return li;
};

/** «Источник» (только http/https) и дата обновления */
export const renderSource = (container, data) => {
    if (data.source_url) {
        try {
            const url = new URL(data.source_url);
            if (url.protocol === 'http:' || url.protocol === 'https:') {
                const link = el('a', '', `Источник: ${url.hostname}`);
                link.href = url.href;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                container.append(link);
            }
        } catch {
            // некорректный URL — просто не показываем
        }
    }
    if (data.updated_at) {
        const date = new Date(data.updated_at);
        if (!Number.isNaN(date.getTime())) {
            container.append(el('span', '', `Обновлено: ${date.toLocaleDateString('ru-RU')}`));
        }
    }
};

/** Заголовок: бренд + модель, бейдж «проверено», title страницы */
export const renderHeading = (data, kindLabel) => {
    document.title = `${data.brand.name} ${data.model}`;
    document.getElementById('detail-kind').textContent = kindLabel;
    const title = document.getElementById('detail-title');
    title.textContent = `${data.brand.name} ${data.model}`;
    if (data.verified) {
        title.append(' ', el('span', 'tag tag--ok detail__verified', 'проверено'));
    }
};

/** Сообщение вместо контента (не найдено / ошибка) */
export const showMessage = (text, withLink = true) => {
    const status = document.getElementById('detail-status');
    status.textContent = text;
    if (withLink) {
        const link = el('a', '', 'Перейти в каталог');
        link.href = '/#catalog';
        status.append(' ', link);
    }
    status.hidden = false;
    document.getElementById('detail').hidden = true;
};

export const showNotFound = () => {
    document.title = 'Страница не найдена';
    showMessage('Страница не найдена.');
};

/** Показать контент, скрыть статус */
export const showDetail = () => {
    document.getElementById('detail-status').hidden = true;
    document.getElementById('detail').hidden = false;
};

/** Общая заливка: описание, сценарии, источник */
export const renderCommon = (data) => {
    const description = document.getElementById('detail-description');
    if (data.description) {
        description.append(el('p', '', data.description));
    } else {
        description.hidden = true;
    }
    renderUseCases(document.getElementById('detail-usecases'), data.use_cases ?? []);
    renderSource(document.getElementById('detail-source'), data);
};

/** Обработка ошибки загрузки: 404 → «не найдено» */
export const handleError = (error) => {
    // 400 — кривой slug в адресе: для посетителя это тоже «не найдено»
    if (error.status === 404 || error.status === 400) {
        showNotFound();
    } else {
        showMessage(`Не удалось загрузить данные: ${error.message}`);
    }
};
