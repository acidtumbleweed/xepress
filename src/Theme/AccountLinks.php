<?php

namespace Xepress\Theme;

use Xepress\Controller\AccountController;
use Xepress\Http\Request;
use Xepress\Security\Auth;
use Xepress\Security\Roles;

/**
 * `{account}` in every site template: who's signed in and the links a theme needs to draw sign in / join / a user
 * menu its own way. `<account-menu>` (views/site-components/account-menu.html) and the "Account" block draw it ready
 * made. Links only appear when they'd work for this person: the dashboard for people with a role in the admin,
 * Write for those who may write, Join while the site takes new accounts.
 */
final class AccountLinks
{
    /**
     * @param bool $joinOpen the site takes new accounts (on a sub-site: the main site's setting)
     * @param string $token the CSRF token, for the sign-out form
     */
    public static function For(Auth $auth, Request $request, bool $joinOpen, string $token): array
    {
        $user = $auth->User();
        // Where to come back to: this page (only GET pages; never the account pages themselves).
        $here = $request->method === 'GET' && !preg_match('#^/(signin|join|forgot|reset|verify|signout)(/|$)#', $request->route) ? $request->route : '/';
        $next = $here === '/' ? '' : '?next=' . rawurlencode($here);
        $out = [
            'signedIn' => $user !== null,
            'name' => '', 'initials' => '', 'avatar' => '', 'role' => '', 'roleLabel' => '',
            'signinUrl' => $request->Url('/signin') . $next,
            'joinUrl' => $joinOpen ? $request->Url('/join') . $next : '',
            'accountUrl' => $request->Url('/account'),
            'signoutAction' => $request->Url('/signout'),
            'token' => $token,
            'next' => $here,
            'adminUrl' => '', 'writeUrl' => '', 'reportUrl' => '',
            // Edit links on articles and pages: for people who may edit anyone's (authors edit theirs from the admin).
            'canEdit' => false,
            'items' => [],
        ];
        if ($user === null)
            return $out;

        $out['name'] = (string)$user['name'];
        $out['initials'] = AccountController::Initials((string)$user['name']);
        $out['avatar'] = (string)(AccountController::AvatarUrl($user, $request) ?? '');
        $out['role'] = (string)$user['role'];
        $out['roleLabel'] = Roles::Label($user['role']);
        $out['canEdit'] = $auth->Can('articles.all');
        if ($auth->Can('admin'))
        {
            $out['adminUrl'] = $request->Url('/admin');
            $out['items'][] = ['label' => 'Dashboard', 'url' => $out['adminUrl']];
        }
        if ($auth->Can('articles.write'))
        {
            $out['writeUrl'] = $request->Url('/admin/articles/new');
            $out['items'][] = ['label' => 'Write', 'url' => $out['writeUrl']];
        }
        $out['items'][] = ['label' => 'Your account', 'url' => $out['accountUrl']];
        // "Report this page" on an article, an author's page or a page (the form says when there's nothing to report).
        if ($request->method === 'GET' && \Xepress\Content\ReportTargets::Reportable($request->route))
        {
            $out['reportUrl'] = $request->Url('/report') . '?on=' . rawurlencode($request->route);
            $out['items'][] = ['label' => 'Report this page', 'url' => $out['reportUrl']];
        }
        return $out;
    }
}
