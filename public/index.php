<?php


/**
 * This makes our life easier when dealing with paths. Everything is relative
 * to the application root now.
 */
chdir(dirname(__DIR__));

// Decline static file requests back to the PHP built-in webserver
if (php_sapi_name() === 'cli-server') {
    $path = realpath(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if (__FILE__ !== $path && is_file($path)) {
        return false;
    }
    unset($path);
}

// Scripts cannot read the session cookie, and other sites cannot send it with a form.
// On an HTTPS site it never goes over plain HTTP. An ID that the server did not make
// is refused.
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_secure', ($_SERVER['HTTPS'] ?? 'off') === 'off' ? '0' : '1');
ini_set('session.use_strict_mode', '1');

// Setup autoloading
include __DIR__ . '/../vendor/autoload.php';

// Run the application!
//Laminas\Mvc\Application::init(require 'config/application.config.php')->run();

// Config
$appConfig = include 'config/application.config.php';
if (file_exists('config/development.config.php')) {
    $appConfig = Laminas\Stdlib\ArrayUtils::merge($appConfig, include 'config/development.config.php');
}

// Run the application!
Laminas\Mvc\Application::init($appConfig)->run();
