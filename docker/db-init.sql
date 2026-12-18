-- Runs once, when the MariaDB volume is first initialised (after the
-- application user has been created by the image entrypoint).
--
-- Separate database for the PHPUnit integration suite so tests never touch
-- the demo site's data. The grant also allows the app user to (re)create the
-- database itself, which the phpunit entrypoint relies on.
CREATE DATABASE IF NOT EXISTS `wordpress_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
GRANT ALL PRIVILEGES ON `wordpress_test`.* TO 'wordpress'@'%';
FLUSH PRIVILEGES;
