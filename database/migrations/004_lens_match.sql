-- 004: процент соответствия объектива сценарию (как 003 для камер).
--  - lens_use_cases.match (0–100) — расчётное значение (характеристики + оценка ИИ),
--    пересчитывается scripts/recalc-match.php и автоматически после импорта;
--  - score (оценка ИИ 1–5) становится необязательной: строка может содержать только расчёт.

ALTER TABLE lens_use_cases ALTER COLUMN score DROP NOT NULL;

ALTER TABLE lens_use_cases
    ADD COLUMN match SMALLINT NOT NULL DEFAULT 0 CHECK (match BETWEEN 0 AND 100);

-- Выборка «объективы для сценария, по убыванию соответствия»
CREATE INDEX lens_use_cases_match_idx ON lens_use_cases (use_case_id, match DESC);
