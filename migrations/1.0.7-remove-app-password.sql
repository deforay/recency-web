-- 1.0.7: nothing uses this old password column.
ALTER TABLE `users` DROP COLUMN `app_password`;
