-- 1.0.3: a user on 'recency' moves to 'intelis' at sign-in when the password is right in both.
-- intelis_asked marks the login ID and saved password that InteLIS already refused, so
-- InteLIS is asked once. 'never' means an admin moved the user back to Recency.
ALTER TABLE `users` ADD COLUMN `intelis_asked` varchar(64) DEFAULT NULL;
