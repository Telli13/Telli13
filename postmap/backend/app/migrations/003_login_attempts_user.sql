-- Миграция 3: ограничение попыток входа не только по адресу, но и по аккаунту.
ALTER TABLE login_attempts ADD COLUMN user_id INT UNSIGNED NULL AFTER ip;
ALTER TABLE login_attempts ADD INDEX idx_attempts_user (user_id, attempted_at)
