// Запросы к API. Здесь нет работы с DOM — только данные.
// Формат ответов — docs/development.md (раздел API).

/**
 * Сценарии съёмки по порядку.
 *
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: Array<{slug: string, name: string, description: ?string, cameras_count: number}>}>}
 * @throws {Error} с текстом ошибки от API
 */
export function getUseCases(signal) {
    return request('/api/use-cases', {}, signal);
}

/**
 * Список камер.
 *
 * @param {Object} [filters] { use_case, brand, mount, type, sensor, lens, price_min, price_max, limit, offset }
 *        lens — 'бренд:байонет:slug' объектива: только совместимые камеры, у каждой поле compatibility
 *        mount, type, sensor — строка или массив строк (несколько значений = ИЛИ): { mount: ['sony-e', 'canon-rf'] }
 *        пустые значения и пустые массивы пропускаются
 * @param {AbortSignal} [signal] чтобы отменить запрос (AbortController)
 * @returns {Promise<{data: Array<Object>, meta: {total: number, limit: number, offset: number}}>}
 *          у камеры есть match — процент соответствия сценарию (null, если use_case не задан)
 * @throws {Error} с текстом ошибки от API (например, неверный параметр)
 */
export function getCameras(filters = {}, signal) {
    return request('/api/cameras', filters, signal);
}

/**
 * Счётчики для панели фильтров — принимает те же фильтры, что getCameras (limit/offset не нужны).
 * Счётчик каждой группы учитывает все остальные фильтры, кроме своей группы.
 *
 * @param {Object} [filters]
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: {
 *     mounts:  Array<{slug: string, name: string, count: number}>,
 *     sensors: Array<{code: string, name: string, count: number}>,
 *     types:   Array<{code: string, name: string, count: number}>,
 *     price:   {min: ?number, max: ?number}
 * }}>}
 */
export function getCameraFacets(filters = {}, signal) {
    const { limit, offset, ...rest } = filters; // пагинация счётчикам не нужна
    return request('/api/cameras/facets', rest, signal);
}

/**
 * Сравнение камер: полные данные + проценты по всем сценариям.
 *
 * @param {string[]} items ключи камер 'бренд:slug', не больше 4: ['sony:a7-iv', 'nikon:z6-iii']
 * @param {AbortSignal} [signal]
 * @returns {Promise<{
 *     data: Array<Object>,   // камеры в порядке items; у каждой matches: { portrait: 91, ... }
 *     meta: {
 *         rows: Array<{key: string, label: string, unit: ?string, better: 'higher'|'lower'|null}>,
 *         use_cases: Array<{slug: string, name: string}>
 *     }
 * }>}
 */
export function compareCameras(items, signal) {
    return request('/api/cameras/compare', { items }, signal);
}

/**
 * Сравнение объективов (2–4 штуки), данные для таблицы.
 *
 * @param {string[]} items ключи 'бренд:байонет:slug', не больше 4: ['sony:sony-e:fe-85-f1-8', 'sigma:sony-e:85-f1-4-dg-dn']
 * @param {AbortSignal} [signal]
 * @returns {Promise<{
 *     data: Array<Object>,   // объективы в порядке items; у каждого matches: { portrait: 87, ... }
 *     meta: {
 *         rows: Array<{key: string, label: string, unit: ?string, better: 'higher'|'lower'|null}>,
 *         use_cases: Array<{slug: string, name: string}>
 *     }
 * }>}
 */
export function compareLenses(items, signal) {
    return request('/api/lenses/compare', { items }, signal);
}

/**
 * Список объективов.
 *
 * @param {Object} [filters] { use_case, brand, mount, kind, camera, price_min, price_max, limit, offset }
 *        mount, kind — строка или массив строк; kind: 'prime' (фикс) | 'zoom'
 *        camera — 'бренд:slug' камеры ('sony:a7-iv'): только совместимые объективы,
 *        у каждого поле compatibility, а в meta.camera — сама камера
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: Array<Object>, meta: {total: number, limit: number, offset: number}}>}
 *          у объектива есть match (null без use_case), kind, focal_equiv_min_mm / focal_equiv_max_mm
 */
export function getLenses(filters = {}, signal) {
    return request('/api/lenses', filters, signal);
}

/**
 * Счётчики для панели фильтров объективов — те же фильтры, что getLenses.
 *
 * @param {Object} [filters]
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: {
 *     mounts: Array<{slug: string, name: string, count: number}>,
 *     kinds:  Array<{code: string, name: string, count: number}>,
 *     price:  {min: ?number, max: ?number}
 * }}>}
 */
export function getLensFacets(filters = {}, signal) {
    const { limit, offset, ...rest } = filters;
    return request('/api/lenses/facets', rest, signal);
}

/**
 * Одна камера с описанием и всеми сценариями.
 *
 * @param {string} brand slug бренда
 * @param {string} slug slug камеры
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: Object}>} как элемент getCameras + description, source_url, updated_at,
 *          use_cases: [{slug, name, match, score}]
 * @throws {Error} с полем status (404, если камеры нет)
 */
export function getCamera(brand, slug, signal) {
    return request(`/api/cameras/${encodeURIComponent(brand)}/${encodeURIComponent(slug)}`, {}, signal);
}

/**
 * Один объектив с описанием и всеми сценариями.
 *
 * @param {string} brand slug бренда
 * @param {string} mount slug байонета
 * @param {string} slug slug объектива
 * @param {AbortSignal} [signal]
 * @returns {Promise<{data: Object}>} как элемент getLenses + description, source_url, updated_at, use_cases
 * @throws {Error} с полем status (404, если объектива нет)
 */
export function getLens(brand, mount, slug, signal) {
    const path = [brand, mount, slug].map(encodeURIComponent).join('/');
    return request(`/api/lenses/${path}`, {}, signal);
}

/**
 * GET-запрос к API: параметры → query string, ответ → JSON, ошибка API → Error.
 */
async function request(path, params, signal) {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        // Массив → "a,b,c" (так API принимает несколько значений)
        const normalized = Array.isArray(value) ? value.filter((v) => v !== '').join(',') : value;
        if (normalized !== '' && normalized !== null && normalized !== undefined) {
            query.set(key, normalized);
        }
    }

    const url = query.size > 0 ? `${path}?${query}` : path;
    const response = await fetch(url, { signal });
    const body = await response.json();

    if (!response.ok) {
        const error = new Error(body.error?.message ?? `HTTP ${response.status}`);
        error.status = response.status; // чтобы страницы деталей отличали 404 от остальных ошибок
        throw error;
    }

    return body;
}
