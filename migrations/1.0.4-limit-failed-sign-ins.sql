-- 1.0.4: an account is locked for 15 minutes after 5 wrong passwords.
-- The app deletes the rows older than 15 minutes at each sign-in.
CREATE TABLE IF NOT EXISTS `sign_in_failures` (
  `account` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `attempts` int NOT NULL,
  `last_attempt_at` datetime NOT NULL,
  PRIMARY KEY (`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
