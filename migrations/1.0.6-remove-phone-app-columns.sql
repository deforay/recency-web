-- 1.0.6: the phone app is gone. These columns held its sign-in tokens and its reminder.
ALTER TABLE `users` DROP COLUMN `auth_token`;
ALTER TABLE `users` DROP COLUMN `secret_key`;
ALTER TABLE `users` DROP COLUMN `qc_sync_in_days`;
