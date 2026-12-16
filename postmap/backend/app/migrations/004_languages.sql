-- Миграция 4: языки. Язык по умолчанию — нидерландский; у письма запоминаем, на каком языке ИИ написал объяснение.
ALTER TABLE users ALTER lang SET DEFAULT 'nl';
ALTER TABLE letters ADD COLUMN summary_lang VARCHAR(5) NULL AFTER summary;
-- на каком языке написано само письмо (ИИ определяет: nl, ru, pl…)
ALTER TABLE letters ADD COLUMN letter_lang VARCHAR(5) NULL AFTER summary_lang;
-- старые письма: объяснение было написано на языке, который тогда стоял у пользователя (лучшая догадка)
UPDATE letters l JOIN users u ON u.id = l.user_id SET l.summary_lang = u.lang WHERE l.summary_lang IS NULL AND l.status IN ('filed', 'needs_review')
