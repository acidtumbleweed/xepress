<?php

/*
 * xepress front controller. Point your web server's document root here (or see README for subdirectory installs).
 */

use Xepress\App;
use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Security\NativeSession;

// A sub-site's front door (sub/<name>/index.php) defines XEPRESS_SITE as its folder and runs this file.
$site = defined('XEPRESS_SITE') ? XEPRESS_SITE : null;

// The PHP development server serves files like assets/admin.css directly.
if (PHP_SAPI === 'cli-server' && is_file(($site ?? __DIR__) . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)))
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
$config = Config::Load($root, $site);
// With sub-sites, one sign-in cookie for the domain and its subdomains (sessions kept in the main site's storage).
// (Only when this request is on that domain: visited some other way, the cookie stays this address's own.)
$domain = $config->CookieDomain();
$host = preg_replace('/:\d+$/', '', $request->host);
if ($domain !== '' && $host !== ltrim($domain, '.') && !str_ends_with($host, $domain))
    $domain = '';
$session = new NativeSession($request->secure, $request->assetBase . '/', $domain, $config->Main()->storage . '/sessions');
$app = new App($config, $session);
$app->Handle($request)->Send();
