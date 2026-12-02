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
 * @param {Object} [filters] { use_case, brand, mount, type, sensor, limit, offset } — пустые значения пропускаются
 * @param {AbortSignal} [signal] чтобы отменить запрос (AbortController)
 * @returns {Promise<{data: Array<Object>, meta: {total: number, limit: number, offset: number}}>}
 *          у камеры есть match — процент соответствия сценарию (null, если use_case не задан)
 * @throws {Error} с текстом ошибки от API (например, неверный параметр)
 */
export function getCameras(filters = {}, signal) {
    return request('/api/cameras', filters, signal);
}

/**
 * GET-запрос к API: параметры → query string, ответ → JSON, ошибка API → Error.
 */
async function request(path, params, signal) {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value !== '' && value !== null && value !== undefined) {
            query.set(key, value);
        }
    }

    const url = query.size > 0 ? `${path}?${query}` : path;
    const response = await fetch(url, { signal });
    const body = await response.json();

    if (!response.ok) {
        throw new Error(body.error?.message ?? `HTTP ${response.status}`);
    }

    return body;
}
