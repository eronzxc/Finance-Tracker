-- Sentimo budgeting prototype: run once in phpMyAdmin (database: personal_finance)

CREATE TABLE IF NOT EXISTS `budget_settings` (
  `user_id`     int(11)       NOT NULL,
  `allowance`   decimal(10,2) NOT NULL DEFAULT 0.00,
  `cycle_start` date          NOT NULL,
  `cycle_end`   date          NOT NULL,
  `updated_at`  timestamp     NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  CONSTRAINT `budget_settings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `category_limits` (
  `user_id`      int(11)       NOT NULL,
  `category_id`  int(11)       NOT NULL,
  `limit_amount` decimal(10,2) NOT NULL,
  PRIMARY KEY (`user_id`,`category_id`),
  KEY `category_id` (`category_id`),
  CONSTRAINT `category_limits_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `category_limits_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Optional starter categories (shared by all accounts; names are UNIQUE so duplicates are skipped)
INSERT IGNORE INTO `categories` (`name`, `type`) VALUES
  ('Allowance', 'income'), ('Part-time Pay', 'income'), ('Other Income', 'income'),
  ('Food', 'expense'), ('Transportation', 'expense'), ('Essentials', 'expense'),
  ('School', 'expense'), ('Load & Data', 'expense'), ('Leisure', 'expense');

-- Account type: 0 = student (allowance only), 1 = working student / earner (income tracking shown)
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `has_income` tinyint(1) NOT NULL DEFAULT 0;
