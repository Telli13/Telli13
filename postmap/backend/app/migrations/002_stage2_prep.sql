-- Миграция 2: подготовка к этапу 2 (напоминания о гарантии и оферте, несколько пользователей, тарифы).
-- Только структура: логики напоминаний пока нет.
-- Каждая команда — отдельно; если миграция оборвалась на середине, при повторе уже сделанное пропускается.

ALTER TABLE letters ADD COLUMN warranty_until DATE NULL AFTER appointments;
ALTER TABLE letters ADD COLUMN offer_valid_until DATE NULL AFTER warranty_until;
ALTER TABLE letters ADD INDEX idx_letters_warranty (user_id, warranty_until);
ALTER TABLE letters ADD INDEX idx_letters_offer (user_id, offer_valid_until);

ALTER TABLE users ADD COLUMN plan VARCHAR(20) NOT NULL DEFAULT 'free' AFTER lang;

CREATE TABLE IF NOT EXISTS reminders (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  letter_id INT UNSIGNED NULL,
  kind VARCHAR(20) NOT NULL,
  remind_on DATE NOT NULL,
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reminders_due (sent_at, remind_on),
  INDEX idx_reminders_user (user_id, remind_on),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (letter_id) REFERENCES letters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
