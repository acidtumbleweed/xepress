<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Desktop\Desktop;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\RateLimit;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Desktop mode's front door (Desktop): signs the owner in by itself, keeps the account pages out of the way (there
 * is no password to type or reset), and draws the optional lock: /unlock, POST /lock, Admin → Site → App lock
 * (/admin/desktop, the owner's; logged desktop.lock).
 */
final class DesktopController
{
    /** Account pages that make no sense in the app: they go to the admin. */
    private const AWAY = ['#^/signin$#', '#^/join$#', '#^/forgot$#', '#^/reset/#', '#^/verify/#', '#^/admin/login$#'];

    /** @param \Closure(Config): void $changed Called with the configuration after the lock changes. */
    public function __construct(
        private Config $config,
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly \Closure $changed,
    ) {}

    /**
     * Runs before the router: an answer of its own, or null to carry on (with the owner signed in, unless the lock
     * is up and the person is on the unlock page).
     */
    public function Gate(Request $request): ?Response
    {
        $route = $request->route;
        $locked = Desktop::Locked($this->config);
        // Confirmations (theme code, storage…): without a lock, being here is enough; with one, its passphrase.
        $this->auth->desktop = $locked ? fn(string $passphrase) => Desktop::CheckLock($this->config, $passphrase) : true;

        if ($route === '/unlock')
            return !$locked || $this->Unlocked() ? Response::Redirect($request->Url($this->Next($request))) : ($request->IsPost() ? $this->Unlock($request) : $this->UnlockForm($request));
        if ($locked && !$this->Unlocked())
        {
            if ($this->auth->User() !== null)
                $this->auth->LogOut();   // a session from an earlier run of the app
            if ($route === '/admin/ping')
                return null;             // answered as signed out: the editors keep a copy and say so
            return Response::Redirect($request->Url('/unlock') . ($request->method === 'GET' && $route !== '/' ? '?next=' . rawurlencode($route) : ''));
        }
        if ($this->auth->User() === null)
        {
            $owner = Desktop::Owner($this->db, $this->users);
            if ($owner === null)
                return Response::Text('This site has no owner account anymore.', 500);
            $this->auth->LogIn($owner);
            if ($locked)
                $this->session->Set('_desktop_run', Desktop::RunKey());
        }

        foreach (self::AWAY as $pattern)
            if (preg_match($pattern, $route))
                return Response::Redirect($request->Url('/admin'));
        if ($request->IsPost() && in_array($route, ['/signout', '/admin/logout', '/lock'], true))
        {
            if (!$this->csrf->Valid($request))
                return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
            if (!$locked)
            {
                $this->session->Flash('info', 'There\'s nothing to sign out of here: the app is yours while you\'re signed in to this computer. Set a lock in Site → App lock to have it ask for a passphrase.');
                return Response::Redirect($request->Url('/admin/desktop'));
            }
            $this->auth->LogOut();
            return Response::Redirect($request->Url('/unlock'));
        }
        if ($request->IsPost() && in_array($route, ['/account/password', '/account/delete'], true))
        {
            $this->session->Flash('info', 'The app has no password: it opens for whoever is signed in to this computer. To ask for a passphrase, set a lock here.');
            return Response::Redirect($request->Url('/admin/desktop'));
        }
        return null;
    }

    private function Unlocked(): bool
    {
        return $this->auth->User() !== null && hash_equals(Desktop::RunKey(), (string)$this->session->Get('_desktop_run', ''));
    }

    /** Where to go after unlocking: an address on this site only. */
    private function Next(Request $request): string
    {
        $next = (string)($request->post['next'] ?? $request->Query('next'));
        return preg_match('#^/(?!/)[^\\\\\s]*$#', $next) ? $next : '/admin';
    }

    private function UnlockForm(Request $request, string $error = '', int $status = 200): Response
    {
        return $this->view->Render('account/unlock', [
            'action' => $request->Url('/unlock'),
            'next' => $this->Next($request),
            'error' => $error,
            'site' => (new \Xepress\Repository\SettingsRepository($this->db))->All(),   // drawn before App shares it
        ], $status);
    }

    private function Unlock(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return $this->UnlockForm($request, 'That took a while: type the passphrase again.', 422);
        $limit = new RateLimit($this->db);
        if (!$limit->Allowed('desktop:unlock', 10, 600))
            return $this->UnlockForm($request, 'Too many tries. Wait a few minutes and try again.', 429);
        if (!Desktop::CheckLock($this->config, (string)($request->post['passphrase'] ?? '')))
        {
            $limit->Hit('desktop:unlock');
            return $this->UnlockForm($request, 'That isn\'t the passphrase.', 422);
        }
        $limit->Clear('desktop:unlock');
        $owner = Desktop::Owner($this->db, $this->users);
        if ($owner === null)
            return Response::Text('This site has no owner account anymore.', 500);
        $this->auth->LogIn($owner);
        $this->session->Set('_desktop_run', Desktop::RunKey());
        return Response::Redirect($request->Url($this->Next($request)));
    }

    /** GET /admin/desktop: the lock, on or off. */
    public function Settings(Request $request): Response
    {
        return $this->view->Render('admin/desktop', [
            'locked' => Desktop::Locked($this->config),
            'action' => $request->Url('/admin/desktop'),
            'lockAction' => $request->Url('/lock'),
            'owner' => Desktop::OwnerName(),
        ]);
    }

    /** POST /admin/desktop: set, change (action=set) or remove (action=remove) the lock; the current passphrase first. */
    public function Save(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $back = Response::Redirect($request->Url('/admin/desktop'));
        $locked = Desktop::Locked($this->config);
        if ($locked && !Desktop::CheckLock($this->config, (string)($request->post['current'] ?? '')))
        {
            $this->session->Flash('danger', 'Type the current passphrase to change the lock.');
            return $back;
        }
        $log = new AdminLog($this->db);
        $who = (int)$this->auth->User()['id'];
        if ($request->Input('action') === 'remove')
        {
            ($this->changed)($this->config = Desktop::SetLock($this->config, null));
            $this->session->Remove('_desktop_run');
            $log->Add('desktop.lock', 'desktop', 'Removed the lock', $who, $request->ip);
            $this->session->Flash('success', 'The lock is off: the app opens without asking.');
            return $back;
        }
        $passphrase = (string)($request->post['passphrase'] ?? '');
        if (mb_strlen($passphrase) < 6)
            $this->session->Flash('danger', 'Choose a passphrase of at least 6 characters.');
        elseif ($passphrase !== (string)($request->post['passphrase_confirm'] ?? ''))
            $this->session->Flash('danger', 'The two passphrases don\'t match.');
        else
        {
            ($this->changed)($this->config = Desktop::SetLock($this->config, $passphrase));
            $this->session->Set('_desktop_run', Desktop::RunKey());   // this run stays unlocked
            $log->Add('desktop.lock', 'desktop', $locked ? 'Changed the passphrase' : 'Set a lock', $who, $request->ip);
            $this->session->Flash('success', $locked ? 'Passphrase changed.' : 'Lock set: the app asks for the passphrase each time it starts, and after Lock.');
        }
        return $back;
    }
}
