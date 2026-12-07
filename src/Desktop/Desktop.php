<?php

namespace Xepress\Desktop;

use Xepress\Config;
use Xepress\Content\ContentImport;
use Xepress\Content\ContentPackage;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Http\Request;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;
use Xepress\Theme\Themes;

/**
 * Desktop mode: xepress as a phpxe-desktop app for the person signed in to the computer (xe-journal). The computer's
 * own sign-in is the gate: the site installs itself on the first request and signs its owner in, so there is no
 * password to remember. An optional lock (a passphrase, `desktop_lock` in storage/config.php, never a setting so it's
 * never exported) asks for it once per run of the app and after "Lock".
 *
 * On only when all of these hold, so a web server with XEPRESS_DESKTOP set by mistake never signs anyone in:
 * XEPRESS_DESKTOP=1, PHPXE_DESKTOP=1 and a PHPXE_TOKEN (phpxe-desktop's per-run token: its router refuses any request
 * without it), and the request comes from this computer.
 *
 * The app's manifest may set XEPRESS_DESKTOP_TITLE, XEPRESS_DESKTOP_TAGLINE, XEPRESS_DESKTOP_THEME (a theme's slug)
 * and XEPRESS_DESKTOP_CONTENT (a pack in content/<name>) for the first start, and XEPRESS_DESKTOP_OWNER (the owner's
 * name; else the computer account's full name).
 */
final class Desktop
{
    /** The owner's made-up address (never sent anywhere: mail is off). */
    public const EMAIL = 'owner@desktop.invalid';

    public static function On(Request $request): bool
    {
        if (!self::Flag('XEPRESS_DESKTOP') || getenv('PHPXE_DESKTOP') !== '1' || (string)getenv('PHPXE_TOKEN') === '')
            return false;
        return in_array($request->ip, ['127.0.0.1', '::1'], true) || ($request->ip === '' && PHP_SAPI === 'cli');
    }

    private static function Flag(string $name): bool
    {
        return in_array(strtolower((string)getenv($name)), ['1', 'true', 'on', 'yes'], true);
    }

    /** The owner's name: XEPRESS_DESKTOP_OWNER, else the computer account's full name, else its login name. */
    public static function OwnerName(): string
    {
        $name = trim((string)getenv('XEPRESS_DESKTOP_OWNER'));
        if ($name === '' && function_exists('posix_getpwuid') && is_array($account = posix_getpwuid(posix_geteuid())))
            $name = trim(explode(',', (string)($account['gecos'] ?? ''))[0]) ?: (string)($account['name'] ?? '');
        $name = $name !== '' ? $name : trim((string)(getenv('USER') ?: getenv('USERNAME')));
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '', 0, 80) ?: 'Me';
    }

    /**
     * Installs the site without asking: a SQLite database, the owner (a random password nobody needs), the title,
     * theme and content the app starts with, email off. Returns the new configuration.
     */
    public static function Install(Config $config, Request $request): Config
    {
        @mkdir($config->storage, 0775, true);
        $database = 'xepress-' . bin2hex(random_bytes(8)) . '.sqlite';
        $db = Database::Sqlite($config->storage . '/' . $database);
        Schema::Upgrade($db->Pdo(), $db->Driver());
        $users = new UserRepository($db);
        $userId = $users->Create(self::OwnerName(), self::EMAIL, bin2hex(random_bytes(24)), Roles::OWNER);
        $users->Verified($userId);
        $settings = new SettingsRepository($db);
        $settings->Save(['site_base' => $request->base, 'site_asset_base' => $request->assetBase, 'registration' => 'closed']);

        $imported = false;
        $packs = ContentPackage::Bundled($config->root);
        $pack = (string)getenv('XEPRESS_DESKTOP_CONTENT');
        if ($pack !== '' && isset($packs[$pack]))
            try
            {
                $result = (new ContentImport($db, $config, $request->base, $request->assetBase))->Apply(ContentPackage::Open($packs[$pack]['path']), ContentImport::DEFAULTS, $userId);
                $imported = $result['applied'];
                if (!$imported)
                    error_log('xepress: the desktop content pack has problems: ' . implode(' ', $result['errors']));
            }
            catch (\Throwable $e)
            {
                error_log('xepress: the desktop content pack: ' . $e->getMessage());
            }
        $title = trim((string)getenv('XEPRESS_DESKTOP_TITLE'));
        $tagline = trim((string)getenv('XEPRESS_DESKTOP_TAGLINE'));
        $settings->Save(($title !== '' || !$imported ? ['title' => $title !== '' ? $title : 'My site'] : [])
            + ($tagline !== '' ? ['tagline' => $tagline] : []));

        $theme = (string)getenv('XEPRESS_DESKTOP_THEME');
        if ($theme !== '' && ($found = ($themes = new Themes($config))->Get($theme)) !== null)
            try
            {
                if (!$themes->IsBuilt($found->slug))
                    $themes->Build($found);
                $settings->Save(['theme' => $found->slug]);
            }
            catch (\Throwable $e)
            {
                error_log("xepress: the desktop theme $theme: " . $e->getMessage());
            }

        return $config->Write(['database' => $database, 'installed' => gmdate('Y-m-d H:i:s'), 'version' => Config::VERSION,
            'desktop' => true, 'mail' => ['transport' => 'off'] + \Xepress\Mail\MailConfig::DEFAULTS, 'updates' => false]);
    }

    /** The site's owner (the person at this computer). */
    public static function Owner(Database $db, UserRepository $users): ?array
    {
        $id = $db->Value('SELECT id FROM users WHERE role = ? AND status = ? ORDER BY id LIMIT 1', [Roles::OWNER, 'active']);
        return $id === null ? null : $users->Find((int)$id);
    }

    // region The lock

    public static function Locked(Config $config): bool
    {
        return is_string($config->installation['desktop_lock'] ?? null) && $config->installation['desktop_lock'] !== '';
    }

    public static function CheckLock(Config $config, string $passphrase): bool
    {
        return self::Locked($config) && $passphrase !== '' && password_verify($passphrase, $config->installation['desktop_lock']);
    }

    /** Sets (a passphrase) or removes (null) the lock; returns the new configuration. */
    public static function SetLock(Config $config, ?string $passphrase): Config
    {
        $installation = $config->installation ?? [];
        unset($installation['desktop_lock']);
        if ($passphrase !== null)
            $installation['desktop_lock'] = password_hash($passphrase, PASSWORD_DEFAULT);
        return $config->Write($installation);
    }

    /** What an unlocked session carries: this run of the app (a new run asks again). */
    public static function RunKey(): string
    {
        return hash('sha256', 'xepress desktop run|' . getenv('PHPXE_TOKEN'));
    }

    // endregion
}
