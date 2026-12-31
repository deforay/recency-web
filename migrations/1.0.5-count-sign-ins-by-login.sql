-- 1.0.5: count failed sign-ins by the typed login. The column compares text in the same
-- way as users.email, so the lock does not show whether an account exists.
DELETE FROM `sign_in_failures`;
ALTER TABLE `sign_in_failures` MODIFY `account` varchar(255) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL;
