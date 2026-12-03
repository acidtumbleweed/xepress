<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Update\Updater;
use Xepress\View\View;

/**
 * Admin → Tools → Updates (the owner): which xepress this is, whether a newer release is out, and updating to it with
 * a password confirmation. The update itself ends with a redirect, so the rebuild after it (Finish) runs in a new
 * request, with the new code.
 */
final class UpdatesController
{
    public function __construct(
        private readonly Config $config,
        private readonly Updater $updater,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    public function Index(Request $request): Response
    {
        if ($pending = $this->updater->Pending())
            return $this->Finish($request, $pending);

        $check = $this->updater->Check();
        $release = $check['release'] ?? null;
        $blocker = $this->updater->Blocker();
        return $this->view->Render('admin/updates', [
            'current' => $this->updater->Current(),
            'checkedAt' => isset($check['checked_at']) ? \Xepress\Database\Clock::Human($check['checked_at']) . ' ' . substr($check['checked_at'], 11, 5) . ' UTC' : '',
            'error' => $check['error'] ?? '',
            'release' => $release,
            'newer' => is_array($release) && $this->updater->Newer($release),
            'blocker' => $blocker ?? '',
            'canApply' => $blocker === null,
            'confirmed' => $this->auth->Confirmed(),
            'hasToken' => $this->updater->HasToken(),
            'tokenFromEnv' => is_string(getenv('XEPRESS_UPDATE_TOKEN')) && getenv('XEPRESS_UPDATE_TOKEN') !== '',
            'tokenAction' => $request->Url('/admin/tools/updates/token'),
            'checkAction' => $request->Url('/admin/tools/updates/check'),
            'applyAction' => $request->Url('/admin/tools/updates/apply'),
            'toolsUrl' => $request->Url('/admin/tools'),
            'log' => array_map(fn(array $row) => [
                'when' => \Xepress\Database\Clock::Human($row['created_at']),
                'detail' => $row['detail'],
                'who' => $row['user'] ?? '',
            ], array_values(array_filter($this->log->Recent(100, 'xepress'), fn(array $row) => $row['action'] === 'site.update'))),
        ]);
    }

    /** Ask the release feed now, instead of using the last answer. */
    public function Check(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $check = $this->updater->Check(true);
        if ($check['error'])
            $this->session->Flash('warning', $check['error']);
        return Response::Redirect($request->Url('/admin/tools/updates'));
    }

    /**
     * Saves or removes the access token for a private repository ('update_token' in storage/config.php). It's never
     * shown again, needs the password and is logged (without the token).
     */
    public function Token(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $back = Response::Redirect($request->Url('/admin/tools/updates'));
        $password = (string)($request->post['password'] ?? '');
        if (!$this->auth->Confirmed() && !($password !== '' && $this->auth->Confirm($password)))
        {
            $this->session->Flash('danger', 'Enter your password to change the access token.');
            return $back;
        }
        $remove = $request->Input('remove') !== '';
        $token = trim((string)($request->post['token'] ?? ''));
        if (!$remove && !preg_match('/^[A-Za-z0-9_]{20,255}$/', $token))
        {
            $this->session->Flash('danger', 'That doesn\'t look like a GitHub token (they start with github_pat_ or ghp_).');
            return $back;
        }
        $installation = $this->config->installation ?? [];
        if ($remove)
            unset($installation['update_token']);
        else
            $installation['update_token'] = $token;
        try
        {
            $config = $this->config->Write($installation);
        }
        catch (\Throwable $e)
        {
            $this->session->Flash('danger', 'It couldn\'t be saved: ' . $e->getMessage());
            return $back;
        }
        $me = $this->auth->User();
        $this->log->Add('site.update', 'xepress', $remove ? 'Removed the access token for the release feed.' : 'Saved an access token for the release feed.', $me['id'], $request->ip);
        $check = Updater::For($config)->Check(true);
        $this->session->Flash($check['error'] ? 'warning' : 'success', ($remove ? 'Removed the access token.' : 'Saved the access token.')
            . ($check['error'] ? ' ' . $check['error'] : ' The release feed answers.'));
        return $back;
    }

    public function Apply(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $back = Response::Redirect($request->Url('/admin/tools/updates'));
        $password = (string)($request->post['password'] ?? '');
        if (!$this->auth->Confirmed() && !($password !== '' && $this->auth->Confirm($password)))
        {
            $this->session->Flash('danger', 'Enter your password to update xepress.');
            return $back;
        }
        $release = $this->updater->Known()['release'] ?? null;
        if (!is_array($release) || $release['version'] !== $request->Input('version'))
        {
            $this->session->Flash('warning', 'The release changed while you were looking: check it again.');
            return $back;
        }
        $me = $this->auth->User();
        @set_time_limit(300);
        @ignore_user_abort(true);
        try
        {
            $done = $this->updater->Apply($release);
            $this->log->Add('site.update', 'xepress', "Updated xepress from {$done['from']} to {$done['to']}: {$done['uploaded']} files replaced, {$done['deleted']} removed; the earlier files are in storage/backups/" . basename($done['backup']) . '.', $me['id'], $request->ip);
        }
        catch (\Throwable $e)
        {
            $this->log->Add('site.update', 'xepress', "Update to {$release['version']} failed: " . $e->getMessage(), $me['id'], $request->ip);
            $this->session->Flash('danger', 'The update didn\'t go through: ' . $e->getMessage());
        }
        // A new request, with the new code, finishes it (Index → Finish).
        return $back;
    }

    /** Right after an update: rebuild the admin, the themes and plugins with the new compiler. */
    private function Finish(Request $request, array $pending): Response
    {
        $lines = [];
        $code = (new Commands($this->config))->Run('build', [], function (string $line) use (&$lines) { $lines[] = $line; });
        $this->updater->Finished();
        $this->session->Flash($code === 0 ? 'success' : 'warning', $code === 0
            ? "xepress is now {$pending['to']}. The database updated itself and everything was rebuilt."
            : "xepress is now {$pending['to']}, but the rebuild had problems: " . implode(' ', array_slice($lines, -3)) . ' See Admin → Tools → Build.');
        return Response::Redirect($request->Url('/admin/tools/updates'));
    }

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }
}
