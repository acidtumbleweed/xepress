<?php

namespace Xepress\Security;

use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Repository\AdminLog;

/**
 * The door every change to theme code goes through (saving, adding or deleting a theme file, submitting a theme):
 *
 *   1. the server allows it: storage/config.php doesn't say 'theme_code' => false (Config::ThemeCode)
 *   2. the owner confirmed their password in the last 15 minutes (signing in counts), or sends it with this request
 *
 * so a stolen session cookie or a script injected into the admin isn't enough to change the code visitors' browsers
 * run. Each change, and each refusal, goes into the admin log.
 */
final class CodeGate
{
    public const OFF = 'off';
    public const CONFIRM = 'confirm';

    public function __construct(
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly AdminLog $log,
    ) {}

    public function Enabled(): bool
    {
        return $this->config->ThemeCode();
    }

    /** True when a change can go ahead without asking for the password. */
    public function Ready(): bool
    {
        return $this->Enabled() && $this->auth->Confirmed();
    }

    /**
     * Null when the change may go ahead (a password sent along confirms it), else why not:
     * ['reason' => off|confirm, 'message' => ...].
     *
     * @return array{reason: string, message: string}|null
     */
    public function Check(Request $request, string $what): ?array
    {
        if (!$this->Enabled())
        {
            $this->Log($request, 'code.refused', $what, 'Theme code changes are switched off on this server.');
            return ['reason' => self::OFF, 'message' => 'Changing theme code from the admin is switched off on this server (\'theme_code\' => false in storage/config.php).'];
        }
        return $this->Confirmation($request);
    }

    /** True when plugins (PHP) can be installed and switched on from the admin on this server. */
    public function PluginsAllowed(): bool
    {
        return $this->config->PluginCode();
    }

    /** Like Check(), for installing or enabling plugins: 'plugin_code' => false switches it off. */
    public function CheckPlugin(Request $request, string $what): ?array
    {
        if (!$this->PluginsAllowed())
        {
            $this->Log($request, 'code.refused', $what, 'Plugin code is switched off on this server.');
            return ['reason' => self::OFF, 'message' => 'Installing and switching on plugins is switched off on this server (\'plugin_code\' => false in storage/config.php).'];
        }
        return $this->Confirmation($request);
    }

    private function Confirmation(Request $request): ?array
    {
        if ($this->auth->Confirmed())
            return null;
        $password = (string)($request->post['password'] ?? '');
        if ($password !== '')
            return $this->Confirm($request, $password) ? null
                : ['reason' => self::CONFIRM, 'message' => 'That password isn\'t right.'];
        return ['reason' => self::CONFIRM, 'message' => 'Confirm your password to change theme code (it lasts 15 minutes).'];
    }

    /** Checks the password again, logging the attempt. */
    public function Confirm(Request $request, string $password): bool
    {
        if ($this->auth->Confirm($password))
        {
            $this->Log($request, 'confirm.ok', '', 'Confirmed their password for theme code changes.');
            return true;
        }
        usleep(random_int(200_000, 400_000));   // slow down guessing
        $this->Log($request, 'confirm.failed', '', 'Typed a wrong password when asked to confirm.');
        return false;
    }

    /** The latest log entries, optionally about one theme (its slug, or anything in it). */
    public function Recent(int $limit = 30, ?string $subject = null): array
    {
        return $this->log->Recent($limit, $subject);
    }

    public function Log(Request $request, string $action, string $subject, string $detail): void
    {
        $this->log->Add($action, $subject, $detail, isset($this->auth->User()['id']) ? (int)$this->auth->User()['id'] : null, $request->ip);
    }
}
