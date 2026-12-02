<?php

/*
 * xepress front controller. Point your web server's document root here (or see README for subdirectory installs).
 */

use Xepress\App;
use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Security\NativeSession;

// The PHP development server serves files like assets/admin.css directly.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)))
    return false;

$root = dirname(__DIR__);
if (!is_file("$root/vendor/autoload.php"))
{
    http_response_code(503);
    exit('Run `composer install` in ' . $root . ' to finish setting up xepress.');
}
require "$root/vendor/autoload.php";

// Files and folders xepress makes (builds, uploads, storage) are group-writable, so the web server (www-data) and the
// person running commands, both in the group, can each update what the other made. See README "Install on a server".
umask(0002);

$request = Request::FromGlobals();
$app = new App(Config::Load($root), new NativeSession($request->secure, $request->assetBase . '/'));
$app->Handle($request)->Send();
