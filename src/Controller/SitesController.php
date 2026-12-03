<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Sites\Sites;
use Xepress\View\View;

/**
 * Admin → Sites (the main site's owner): the sub-sites, making one and taking one off the server. Making one writes
 * a front door (PHP) into sub/<name>/, so it needs the owner's password, like other changes to code, and is logged.
 */
final class SitesController
{
    public function __construct(
        private readonly Sites $sites,
        private readonly Config $config,
        private readonly UserRepository $users,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    public function Index(Request $request, array $errors = [], array $form = ['name' => '', 'title' => ''], int $status = 200): Response
    {
        $list = [];
        foreach ($this->sites->All() as $site)
            $list[] = $site + [
                'created' => $site['created_at'] === '' ? '' : Clock::Human($site['created_at']),
                'adminUrl' => $site['url'] . '/admin',
                'path' => str_starts_with($site['folder'], $this->config->root . '/') ? substr($site['folder'], strlen($this->config->root) + 1) : $site['folder'],
                'buildAction' => $request->Url('/admin/sites/' . $site['name'] . '/build'),
                'removeAction' => $request->Url('/admin/sites/' . $site['name'] . '/remove'),
            ];
        $blocker = $this->sites->Blocker();
        $log = array_map(fn(array $e) => [
            'when' => Clock::Human($e['created_at']), 'who' => $e['user'] ?? 'someone', 'detail' => $e['detail'],
        ], array_values(array_filter($this->log->Recent(40, 'sites'), fn(array $e) => str_starts_with($e['action'], 'site.'))));

        return $this->view->Render('admin/sites', [
            'sites' => $list,
            'blocker' => $blocker ?? '',
            'canCreate' => $blocker === null,
            'errors' => $errors,
            'form' => $form,
            'domain' => $blocker === null ? $this->sites->ParentDomain() : '',
            'scheme' => (string)(parse_url($this->config->Url(), PHP_URL_SCHEME) ?: 'https'),
            'shared' => $this->config->CookieDomain() !== '',
            'confirmed' => $this->auth->Confirmed(),
            'action' => $request->Url('/admin/sites'),
            'emailUrl' => $request->Url('/admin/settings/email'),
            'log' => $log,
        ], $status);
    }

    public function Create(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $form = ['name' => strtolower(trim($request->Input('name'))), 'title' => trim($request->Input('title'))];
        $errors = [];
        if (($problem = $this->sites->Blocker() ?? $this->sites->CheckName($form['name'])) !== null)
            $errors[] = $problem;
        if (mb_strlen($form['title']) > 200)
            $errors[] = 'Keep the title under 200 characters.';
        if ($errors === [] && !$this->Confirmed($request))
            $errors[] = 'Making a sub-site adds code to the server: enter your password.';
        if ($errors !== [])
            return $this->Index($request, $errors, $form, 422);

        $me = $this->auth->User();
        $shared = $this->config->CookieDomain() !== '';
        @set_time_limit(300);
        try
        {
            $site = $this->sites->Create($form['name'], $form['title'] !== '' ? $form['title'] : ucfirst($form['name']), $this->users->Find($me['id']));
        }
        catch (\Throwable $e)
        {
            return $this->Index($request, ['The sub-site couldn\'t be made: ' . $e->getMessage()], $form, 422);
        }
        $this->log->Add('site.create', 'sites/' . $site['name'], "Made the sub-site {$site['url']} in {$site['folder']}"
            . ($site['built'] ? '.' : '; its build had problems.'), $me['id'], $request->ip);
        $this->session->Flash($site['built'] ? 'success' : 'warning', "Made {$site['url']}. Now point that subdomain at the folder {$site['folder']} (see below)."
            . ($site['built'] ? '' : ' Its build had problems: ' . implode(' ', array_slice($site['build'], -2)))
            . ($shared ? '' : ' Signing in is now shared with your sub-sites.'));
        return Response::Redirect($request->Url('/admin/sites'));
    }

    /** Rebuilds a sub-site's admin screens and themes (it also does that by itself after an update). */
    public function Build(Request $request, string $name): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $site = $this->sites->All()[$name] ?? null;
        if ($site === null)
            return $this->Gone($request);
        $lines = [];
        $code = (new Commands($this->config->ForSite($site['folder'])))->Run('build', [], function (string $line) use (&$lines) { $lines[] = $line; });
        $this->session->Flash($code === 0 ? 'success' : 'warning', $code === 0 ? "Rebuilt {$site['url']}." : "Rebuilt {$site['url']}, with problems: " . implode(' ', array_slice($lines, -3)));
        return Response::Redirect($request->Url('/admin/sites'));
    }

    /** Takes a sub-site off the server (its folder goes to storage/removed-sites/). Needs its name typed and the password. */
    public function Remove(Request $request, string $name): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $site = $this->sites->All()[$name] ?? null;
        if ($site === null)
            return $this->Gone($request);
        if ($request->Input('confirm_name') !== $name)
        {
            $this->session->Flash('danger', "Type the sub-site's name ($name) to remove it.");
            return Response::Redirect($request->Url('/admin/sites'));
        }
        if (!$this->Confirmed($request))
        {
            $this->session->Flash('danger', 'Enter your password to remove a sub-site.');
            return Response::Redirect($request->Url('/admin/sites'));
        }
        try
        {
            $moved = $this->sites->Remove($name);
        }
        catch (\Throwable $e)
        {
            $this->session->Flash('danger', 'It couldn\'t be removed: ' . $e->getMessage());
            return Response::Redirect($request->Url('/admin/sites'));
        }
        $me = $this->auth->User();
        $this->log->Add('site.remove', "sites/$name", "Removed the sub-site {$site['url']}: its folder is now $moved.", $me['id'], $request->ip);
        $this->session->Flash('success', "Removed {$site['url']}. Everything it had is in $moved, if you ever want it back (move it to sub/$name again).");
        return Response::Redirect($request->Url('/admin/sites'));
    }

    /** Confirmed in the last few minutes, or the password in this form is right. */
    private function Confirmed(Request $request): bool
    {
        $password = (string)($request->post['password'] ?? '');
        return $this->auth->Confirmed() || ($password !== '' && $this->auth->Confirm($password));
    }

    private function Gone(Request $request): Response
    {
        $this->session->Flash('warning', 'That sub-site doesn\'t exist anymore.');
        return Response::Redirect($request->Url('/admin/sites'));
    }

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }
}
