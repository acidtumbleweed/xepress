<?php

namespace Xepress\Controller;

use Xepress\Content\Menu;
use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Theme\SiteTheme;
use Xepress\View\View;

/**
 * Admin → Pages: pages (content, or an article feed), which one is the front page, and the site menu.
 */
final class PagesController
{
    public function __construct(
        private readonly PageRepository $pages,
        private readonly Menu $menu,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly ?SiteTheme $theme = null,
        private readonly ?CategoryRepository $categories = null,
    ) {}

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $front = (int)$this->settings->Get('front_page');
        $rows = array_map(fn(array $row) => [
            'title' => $row['title'],
            'path' => (int)$row['id'] === $front ? '/' : '/' . $row['slug'],
            'kind' => PageRepository::KINDS[$row['kind']] ?? $row['kind'],
            'state' => $row['status'] === PageRepository::PUBLISHED ? 'published' : 'draft',
            'front' => (int)$row['id'] === $front,
            'inMenu' => $this->menu->Has((int)$row['id']),
            'updated' => Clock::Human($row['updated_at']),
            'id' => (int)$row['id'],
            'editUrl' => $request->Url('/admin/pages/' . $row['id'] . '/edit'),
            'viewUrl' => (int)$row['id'] === $front ? $request->Url('/') : $request->Url('/' . rawurlencode($row['slug'])),
            'previewUrl' => $request->Url('/admin/pages/' . $row['id'] . '/preview'),
        ], $this->pages->All());

