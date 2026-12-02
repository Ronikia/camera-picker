-- 003: процент соответствия камеры сценарию.
--  - camera_use_cases.match (0–100) — расчётное значение (характеристики + оценка ИИ),
--    пересчитывается scripts/recalc-match.php и автоматически после импорта;
--  - score (оценка ИИ 1–5) становится необязательной: строка может содержать только расчёт;
--  - короткие описания сценариев для карточек на главной.

ALTER TABLE camera_use_cases ALTER COLUMN score DROP NOT NULL;

ALTER TABLE camera_use_cases
    ADD COLUMN match SMALLINT NOT NULL DEFAULT 0 CHECK (match BETWEEN 0 AND 100);

-- Выборка «камеры для сценария, по убыванию соответствия»
DROP INDEX camera_use_cases_use_case_idx;
CREATE INDEX camera_use_cases_match_idx ON camera_use_cases (use_case_id, match DESC);

UPDATE use_cases AS u SET description = d.description
FROM (VALUES
    ('portrait',  'Боке, светосила, глаз-АФ'),
    ('landscape', 'Разрешение, ДД, широкий угол'),
    ('street',    'Компактность, тихий затвор'),
    ('sport',     'Серия 20+ к/с, трекинг'),
    ('wildlife',  'Серия, разрешение, защита'),
    ('event',     'Высокие ISO, стабилизация'),
    ('video',     '4K 60p, стабилизация, лог'),
    ('travel',    'Лёгкий комплект, погодозащита'),
    ('macro',     '1:1, фокус-брекетинг'),
    ('astro',     'Светосила, высокие ISO')
) AS d (slug, description)
WHERE u.slug = d.slug;
