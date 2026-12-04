<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\RoleRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Roles;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Admin → People → Roles (the owner's): what each role may do, as a grid of kinds of things × actions (each nothing,
 * their own or everyone's) and a list of powers, plus roles of the owner's own. Built-in roles keep their rank and
 * can be put back as they came; the owner, admin and member roles can't be removed. Every change is logged.
 */
final class RolesController
{
    public function __construct(
        private readonly RoleRepository $roles,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    public function Index(Request $request): Response
    {
        $people = $this->roles->People();
        $rows = [];
        foreach (Roles::All() as $slug => $role)
            $rows[] = [
                'name' => $role['name'], 'slug' => $slug, 'rank' => $slug === Roles::OWNER ? '—' : (string)$role['rank'], 'summary' => $role['summary'],
                'people' => $people[$slug] ?? 0, 'builtin' => $role['builtin'], 'changed' => $role['builtin'] && $role['changed'],
                'url' => $slug === Roles::OWNER ? null : $request->Url('/admin/users/roles/' . $slug),
            ];
        $removed = [];
        foreach ($this->roles->Removed() as $slug => $name)
            $removed[] = ['name' => $name, 'action' => $request->Url("/admin/users/roles/$slug/restore")];
        return $this->view->Render('admin/roles', [
            'roles' => $rows,
            'removed' => $removed,
            'tabs' => UsersController::Tabs($request, $this->auth->User()),
            'tabCurrent' => $request->Url('/admin/users/roles'),
            'newUrl' => $request->Url('/admin/users/roles/new'),
        ]);
    }

    public function Edit(Request $request, ?string $slug, array $errors = [], ?array $form = null, int $status = 200): Response
    {
        $role = $slug === null ? null : (Roles::All()[$slug] ?? null);
        if ($slug !== null && ($role === null || $slug === Roles::OWNER))
            return $this->Missing($request);
        $form ??= $role === null
            ? ['name' => '', 'slug' => '', 'summary' => '', 'rank' => '25', 'grants' => Roles::Grants(Roles::MEMBER)]
            : ['name' => $role['name'], 'slug' => $slug, 'summary' => $role['summary'], 'rank' => (string)$role['rank'], 'grants' => Roles::Grants($slug)];
        $people = $slug === null ? 0 : ($this->roles->People()[$slug] ?? 0);
        $moveTo = [];
        foreach (Roles::All() as $s => $r)
            if ($s !== $slug && $s !== Roles::OWNER)
                $moveTo[] = ['value' => $s, 'text' => $r['name'], 'selected' => $s === Roles::MEMBER];
        return $this->view->Render('admin/role', [
            'adding' => $slug === null,
            'form' => $form,
            'errors' => $errors,
            'builtin' => $role['builtin'] ?? false,
            'rankFixed' => $role !== null && $role['builtin'],
            'kinds' => self::Grid($form['grants']),
            'powers' => self::Powers($form['grants']),
            'ownerOnly' => implode('; ', Roles::OWNER_ONLY),
            'others' => array_map(fn(string $s, array $r) => ['name' => $r['name'], 'rank' => $s === Roles::OWNER ? 'above everyone' : (string)$r['rank']],
                array_keys(Roles::All()), Roles::All()),
            'action' => $request->Url('/admin/users/roles' . ($slug === null ? '' : "/$slug")),
            'removeAction' => $slug === null || in_array($slug, Roles::CORE, true) ? null : $request->Url("/admin/users/roles/$slug/delete"),
            'restoreAction' => ($role['builtin'] ?? false) && $role['changed'] ? $request->Url("/admin/users/roles/$slug/restore") : null,
            'people' => $people,
            'moveTo' => $moveTo,
            'backUrl' => $request->Url('/admin/users/roles'),
        ], $status);
    }

    public function Save(Request $request, ?string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $current = $slug === null ? null : (Roles::All()[$slug] ?? null);
        if ($slug !== null && ($current === null || $slug === Roles::OWNER))
            return $this->Missing($request);
        $grants = Roles::CleanGrants(self::GrantsFrom($request));
        $form = [
            'name' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', $request->Input('name'))), 0, 61),
            'slug' => $slug ?? strtolower(trim($request->Input('slug'))),
            'summary' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', $request->Input('summary'))), 0, 256),
            'rank' => $request->Input('rank'),
            'grants' => $grants,
        ];
        $errors = [];
        if ($form['name'] === '' || mb_strlen($form['name']) > 60)
            $errors[] = 'Give the role a name (up to 60 characters).';
        if (mb_strlen($form['summary']) > 255)
            $errors[] = 'Keep the summary under 255 characters.';
        if ($slug === null)
        {
            if ($form['slug'] === '')
                $form['slug'] = substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $form['name']) ?: '')), '-'), 0, 20);
            if (!Roles::GoodSlug($form['slug']))
                $errors[] = 'The short name takes lowercase letters, numbers and dashes, starts with a letter, up to 20 characters.';
            elseif (Roles::Valid($form['slug']) || isset(Roles::DEFAULTS[$form['slug']]))
                $errors[] = 'There\'s already a role called that (or a built-in one you removed: bring it back instead).';
        }
        $rank = $current !== null && $current['builtin'] ? $current['rank'] : (ctype_digit($form['rank']) ? (int)$form['rank'] : 0);
        if ($rank < 1 || $rank > 99)
            $errors[] = 'The rank is a number from 1 to 99.';
        if ($errors !== [])
            return $this->Edit($request, $slug, $errors, $form, 422);

        $this->roles->Save($form['slug'], $form['name'], $form['summary'], $rank, $grants);
        $me = $this->auth->User();
        $this->log->Add($slug === null ? 'role.create' : 'role.change', $form['slug'], ($slug === null ? 'Made the role ' : 'Changed the role ')
            . "{$form['name']} (rank $rank): " . self::Describe($grants) . '.', (int)$me['id'], $request->ip);
        $this->session->Flash('success', $slug === null ? "Made the role {$form['name']}." : "Saved {$form['name']}.");
        return Response::Redirect($request->Url('/admin/users/roles'));
    }

    /** Removes a role; its people move to another role first. */
    public function Delete(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $role = Roles::All()[$slug] ?? null;
        if ($role === null || in_array($slug, Roles::CORE, true))
            return $this->Missing($request);
        $to = $request->Input('move_to');
        if (!Roles::Valid($to) || $to === $slug || $to === Roles::OWNER)
            return $this->Edit($request, $slug, ['Choose the role its people get instead.'], null, 422);
        $moved = $this->roles->Remove($slug, $to);
        $this->log->Add('role.remove', $slug, "Removed the role {$role['name']}" . ($moved > 0 ? "; $moved " . ($moved === 1 ? 'person is' : 'people are') . ' now ' . Roles::Label($to) : '') . '.',
            (int)$this->auth->User()['id'], $request->ip);
        $this->session->Flash('success', "Removed {$role['name']}." . ($moved > 0 ? " $moved " . ($moved === 1 ? 'person' : 'people') . ' moved to ' . Roles::Label($to) . '.' : ''));
        return Response::Redirect($request->Url('/admin/users/roles'));
    }

    /** A built-in role back as the site came with it (also one that was removed). */
    public function Restore(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        if (!isset(Roles::DEFAULTS[$slug]) || $slug === Roles::OWNER)
            return $this->Missing($request);
        $this->roles->Restore($slug);
        $name = Roles::DEFAULTS[$slug]['name'];
        $this->log->Add('role.restore', $slug, "Put the role $name back as it came.", (int)$this->auth->User()['id'], $request->ip);
        $this->session->Flash('success', "$name is back as it came.");
        return Response::Redirect($request->Url('/admin/users/roles'));
    }

    // region Helpers

    /** The grid for the form: one row per kind of thing, one cell per action (with its choices). */
    private static function Grid(array $grants): array
    {
        $rows = [];
        foreach (Roles::MATRIX as $kind => $def)
        {
            $cells = [];
            foreach (array_keys(Roles::ACTIONS) as $action)
            {
                $scopes = $def['actions'][$action] ?? null;
                if ($scopes === null)
                {
                    $cells[] = ['none' => true];
                    continue;
                }
                $have = $grants["$kind.$action"] ?? '';
                $choices = [['value' => '', 'text' => 'No', 'selected' => $have === '']];
                if (in_array(Roles::OWN, $scopes, true))
                    $choices[] = ['value' => Roles::OWN, 'text' => 'Own', 'selected' => $have === Roles::OWN];
                $choices[] = ['value' => Roles::EVERY, 'text' => $scopes === [Roles::EVERY] ? 'Yes' : 'All', 'selected' => $have === Roles::EVERY];
                $cells[] = ['none' => false, 'name' => "grant[$kind.$action]", 'label' => Roles::ACTIONS[$action] . ' · ' . $def['label'],
                    'choices' => $choices, 'hint' => Roles::HINTS["$kind.$action"] ?? ''];
            }
            $rows[] = ['label' => $def['label'], 'own' => isset($def['own']) ? 'Own = ' . $def['own'] : ($def['note'] ?? ''), 'cells' => $cells];
        }
        return $rows;
    }

    private static function Powers(array $grants): array
    {
        $out = [];
        foreach (Roles::POWERS as $key => $label)
            $out[] = ['name' => "grant[$key]", 'label' => $label, 'checked' => !empty($grants[$key])];
        return $out;
    }

    /** grant[...] from the form, as Roles::CleanGrants takes it. */
    private static function GrantsFrom(Request $request): array
    {
        $raw = $request->post['grant'] ?? [];
        if (!is_array($raw))
            return [];
        $out = [];
        foreach ($raw as $key => $value)
            if (is_string($key) && is_string($value))
                $out[$key] = isset(Roles::POWERS[$key]) ? $value === '1' : $value;
        return $out;
    }

    /** "articles: create all, update own …; powers: appearance" for the log. */
    private static function Describe(array $grants): string
    {
        $parts = [];
        foreach ($grants as $key => $scope)
            $parts[] = $scope === true ? $key : "$key $scope";
        return $parts === [] ? 'nothing' : implode(', ', $parts);
    }

    private function Missing(Request $request): Response
    {
        $this->session->Flash('warning', 'That role doesn\'t exist (any more).');
        return Response::Redirect($request->Url('/admin/users/roles'));
    }

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }
}
