-- 1.0.2: a user signs in with the InteLIS password when password_source is 'intelis'.
-- Every user starts on 'recency', which changes nothing.
ALTER TABLE `users` ADD COLUMN `password_source` varchar(10) NOT NULL DEFAULT 'recency';
-- The last password that InteLIS accepted, and when. It works for a few days
-- while InteLIS cannot be reached. server_password stays the Recency password.
ALTER TABLE `users` ADD COLUMN `intelis_password` varchar(255) DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `intelis_verified_at` datetime DEFAULT NULL;