        return $this->view->Render('admin/pages', [
            'canCreate' => $this->auth->Can('pages.create'),
            'pages' => $rows,
            'counts' => $this->pages->Counts(),
            'frontIsFeed' => $front === 0,
            'tabs' => $this->Tabs($request),
            'tabCurrent' => $request->Url('/admin/pages'),
        ]);
    }

    public function New(Request $request): Response
    {
        return $this->Guard($request) ?? $this->Editor($request, null, [
            'title' => '', 'slug' => '', 'kind' => PageRepository::CONTENT, 'body' => '', 'description' => '', 'status' => PageRepository::DRAFT,
            'per_page' => '0', 'categories' => [], 'in_menu' => '1', 'menu_label' => '', 'front' => '', 'visibility' => '', 'opened_at' => '',
        ]);
    }

    public function Edit(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $row = $this->pages->Find($id);
        if ($row === null)
            return $this->Missing($request);
        return $this->Editor($request, $row, [
            'title' => $row['title'], 'slug' => $row['slug'], 'kind' => $row['kind'], 'body' => $row['body_html'],
            'description' => $row['description'], 'status' => $row['status'], 'per_page' => (string)($row['options']['per_page'] ?? 0), 'categories' => PageRepository::FeedCategories($row['options']),
            'in_menu' => $this->menu->Has($id) ? '1' : '', 'menu_label' => '', 'front' => (int)$this->settings->Get('front_page') === $id ? '1' : '',
            'visibility' => (string)($row['visibility'] ?? ''),
            'opened_at' => (string)$row['updated_at'],
        ]);
    }

    public function Save(Request $request, ?int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if (!$this->auth->Can($id === null ? 'pages.create' : 'pages.update'))
            return Response::Text('Your role can\'t do that.', 403);
        $row = $id === null ? null : $this->pages->Find($id);
        if ($id !== null && $row === null)
            return $this->Missing($request);

        $action = $request->Input('action');
        $form = [
            'title' => $request->Input('title'),
            'slug' => $request->Input('slug'),
            'kind' => $request->Input('kind', PageRepository::CONTENT),
            'body' => str_replace("\r\n", "\n", (string)($request->post['body'] ?? '')),
            'description' => $request->Input('description'),
            'status' => $action === 'publish' || ($action === 'save' && $request->Input('status') === PageRepository::PUBLISHED) ? PageRepository::PUBLISHED : PageRepository::DRAFT,
            'per_page' => $request->Input('per_page', '0'),
            'categories' => PageRepository::FeedCategories(['categories' => is_array($request->post['categories'] ?? null) ? $request->post['categories'] : []]),
            'in_menu' => $request->Input('in_menu'),
            'menu_label' => $request->Input('menu_label'),
            'front' => $request->Input('front'),
            'visibility' => (string)(\Xepress\Security\Visibility::Clean($request->Input('visibility')) ?? ''),
        ];
        if ($action === 'unpublish')
            $form['status'] = PageRepository::DRAFT;

        $errors = [];
        if ($form['title'] === '')
            $errors[] = 'Give the page a title.';
        if (mb_strlen($form['title']) > 255)
            $errors[] = 'Keep the title under 255 characters.';
        if ($form['front'] === '1' && $form['status'] !== PageRepository::PUBLISHED)
            $errors[] = 'Only a published page can be the front page: publish it, or untick "Use as the front page".';
        // Saved in another window (or tab) since this editor opened it: say so instead of quietly replacing that
        // version. The form then carries the newer time, so saving again is a deliberate choice.
        $form['opened_at'] = $request->Input('opened_at');
        if ($row !== null && $form['opened_at'] !== '' && $form['opened_at'] !== (string)$row['updated_at'])
        {
            $errors[] = 'This page was saved somewhere else (another window or tab) after you opened it here, at ' . Clock::Human($row['updated_at'])
                . '. Save again to replace that version with yours, or use “View as saved” to look at it first.';
            $form['opened_at'] = (string)$row['updated_at'];
        }
        if ($errors !== [])
            return $this->Editor($request, $row, $form, $errors);

        $id = $this->pages->Save($id, $form + ['options' => ['per_page' => $form['per_page'], 'categories' => array_values(array_filter($form['categories'], fn(int $id) => $this->categories?->Find($id) !== null))]]);
        $saved = $this->pages->Find($id);
        // Other windows showing it reload; editors of it say it changed (public/assets/windows.js, admin.js).
        $this->session->Set('_xp_saved', ['kind' => 'page', 'id' => $id, 'urls' => array_values(array_unique(array_map(
            fn(string $url) => (string)parse_url($url, PHP_URL_PATH), [$request->Url('/' . rawurlencode($saved['slug'])), $request->Url("/admin/pages/$id/preview"),
                ...((int)$this->settings->Get('front_page') === $id ? [$request->Url('/')] : [])])))]);

        // The menu and the front page follow the boxes in the editor.
        $wasInMenu = $this->menu->Has($id);
        if (($form['in_menu'] === '1') !== $wasInMenu)
            $this->menu->SetPage($id, $form['in_menu'] === '1', $form['menu_label']);
        $front = (int)$this->settings->Get('front_page');
        if ($form['front'] === '1' && $front !== $id)
            $this->settings->Save(['front_page' => (string)$id]);
        elseif (($form['front'] !== '1' || $saved['status'] !== PageRepository::PUBLISHED) && $front === $id)
            $this->settings->Save(['front_page' => '']);

        $this->session->Flash('success', $saved['status'] === PageRepository::PUBLISHED ? 'Published.' : 'Draft saved.');
        return Response::Redirect($request->Url("/admin/pages/$id/edit"));
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if (!$this->auth->Can('pages.delete'))
            return Response::Text('Your role can\'t do that.', 403);
        $row = $this->pages->Find($id);
        if ($row !== null)
        {
            $this->menu->SetPage($id, false);
            if ((int)$this->settings->Get('front_page') === $id)
                $this->settings->Save(['front_page' => '']);
            $this->pages->Delete($id);
            $this->session->Flash('success', "Deleted “{$row['title']}”.");
        }
        return Response::Redirect($request->Url('/admin/pages'));
    }

    // region The menu

    public function Menu(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $front = (int)$this->settings->Get('front_page');
        $pages = array_map(fn(array $row) => [
            'id' => (int)$row['id'], 'title' => $row['title'], 'published' => $row['status'] === PageRepository::PUBLISHED,
            'path' => (int)$row['id'] === $front ? '/' : '/' . $row['slug'],
        ], $this->pages->All());
        $categories = array_map(fn(array $c) => ['id' => $c['id'], 'title' => $c['label'], 'path' => '/category/' . ($this->categories->Find($c['id'])['slug'] ?? '')],
            $this->categories?->Options() ?? []);
        $show = [];
        foreach (Menu::ShowOptions() as $value => $label)
            $show[] = ['value' => $value, 'label' => $label];
        $data = ['items' => $this->menu->Items(), 'pages' => $pages, 'categories' => $categories, 'show' => $show];
        return $this->view->Render('admin/menu', [
            'data' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            'action' => $request->Url('/admin/pages/menu'),
            'tabs' => $this->Tabs($request),
            'tabCurrent' => $request->Url('/admin/pages/menu'),
            'appearanceUrl' => $request->Url('/admin/appearance'),
            'previewUrl' => $request->Url('/'),
            'themeName' => $this->theme?->Active()->name ?? '',
            'menuMissing' => $this->theme !== null && !$this->theme->ShowsMenu($this->theme->Active()) && $this->theme->Active()->regions !== [],
            'placeAction' => $request->Url('/admin/pages/menu/place'),
        ]);
    }

    public function SaveMenu(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $items = json_decode((string)($request->post['menu'] ?? ''), true);
        if (!is_array($items))
        {
            $this->session->Flash('danger', 'The menu didn\'t arrive in one piece: nothing was changed.');
            return Response::Redirect($request->Url('/admin/pages/menu'));
        }
        $this->menu->Save($items);
        if ($request->WantsJson())
            return Response::Json(['ok' => true, 'items' => $this->menu->Items()]);
        $this->session->Flash('success', 'Saved the menu.');
        return Response::Redirect($request->Url('/admin/pages/menu'));
    }

    /** Puts the Site menu into the active theme's layout (for layouts saved before the menu existed). */
    public function PlaceMenu(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $theme = $this->theme?->Active();
        $region = $theme === null ? null : $this->theme->PlaceMenu($theme);
        $this->session->Flash($region === null ? 'warning' : 'success', $region === null
            ? 'Your theme has no regions to put the menu in.'
            : "The menu is now in $theme->name's “{$region}” region. Move it in Appearance → Layout if you like.");
        return Response::Redirect($request->Url('/admin/pages/menu'));
    }

    // endregion

    private function Editor(Request $request, ?array $row, array $form, array $errors = []): Response
    {
        $id = $row === null ? null : (int)$row['id'];
        $kinds = [];
        foreach (PageRepository::KINDS as $value => $label)
            $kinds[] = ['value' => $value, 'label' => $label, 'checked' => $form['kind'] === $value,
                'help' => $value === PageRepository::FEED ? 'An introduction, then your latest articles with pages to browse.' : 'A page you write, like an article: about, contact, a portfolio.'];
        return $this->view->Render('admin/page-editor', [
            'page' => $row === null ? null : [
                'state' => $row['status'] === PageRepository::PUBLISHED ? 'published' : 'draft',
                'url' => (int)$this->settings->Get('front_page') === $id ? $request->Url('/') : $request->Url('/' . rawurlencode($row['slug'])),
                'updated' => Clock::Human($row['updated_at']),
            ],
            'form' => $form,
            'kinds' => $kinds,
            'errors' => $errors,
            'action' => $request->Url($id === null ? '/admin/pages' : "/admin/pages/$id"),
            'previewAction' => $request->Url($id === null ? '/admin/pages/preview' : "/admin/pages/$id/preview"),
            'viewUrl' => $row === null ? null : ($row['status'] === PageRepository::PUBLISHED
                ? ((int)$this->settings->Get('front_page') === $id ? $request->Url('/') : $request->Url('/' . rawurlencode($row['slug']))) : $request->Url("/admin/pages/$id/preview")),
            'viewLabel' => $row === null ? '' : ($row['status'] === PageRepository::PUBLISHED ? 'View on the site' : 'View as saved'),
            'deleteAction' => $id === null || !$this->auth->Can('pages.delete') ? null : $request->Url("/admin/pages/$id/delete"),
            'libraryUrl' => $request->Url('/admin/media') . '?format=json',
            'uploadUrl' => $request->Url('/admin/media') . '?format=json',
            'menuUrl' => $request->Url('/admin/pages/menu'),
            'perPage' => $this->settings->Get('per_page'),
            'categories' => array_map(fn(array $o) => ['value' => $o['id'], 'label' => $o['name'], 'child' => $o['depth'] > 0, 'selected' => in_array($o['id'], $form['categories'] ?? [], true)], $this->categories?->Options() ?? []),
            'categoriesUrl' => $request->Url('/admin/articles/categories'),
            'visibilityChoices' => \Xepress\Security\Visibility::Choices($form['visibility'] ?? '', 'the site (' . \Xepress\Security\Visibility::Label($this->settings->Get('visibility')) . ')'),
            'item' => $row === null ? '' : 'page:' . $row['id'],
            'saved' => AdminController::TakeSaved($this->session, 'page', $row),
        ], $errors === [] ? 200 : 422);
    }

    /**
     * A category select's options: $none first (value 0), then every category in tree order.
     *
     * @return array<int, array{value: int, label: string, selected: bool}>
     */
    public static function CategoryChoices(?CategoryRepository $categories, int $selected, string $none): array
    {
        $choices = [['value' => 0, 'label' => $none, 'selected' => $selected === 0]];
        foreach ($categories?->Options() ?? [] as $option)
            $choices[] = ['value' => $option['id'], 'label' => $option['label'], 'selected' => $option['id'] === $selected];
        return $choices;
    }

    private function Tabs(Request $request): array
    {
        return array_values(array_filter([
            ['text' => 'Pages', 'url' => $request->Url('/admin/pages')],
            $this->auth->Can('menu.update') ? ['text' => 'Menu', 'url' => $request->Url('/admin/pages/menu')] : null,
        ]));
    }

    /** Draws previews with the site's theme (set by App). */
    public ?SiteController $site = null;

    /**
     * POST /admin/pages/preview and /admin/pages/{id}/preview: the editor's form as the site would show it, saving
     * nothing. GET /admin/pages/{id}/preview: the page as it's saved (a draft too).
     */
    public function Preview(Request $request, ?int $id): Response
    {
        $post = $request->method === 'POST';
        if ($guard = $this->Guard($request, $post))
            return $guard;
        $row = $id === null ? null : $this->pages->Find($id);
        if (($id !== null && $row === null) || $this->site === null)
            return $this->Missing($request);
        $now = \Xepress\Database\Clock::Now();
        $row ??= ['id' => 0, 'slug' => 'preview', 'kind' => PageRepository::CONTENT, 'status' => PageRepository::DRAFT, 'title' => '',
            'description' => '', 'body_html' => '', 'options' => [], 'visibility' => null, 'created_at' => $now, 'updated_at' => $now];
        $editUrl = $row['id'] ? $request->Url("/admin/pages/{$row['id']}/edit") : '';
        if (!$post)
            return $this->site->PreviewPage($request, $row, $row['status'] === PageRepository::PUBLISHED ? 'This is how it\'s published.'
                : 'This is a draft: only people who can edit pages see it.', $editUrl);

        $kind = $request->Input('kind', $row['kind']) === PageRepository::FEED ? PageRepository::FEED : PageRepository::CONTENT;
        $row = ['title' => $request->Input('title') !== '' ? $request->Input('title') : 'Untitled', 'kind' => $kind,
            'description' => $request->Input('description'), 'updated_at' => $now,
            'body_html' => (new \Xepress\Content\Html())->Clean(str_replace("\r\n", "\n", (string)($request->post['body'] ?? ''))),
            'options' => PageRepository::CleanOptions($kind, ['per_page' => $request->Input('per_page', '0'),
                'categories' => PageRepository::FeedCategories(['categories' => is_array($request->post['categories'] ?? null) ? $request->post['categories'] : []])])] + $row;
        return $this->site->PreviewPage($request, $row, 'Your changes, not saved yet: close this tab to go back to editing.', '');
    }

    private function Missing(Request $request): Response
    {
        $this->session->Flash('warning', 'That page doesn\'t exist anymore.');
        return Response::Redirect($request->Url('/admin/pages'));
    }

    private function Guard(Request $request, bool $post = false): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/admin/login'));
        if ($post && !$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }
}
