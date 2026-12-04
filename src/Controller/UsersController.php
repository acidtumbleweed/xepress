<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Plugin\Registry;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Roles;
use Xepress\Security\Session;
use Xepress\Sites\SharedAccounts;
use Xepress\View\View;

/**
 * Admin → People: everyone with an account, their roles, and making accounts for people (an organisation that sets
 * people up itself). Admins manage people below admin; the owner manages everyone and can hand the site over.
 * Nobody changes their own role here. Every change is written to the admin log.
 */
final class UsersController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
        private readonly ?Registry $registry = null,
        /** On a sub-site: the accounts are the main site's, so here people are only given (or lose) a role. */
        private readonly ?SharedAccounts $shared = null,
    ) {}

    public function Index(Request $request): Response
    {
        $me = $this->auth->User();
        $role = $request->Query('role');
        $search = trim($request->Query('q'));
        $counts = $this->users->CountByRole();
        $banned = $counts['banned'];
        unset($counts['banned']);
        $filters = [['value' => '', 'text' => 'Everyone (' . array_sum($counts) . ')'], ['value' => 'staff', 'text' => 'Everyone with a role (' . (array_sum($counts) - $counts[Roles::MEMBER]) . ')']];
        foreach (Roles::Slugs() as $r)
            $filters[] = ['value' => $r, 'text' => Roles::Label($r) . 's (' . $counts[$r] . ')'];
        if ($banned > 0)
            $filters[] = ['value' => 'banned', 'text' => "Banned ($banned)"];
        foreach ($filters as &$f)
            $f['selected'] = $f['value'] === $role;
        unset($f);

        $people = array_map(fn(array $u) => $this->Present($u, $request, $me), $this->users->All($role, $search));
        return $this->view->Render('admin/people', [
            'people' => $people,
            'filters' => $filters,
            'search' => $search,
            'filtered' => $role !== '' || $search !== '',
            'newUrl' => Roles::Choices($me, $this->shared === null ? 'people.create' : 'people.update') === [] ? null : $request->Url('/admin/users/new'),
            'registration' => AccountController::RegistrationOpen($this->settings),
            'settingsUrl' => $request->Url('/admin/settings'),
            'roles' => array_map(fn(string $r) => ['label' => Roles::Label($r), 'summary' => Roles::Summary($r)], Roles::Slugs()),
            'tabs' => self::Tabs($request, $me),
            'tabCurrent' => $request->Url('/admin/users'),
            'rolesUrl' => Roles::Can($me, 'roles') ? $request->Url('/admin/users/roles') : null,
        ]);
    }

    public function New(Request $request, array $errors = [], array $form = ['name' => '', 'email' => '', 'role' => Roles::MEMBER], int $status = 200): Response
    {
        $me = $this->auth->User();
        return $this->view->Render('admin/person', [
            'person' => null,
            'adding' => true,
            'form' => $form,
            'errors' => $errors,
            'roles' => $this->RoleChoices($me, $form['role'], $this->shared === null ? 'people.create' : 'people.update'),
            'action' => $request->Url('/admin/users'),
            'backUrl' => $request->Url('/admin/users'),
            'minimum' => AccountController::PASSWORD_MIN,
        ], $status);
    }

    /** An account made by an admin: name, email, a password they pass on, and a role. */
    public function Create(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        if ($this->shared !== null)
            return $this->Give($request, $me);
        $form = ['name' => AccountController::CleanName($request->Input('name')), 'email' => trim($request->Input('email')), 'role' => $request->Input('role')];
        $password = (string)($request->post['password'] ?? '');
        $errors = $this->Check($form, null);
        if (!Roles::CanManage($me, null, $form['role']))
            $errors[] = 'You can\'t give that role.';
        $errors = [...$errors, ...AccountController::CheckPassword($password, (string)($request->post['password_confirm'] ?? ''))];
        if ($errors !== [])
            return $this->New($request, $errors, $form, 422);

        $id = $this->users->Create($form['name'], $form['email'], $password, $form['role']);
        $this->registry?->Fire('user.joined', $id);
        $this->log->Add('user.create', $form['email'], "Made an account for {$form['name']} as " . Roles::Label($form['role']) . '.', $me['id'], $request->ip);
        $this->session->Flash('success', "Made an account for {$form['name']}. Give them their email and password; they can change the password in their account.");
        return Response::Redirect($request->Url("/admin/users/$id"));
    }

    public function Edit(Request $request, int $id, array $errors = [], ?array $form = null, int $status = 200): Response
    {
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if ($person['id'] === $me['id'])
            return Response::Redirect($request->Url('/account'));
        $form ??= ['name' => $person['name'], 'email' => $person['email'], 'role' => $person['role']];
        $canManage = Roles::CanManage($me, $person);
        $canBan = Roles::CanBan($me, $person);
        $canDelete = Roles::CanManage($me, $person, null, 'people.delete');
        $heirs = array_values(array_filter($this->users->All('staff'), fn(array $u) => $u['id'] !== $person['id'] && Roles::Can($u, 'articles.write')));
        return $this->view->Render('admin/person', [
            'person' => $this->Present($person, $request, $me),
            'adding' => false,
            'form' => $form,
            'errors' => $errors,
            'canManage' => $canManage,
            'canBan' => $canBan && $this->shared === null,
            'canDelete' => $canDelete && $this->shared === null,
            'canAny' => $canManage || (($canBan || $canDelete) && $this->shared === null),
            'roles' => $this->RoleChoices($me, $form['role']),
            'action' => $request->Url("/admin/users/$id"),
            'banAction' => $request->Url("/admin/users/$id/ban"),
            'unbanAction' => $request->Url("/admin/users/$id/unban"),
            'banLengths' => array_map(fn(string $k, array $l) => ['value' => $k, 'text' => $l[0], 'selected' => $k === 'week'], array_keys(UserRepository::BAN_LENGTHS), UserRepository::BAN_LENGTHS),
            'deleteAction' => $request->Url("/admin/users/$id/delete"),
            'ownerAction' => $this->shared === null && Roles::Can($me, 'users.admins') && $person['status'] === 'active' ? $request->Url("/admin/users/$id/owner") : null,
            'backUrl' => $request->Url('/admin/users'),
            'heirs' => array_map(fn(array $u) => ['value' => (string)$u['id'], 'text' => $u['name'] . ' (' . Roles::Label($u['role']) . ')', 'selected' => $u['id'] === $me['id']], $heirs),
            'minimum' => AccountController::PASSWORD_MIN,
        ], $status);
    }

    /** Name, email, role, and (optionally) a new password. */
    public function Save(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if (!Roles::CanManage($me, $person))
            return $this->Refuse($request, $person);

        if ($this->shared !== null)
            return $this->SaveRole($request, $me, $person);
        $form = [
            'name' => AccountController::CleanName($request->Input('name')), 'email' => trim($request->Input('email')),
            'role' => $request->Input('role'),
        ];
        $errors = $this->Check($form, $person['id']);
        if ($form['role'] !== $person['role'] && !Roles::CanManage($me, $person, $form['role']))
            $errors[] = 'You can\'t give that role.';
        $password = (string)($request->post['password'] ?? '');
        if ($password !== '')
            $errors = [...$errors, ...AccountController::CheckPassword($password, (string)($request->post['password_confirm'] ?? ''))];
        if ($errors !== [])
            return $this->Edit($request, $id, $errors, $form, 422);

        $this->users->Update($id, $form);
        $changes = [];
        if ($form['role'] !== $person['role'])
            $changes[] = 'role ' . Roles::Label($person['role']) . ' → ' . Roles::Label($form['role']);
        if (strtolower($form['email']) !== $person['email'])
            $changes[] = "email {$person['email']} → " . strtolower($form['email']);
        if ($form['name'] !== $person['name'])
            $changes[] = "name “{$person['name']}” → “{$form['name']}”";
        if ($password !== '')
        {
            $this->users->ChangePassword($id, $password);
            $changes[] = 'new password set';
        }
        if ($changes !== [])
            $this->log->Add('user.change', $person['email'], "{$form['name']}: " . implode(', ', $changes) . '.', $me['id'], $request->ip);
        $this->session->Flash('success', $changes === [] ? 'Nothing changed.' : 'Saved: ' . implode(', ', $changes) . '.');
        return Response::Redirect($request->Url("/admin/users/$id"));
    }

    /** Deletes an account; their articles go to another person with a role ("heir"), or to nobody. */
    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if (!Roles::CanManage($me, $person, null, 'people.delete'))
            return $this->Refuse($request, $person);
        $heir = ctype_digit($request->Input('heir')) ? $this->users->Find((int)$request->Input('heir')) : null;
        if ($heir !== null && ($heir['id'] === $person['id'] || !Roles::Can($heir, 'articles.write')))
            $heir = null;
        $this->users->Delete($id, $heir['id'] ?? null);
        $this->registry?->Fire('user.deleted', $id, $heir['id'] ?? null);
        $this->log->Add('user.delete', $person['email'], "Deleted the account of {$person['name']} (" . Roles::Label($person['role']) . ')'
            . ($heir === null ? '.' : "; their articles now belong to {$heir['name']}."), $me['id'], $request->ip);
        $this->session->Flash('success', "Deleted {$person['name']}'s account.");
        return Response::Redirect($request->Url('/admin/users'));
    }

    /**
     * Bans someone ("reason" shown to them, "length" a key of UserRepository::BAN_LENGTHS): they're signed out at
     * once, can't sign in or join again with the same email. Plugins hear "user.banned".
     */
    public function Ban(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if (!Roles::CanBan($me, $person))
            return $this->Refuse($request, $person);
        $length = UserRepository::BAN_LENGTHS[$request->Input('length')] ?? null;
        if ($length === null)
            return $this->Edit($request, $id, ['Choose how long the ban lasts.'], null, 422);
        $reason = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $request->Input('reason'))), 0, 500);
        $until = $length[1] === null ? null : gmdate('Y-m-d H:i:s', time() + $length[1]);
        $this->users->Ban($id, $reason, $until, $me['id']);
        $this->registry?->Fire('user.banned', $id, $until);
        $this->log->Add('user.ban', $person['email'], "Banned {$person['name']} " . ($until === null ? 'for good' : 'until ' . Clock::Human($until))
            . ($reason === '' ? '.' : ": $reason"), $me['id'], $request->ip);
        $this->session->Flash('success', "Banned {$person['name']} " . ($until === null ? 'for good.' : 'until ' . Clock::Human($until) . '.'));
        return Response::Redirect($request->Url("/admin/users/$id"));
    }

    public function Unban(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if (!Roles::CanBan($me, $person))
            return $this->Refuse($request, $person);
        if ($person['status'] === UserRepository::BANNED)
        {
            $this->users->Unban($id);
            $this->registry?->Fire('user.unbanned', $id);
            $this->log->Add('user.unban', $person['email'], "Lifted {$person['name']}'s ban.", $me['id'], $request->ip);
        }
        $this->session->Flash('success', "{$person['name']} can sign in again.");
        return Response::Redirect($request->Url("/admin/users/$id"));
    }

    /** The owner hands the site over: the other person becomes the owner, and they an admin. Needs their password. */
    public function Transfer(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $me = $this->auth->User();
        $person = $this->users->Find($id);
        if ($person === null)
            return $this->Gone($request);
        if (!Roles::Can($me, 'users.admins') || $person['id'] === $me['id'] || $person['status'] !== 'active')
            return $this->Refuse($request, $person);
        if (!$this->auth->Confirm((string)($request->post['password'] ?? '')))
            return $this->Edit($request, $id, ['To hand the site over, enter your password.'], null, 422);
        $this->users->TransferOwnership($me['id'], $person['id']);
        $this->log->Add('site.owner', $person['email'], "{$me['name']} handed the site over to {$person['name']}, and is now an admin.", $me['id'], $request->ip);
        $this->session->Flash('success', "{$person['name']} now owns the site. You're an admin.");
        return Response::Redirect($request->Url('/admin/users'));
    }

    // region Sub-sites

    /** A sub-site: gives the person with this email (an account on the main site) a role here. */
    private function Give(Request $request, array $me): Response
    {
        $form = ['name' => '', 'email' => trim($request->Input('email')), 'role' => $request->Input('role')];
        $errors = [];
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'Enter the email address of their account.';
        if (!Roles::Valid($form['role']) || $form['role'] === Roles::OWNER || !Roles::CanManage($me, null, $form['role'], 'people.update'))
            $errors[] = 'You can\'t give that role.';
        $existing = $errors === [] ? $this->shared->Main()->FindByEmail($form['email']) : null;
        if ($errors === [] && $existing === null)
            $errors[] = "There's no account with that email. They can make one at " . $this->shared->MainUrl() . '/join, then you can give them a role here.';
        $here = $existing === null ? null : $this->users->Find($existing['id']);
        if ($existing !== null && ($existing['role'] === Roles::OWNER || ($here !== null && !Roles::CanManage($me, $here))))
            $errors[] = "You can't change {$existing['name']}'s role here.";
        if ($errors !== [])
            return $this->New($request, $errors, $form, 422);

        $person = $this->shared->Give($form['email'], $form['role']);
        $this->log->Add('user.change', $person['email'], "{$person['name']}: role " . Roles::Label($here['role'] ?? Roles::MEMBER) . ' → ' . Roles::Label($form['role']) . ' on this site.', $me['id'], $request->ip);
        $this->session->Flash('success', "{$person['name']} is now " . (preg_match('/^[aeiou]/i', Roles::Label($form['role'])) ? 'an ' : 'a ') . strtolower(Roles::Label($form['role'])) . ' here.');
        return Response::Redirect($request->Url('/admin/users/' . $person['id']));
    }

    /** A sub-site: only the role is this site's to change (their name, email and password are the main site's). */
    private function SaveRole(Request $request, array $me, array $person): Response
    {
        $role = $request->Input('role');
        if ($role !== $person['role'] && !Roles::CanManage($me, $person, $role))
            return $this->Edit($request, $person['id'], ['You can\'t give that role.'], ['name' => $person['name'], 'email' => $person['email'], 'role' => $role], 422);
        if ($role !== $person['role'])
        {
            $this->users->Update($person['id'], ['role' => $role]);
            $this->log->Add('user.change', $person['email'], "{$person['name']}: role " . Roles::Label($person['role']) . ' → ' . Roles::Label($role) . ' on this site.', $me['id'], $request->ip);
        }
        $this->session->Flash('success', $role === $person['role'] ? 'Nothing changed.' : "{$person['name']} is now " . strtolower(Roles::Label($role)) . ' here.');
        return Response::Redirect($request->Url("/admin/users/{$person['id']}"));
    }

    // endregion

    // region Helpers

    private function Present(array $u, Request $request, array $me): array
    {
        return [
            'id' => $u['id'],
            'name' => $u['name'],
            'email' => $u['email'],
            'role' => Roles::Label($u['role']),
            'roleKey' => $u['role'],
            'banned' => $u['status'] === UserRepository::BANNED,
            'banUntil' => $u['status'] === UserRepository::BANNED ? ($u['banned_until'] === null ? 'for good' : 'until ' . Clock::Human($u['banned_until'])) : '',
            'banReason' => (string)($u['ban_reason'] ?? ''),
            'bannedOn' => $u['banned_at'] === null ? '' : Clock::Human($u['banned_at']),
            'articles' => (int)($u['articles'] ?? 0),
            'joined' => Clock::Human($u['created_at']),
            'seen' => $u['last_login_at'] === null ? 'never' : Clock::Human($u['last_login_at']),
            'avatar' => AccountController::AvatarUrl($u, $request),
            'initials' => AccountController::Initials($u['name']),
            'isMe' => $u['id'] === $me['id'],
            'url' => $u['id'] === $me['id'] ? $request->Url('/account') : $request->Url('/admin/users/' . $u['id']),
            'authorPage' => Roles::Can($u, 'author.page') ? $request->Url('/author/' . rawurlencode($u['slug'])) : null,
        ];
    }

    /** People | Roles (the owner's). */
    public static function Tabs(Request $request, ?array $me): array
    {
        if (!Roles::Can($me, 'roles'))
            return [];
        return [
            ['text' => 'People', 'url' => $request->Url('/admin/users')],
            ['text' => 'Roles', 'url' => $request->Url('/admin/users/roles')],
        ];
    }

    private function RoleChoices(array $me, string $current, string $power = 'people.update'): array
    {
        $choices = Roles::Choices($me, $power);
        if (!in_array($current, array_column($choices, 'value'), true) && Roles::Valid($current))
            array_unshift($choices, ['value' => $current, 'text' => Roles::Label($current), 'summary' => Roles::Summary($current)]);
        foreach ($choices as &$c)
            $c['selected'] = $c['value'] === $current;
        return $choices;
    }

    /** @return string[] */
    private function Check(array $form, ?int $id): array
    {
        $errors = [];
        if ($form['name'] === '' || mb_strlen($form['name']) > 100)
            $errors[] = 'Give a name of up to 100 characters.';
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)
            $errors[] = 'Enter a valid email address.';
        elseif ($this->users->EmailTaken($form['email'], $id))
            $errors[] = 'Another account already uses that email.';
        if (!Roles::Valid($form['role']) || $form['role'] === Roles::OWNER && $id === null)
            $errors[] = 'Choose a role.';
        return $errors;
    }

    private function Refuse(Request $request, array $person): Response
    {
        $this->session->Flash('danger', "You can't change {$person['name']}'s account: " . ($person['role'] === Roles::OWNER ? 'they own the site.' : 'only the owner manages admins.'));
        return Response::Redirect($request->Url('/admin/users/' . $person['id']));
    }

    private function Gone(Request $request): Response
    {
        $this->session->Flash('warning', 'That account doesn\'t exist anymore.');
        return Response::Redirect($request->Url('/admin/users'));
    }

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }

    // endregion
}
