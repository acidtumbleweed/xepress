<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Security\Visibility;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Admin → Articles → Categories: create, change and delete the categories articles are filed under.
 */
final class CategoriesController
{
    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly SettingsRepository $settings,
    ) {}

    public function Index(Request $request, array $errors = [], ?array $form = null): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $rows = [];
        foreach ($this->categories->Tree() as $top)
        {
            $rows[] = $this->Row($top, null, $request);
            foreach ($top['children'] as $child)
                $rows[] = $this->Row($child, $top, $request);
        }
        $form ??= ['name' => '', 'slug' => '', 'description' => '', 'parent_id' => 0, 'sort' => 'newest', 'position' => 0, 'visibility' => ''];
        return $this->view->Render('admin/categories', [
            'categories' => $rows,
            'canWrite' => $this->auth->Can('articles.create'),
            'form' => $form,
            'parents' => $this->Parents(null, (int)$form['parent_id']),
            'sorts' => self::Sorts($form['sort']),
            'visibilities' => Visibility::Choices($form['visibility'] ?? '', 'its parent, or the site (' . Visibility::Label($this->settings->Get(Visibility::SETTING)) . ')'),
            'errors' => $errors,
            'action' => $request->Url('/admin/articles/categories'),
            'tabs' => AdminController::Tabs($request),
            'tabCurrent' => $request->Url('/admin/articles/categories'),
        ], $errors === [] ? 200 : 422);
    }

    public function Save(Request $request, ?int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if (!$this->auth->Can($id === null ? 'categories.create' : 'categories.update'))
            return Response::Text('Your role can\'t do that.', 403);
        $form = [
            'name' => $request->Input('name'),
            'slug' => $request->Input('slug'),
            'description' => str_replace("\r\n", "\n", $request->Input('description')),
            'parent_id' => (int)$request->Input('parent_id', '0'),
            'sort' => $request->Input('sort', 'newest'),
            'position' => (int)$request->Input('position', '0'),
            'visibility' => (string)(Visibility::Clean($request->Input('visibility')) ?? ''),
        ];
        try
        {
            $id = $this->categories->Save($id, ['parent_id' => $form['parent_id'] ?: null] + $form);
        }
        catch (\InvalidArgumentException $e)
        {
            if ($id === null)
                return $this->Index($request, [$e->getMessage()], $form);
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url('/admin/articles/categories') . "#category-$id");
        }
        $this->session->Flash('success', "Saved “{$this->categories->Find($id)['name']}”.");
        return Response::Redirect($request->Url('/admin/articles/categories'));
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if (!$this->auth->Can('categories.delete'))
            return Response::Text('Your role can\'t do that.', 403);
        $category = $this->categories->Find($id);
        if ($category !== null && $this->categories->Delete($id))
            $this->session->Flash('success', "Deleted “{$category['name']}”.");
        return Response::Redirect($request->Url('/admin/articles/categories'));
    }

    private function Row(array $category, ?array $parent, Request $request): array
    {
        $hasChildren = $this->categories->Children($category['id']) !== [];
        return [
            'id' => $category['id'],
            'name' => $category['name'],
            'slug' => $category['slug'],
            'description' => $category['description'],
            'sort' => $category['sort'],
            'sortLabel' => ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'title' => 'By title'][$category['sort']],
            'position' => $category['position'],
            'child' => $parent !== null,
            'parentName' => $parent['name'] ?? '',
            'published' => $category['published'],
            'total' => $category['total'],
            'url' => Present::CategoryUrl($category['slug'], $request),
            'action' => $request->Url('/admin/articles/categories/' . $category['id']),
            'deleteAction' => $request->Url('/admin/articles/categories/' . $category['id'] . '/delete'),
            'deleteNote' => ($category['total'] > 0 ? ($parent === null ? ' Its articles will have no category.' : " Its articles move to “{$parent['name']}”.") : '')
                . ($hasChildren ? ' Its sub-categories become top-level categories.' : ''),
            // Only a category without sub-categories can go inside another one.
            'parents' => $hasChildren ? [] : $this->Parents($category['id'], $category['parent_id'] ?? 0),
            'sorts' => self::Sorts($category['sort']),
            'visibilities' => Visibility::Choices($category['visibility'] ?? '', $parent !== null ? "“{$parent['name']}”" : 'the site (' . Visibility::Label($this->settings->Get(Visibility::SETTING)) . ')'),
            'visibilityLabel' => ($category['visibility'] ?? null) === null ? '' : Visibility::Label($category['visibility']),
        ];
    }

    /** The categories a category could go in: top-level ones other than itself. */
    private function Parents(?int $self, int $selected): array
    {
        $choices = [['value' => 0, 'label' => 'None (a top-level category)', 'selected' => $selected === 0]];
        foreach ($this->categories->Children(null) as $top)
            if ($top['id'] !== $self)
                $choices[] = ['value' => $top['id'], 'label' => $top['name'], 'selected' => $top['id'] === $selected];
        return $choices;
    }

    private static function Sorts(string $selected): array
    {
        $choices = [];
        foreach (CategoryRepository::SORTS as $value => $label)
            $choices[] = ['value' => $value, 'label' => $label, 'selected' => $value === $selected];
        return $choices;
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
