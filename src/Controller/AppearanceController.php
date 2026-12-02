<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\MediaRepository;
use Xepress\Security\Auth;
use Xepress\Security\CodeGate;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Theme\Blocks;
use Xepress\Theme\Fields;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\Theme;
use Xepress\Theme\ThemeException;
use Xepress\Theme\Themes;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Admin → Appearance: choose a theme, customize its settings, arrange its blocks, and edit its templates.
 */
final class AppearanceController
{
    private readonly Themes $themes;

    public function __construct(
        private readonly SiteTheme $site,
        private readonly MediaRepository $media,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly CodeGate $gate,
    ) {
        $this->themes = $site->Themes();
    }

    // region Themes

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;

        $active = $this->site->Active()->slug;
        $cards = [];
        $broken = [];
        foreach ($this->themes->All() as $slug => $theme)
        {
            if ($theme instanceof ThemeException)
            {
                $broken[] = ['slug' => $slug, 'error' => $theme->getMessage()];
                continue;
            }
            $cards[] = $this->Card($theme, $request) + ['active' => $slug === $active];
        }
        usort($cards, fn($a, $b) => [!$a['active'], $a['name']] <=> [!$b['active'], $b['name']]);

        return $this->view->Render('admin/appearance/themes', [
            'themes' => $cards,
            'broken' => $broken,
            'pluginsUrl' => $request->Url('/admin/plugins'),
        ]);
    }

    public function Activate(Request $request, string $slug): Response
    {
        return $this->Act($request, $slug, function (Theme $theme) use ($request) {
            $this->site->Activate($theme);
            $this->gate->Log($request, 'theme.activate', $theme->slug, "Made $theme->name $theme->version the site's theme.");
            return "$theme->name is now your site's theme.";
        });
    }

    public function Copy(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);
        try
        {
            $copy = $this->themes->Copy($theme, $request->Input('name'));
            // The copy starts with the original's choices.
            $this->site->SaveValues($copy, $this->site->Values($theme));
            if ($this->site->HasCustomLayout($theme))
                $this->site->SaveLayout($copy, $this->site->Layout($theme));
            $this->site->SaveCss($copy, $this->site->Css($theme));
            $this->gate->Log($request, 'theme.copy', $copy->slug, "Copied $theme->name $theme->version as $copy->name.");
            $this->session->Flash('success', "Made $copy->name: a copy you can change. It isn't your site's theme until you activate it.");
            return Response::Redirect($request->Url("/admin/appearance/$copy->slug/editor"));
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url('/admin/appearance'));
        }
    }

    public function Delete(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if ($slug === $this->site->Active()->slug)
        {
            $this->session->Flash('warning', 'That\'s your site\'s theme: activate another one before deleting it.');
            return Response::Redirect($request->Url('/admin/appearance'));
        }
        try
        {
            $name = $this->themes->Get($slug)?->name ?? $slug;
            $this->themes->Delete($slug);
            $this->gate->Log($request, 'theme.delete', $slug, "Deleted $name and its files.");
            $this->session->Flash('success', "Deleted $name.");
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        return Response::Redirect($request->Url('/admin/appearance'));
    }

    public function Rebuild(Request $request, string $slug): Response
    {
        return $this->Act($request, $slug, function (Theme $theme) {
            $done = $this->themes->Build($theme);
            return "Built $theme->name in {$done['ms']} ms.";
        }, $request->Input('back'));
    }

    // endregion

    // region Customize (the theme's settings)

    public function Customize(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $values = $this->site->Values($theme);
        $groups = [];
        foreach ($theme->SettingGroups() as $group => $fields)
            $groups[] = ['name' => $group, 'fields' => array_map(fn(array $f) => $this->FieldView($f, $values[$f['key']], "settings[{$f['key']}]", $request), $fields)];

        return $this->view->Render('admin/appearance/customize', $this->Common($theme, $request, 'customize') + [
            'groups' => $groups,
            'css' => $this->site->Css($theme),
            'action' => $request->Url("/admin/appearance/$theme->slug/customize"),
            'resetAction' => $request->Url("/admin/appearance/$theme->slug/customize/reset"),
            'libraryUrl' => $request->Url('/admin/media') . '?format=json&type=images',
            'uploadUrl' => $request->Url('/admin/media') . '?format=json',
        ]);
    }

    public function SaveCustomize(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $this->site->SaveValues($theme, is_array($request->post['settings'] ?? null) ? $request->post['settings'] : []);
        $this->site->SaveCss($theme, (string)($request->post['css'] ?? ''));
        if ($request->WantsJson())
            return Response::Json(['ok' => true, 'message' => 'Saved.']);
        $this->session->Flash('success', "Saved $theme->name's settings.");
        return Response::Redirect($request->Url("/admin/appearance/$theme->slug/customize"));
    }

    public function ResetCustomize(Request $request, string $slug): Response
    {
        return $this->Act($request, $slug, function (Theme $theme) {
            $this->site->ResetValues($theme);
            return "$theme->name's settings are back to the theme's defaults (your additional CSS is kept).";
        }, "/admin/appearance/$slug/customize");
    }

    // endregion

    // region Layout (blocks in regions)

    public function Layout(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $types = [];
        foreach (Blocks::Types() as $type => $info)
            $types[$type] = ['label' => $info['label'], 'icon' => $info['icon'], 'description' => $info['description'], 'fields' => $info['fields']];

        // Image blocks show their picture in the editor: send the images they use.
        $images = [];
        foreach ($this->site->Layout($theme) as $blocks)
            foreach ($blocks as $block)
                if (($block['image'] ?? 0) > 0 && ($row = $this->media->Find((int)$block['image'])) !== null)
                    $images[$block['image']] = Present::Media($row, $request)['url'];

        $data = [
            'regions' => $theme->regions,
            'layout' => $this->site->Layout($theme),
            'types' => $types,
            'show' => Blocks::SHOW,
            'images' => (object)$images,
            'categories' => $this->site->CategoryChoices(),
        ];
        return $this->view->Render('admin/appearance/layout', $this->Common($theme, $request, 'layout') + [
            'data' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            'hasRegions' => $theme->regions !== [],
            'custom' => $this->site->HasCustomLayout($theme),
            'action' => $request->Url("/admin/appearance/$theme->slug/layout"),
            'resetAction' => $request->Url("/admin/appearance/$theme->slug/layout/reset"),
            'libraryUrl' => $request->Url('/admin/media') . '?format=json&type=images',
            'uploadUrl' => $request->Url('/admin/media') . '?format=json',
        ]);
    }

    public function SaveLayout(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $layout = json_decode((string)($request->post['layout'] ?? ''), true);
        if (!is_array($layout))
        {
            $this->session->Flash('danger', 'The layout didn\'t arrive in one piece: nothing was changed.');
            return Response::Redirect($request->Url("/admin/appearance/$theme->slug/layout"));
        }
        $this->site->SaveLayout($theme, $layout);
        if ($request->WantsJson())
            return Response::Json(['ok' => true, 'layout' => $this->site->Layout($theme)]);
        $this->session->Flash('success', "Saved $theme->name's layout.");
        return Response::Redirect($request->Url("/admin/appearance/$theme->slug/layout"));
    }

    public function ResetLayout(Request $request, string $slug): Response
    {
        return $this->Act($request, $slug, function (Theme $theme) {
            $this->site->ResetLayout($theme);
            return "$theme->name's layout is back to the theme's own.";
        }, "/admin/appearance/$slug/layout");
    }

    // endregion

    // region Editor (the theme's files)

    public function Editor(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $files = $this->themes->Files($theme);
        $path = $request->Query('file', 'components/layout.html');
        $paths = array_column($files, 'path');
        if (!in_array($path, $paths, true))
            $path = in_array('components/layout.html', $paths, true) ? 'components/layout.html' : ($paths[0] ?? 'theme.json');

        $contents = '';
        $error = null;
        try
        {
            $contents = $this->themes->ReadFile($theme, $path);
        }
        catch (ThemeException $e)
        {
            $error = $e->getMessage();
        }

        $groups = [];
        foreach ($files as $file)
        {
            $folder = str_contains($file['path'], '/') ? explode('/', $file['path'])[0] : 'Theme';
            $groups[$folder][] = $file + [
                'name' => basename($file['path']),
                'url' => $request->Url("/admin/appearance/$theme->slug/editor") . '?file=' . rawurlencode($file['path']),
                'current' => $file['path'] === $path,
                'tag' => str_starts_with($file['path'], 'components/') ? '<theme-' . basename($file['path'], '.html') . '>' : (str_starts_with($file['path'], 'overrides/') ? '<' . basename($file['path'], '.html') . '>' : ''),
            ];
        }
        $order = ['Theme' => 0, 'components' => 1, 'overrides' => 2, 'assets' => 3];
        uksort($groups, fn($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));

        return $this->view->Render('admin/appearance/editor', $this->Common($theme, $request, 'editor') + [
            'groups' => array_map(fn($name, $items) => ['name' => $name === 'Theme' ? 'Theme' : "$name/", 'files' => $items], array_keys($groups), $groups),
            'path' => $path,
            'contents' => $contents,
            'readError' => $error,
            'mode' => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) { 'html' => 'html', 'css' => 'css', 'js' => 'javascript', 'json' => 'json', default => 'text' },
            'editable' => !$theme->bundled && $this->gate->Enabled() && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), Themes::EDITABLE, true),
            'codeEnabled' => $this->gate->Enabled(),
            'confirmed' => $this->gate->Ready(),
            'confirmAction' => $request->Url('/admin/confirm'),
            'history' => $this->History($theme, $request),
            'action' => $request->Url("/admin/appearance/$theme->slug/editor"),
            'newAction' => $request->Url("/admin/appearance/$theme->slug/editor/new"),
            'deleteAction' => $request->Url("/admin/appearance/$theme->slug/editor/delete"),
            'copyAction' => $request->Url("/admin/appearance/$theme->slug/copy"),
            'required' => $path === 'theme.json' || in_array($path, array_map(fn($c) => "components/$c.html", Theme::REQUIRED), true),
            'buildError' => $this->themes->BuildError($theme->slug),
        ]);
    }

    /** Saves a file, then rebuilds the theme. A file that doesn't compile is still saved; the live site keeps its last good build. */
    public function SaveFile(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $path = $request->Input('path');
        if (($refused = $this->gate->Check($request, "$slug/$path")) !== null)
        {
            if ($request->WantsJson())
                return Response::Json(['saved' => false, 'built' => false, 'message' => $refused['message'], 'error' => null,
                    'needsConfirm' => $refused['reason'] === CodeGate::CONFIRM, 'off' => $refused['reason'] === CodeGate::OFF], 403);
            $this->session->Flash('danger', $refused['message']);
            return Response::Redirect($request->Url("/admin/appearance/$slug/editor") . '?file=' . rawurlencode($path));
        }
        $result = $this->WriteAndBuild($theme, $path, (string)($request->post['contents'] ?? ''), $request);
        if ($request->WantsJson())
            return Response::Json($result, $result['saved'] ? 200 : 422);

        $this->session->Flash($result['built'] ? 'success' : ($result['saved'] ? 'warning' : 'danger'), $result['message']);
        return Response::Redirect($request->Url("/admin/appearance/$slug/editor") . '?file=' . rawurlencode($path));
    }

    public function NewFile(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);

        $path = trim($request->Input('path'), " /");
        if (!str_contains($path, '/'))
            $path = (str_ends_with($path, '.html') ? 'components/' : 'assets/') . $path;
        if (pathinfo($path, PATHINFO_EXTENSION) === '' && str_starts_with($path, 'components/'))
            $path .= '.html';
        if (($refused = $this->gate->Check($request, "$slug/$path")) !== null)
        {
            $this->session->Flash('danger', $refused['message']);
            return Response::Redirect($request->Url("/admin/appearance/$slug/editor"));
        }
        try
        {
            $existing = array_column($this->themes->Files($theme), 'path');
            if (in_array($path, $existing, true))
                throw new ThemeException("$path already exists.");
            $starter = match (true)
            {
                str_starts_with($path, 'components/') => "<!-- <theme-" . basename($path, '.html') . " />: use it from any template. -->\n<div class=\"" . basename($path, '.html') . "\">\n    <children />\n</div>\n",
                str_ends_with($path, '.css') => "/* " . basename($path) . " */\n",
                default => '',
            };
            $this->themes->WriteFile($theme, $path, $starter);
            $this->gate->Log($request, 'file.new', "$slug/$path", 'Added the file.');
            $this->session->Flash('success', "Created $path.");
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url("/admin/appearance/$slug/editor"));
        }
        return Response::Redirect($request->Url("/admin/appearance/$slug/editor") . '?file=' . rawurlencode($path));
    }

    public function DeleteFile(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);
        $path = $request->Input('path');
        if (($refused = $this->gate->Check($request, "$slug/$path")) !== null)
        {
            $this->session->Flash('danger', $refused['message']);
            return Response::Redirect($request->Url("/admin/appearance/$slug/editor") . '?file=' . rawurlencode($path));
        }
        try
        {
            $before = is_file("$theme->directory/$path") ? (string)file_get_contents("$theme->directory/$path") : null;
            $this->themes->DeleteFile($theme, $path);
            $this->gate->Log($request, 'file.delete', "$slug/$path", 'Deleted the file (was ' . \Xepress\Repository\AdminLog::Hash($before) . ').');
            $built = $this->TryBuild($theme);
            $this->session->Flash($built === null ? 'success' : 'warning', "Deleted $path." . ($built === null ? '' : " The theme no longer builds: $built"));
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        return Response::Redirect($request->Url("/admin/appearance/$slug/editor"));
    }

    /** @return array{saved: bool, built: bool, message: string, error: ?string} */
    private function WriteAndBuild(Theme $theme, string $path, string $contents, Request $request): array
    {
        try
        {
            $before = is_file("$theme->directory/$path") ? (string)file_get_contents("$theme->directory/$path") : null;
            $this->themes->WriteFile($theme, $path, $contents);
        }
        catch (ThemeException $e)
        {
            return ['saved' => false, 'built' => false, 'message' => $e->getMessage(), 'error' => $e->getMessage()];
        }
        $theme = $this->themes->Get($theme->slug) ?? $theme;   // theme.json may have changed
        $error = $this->TryBuild($theme);
        $this->gate->Log($request, 'file.save', "$theme->slug/$path", sprintf('%s → %s, %d bytes; %s.',
            \Xepress\Repository\AdminLog::Hash($before), \Xepress\Repository\AdminLog::Hash(str_replace("\r\n", "\n", $contents)), strlen($contents),
            $error === null ? 'built' : 'doesn\'t build'));
        return $error === null
            ? ['saved' => true, 'built' => true, 'message' => "Saved $path and rebuilt the theme.", 'error' => null]
            : ['saved' => true, 'built' => false, 'message' => "Saved $path, but the theme doesn't build, so your site keeps its last good version until it does.", 'error' => $error];
    }

    private function TryBuild(Theme $theme): ?string
    {
        try
        {
            $this->themes->Build($theme);
            return null;
        }
        catch (ThemeException $e)
        {
            return $e->getMessage();
        }
    }

    // endregion

    // region Shared

    /** POST /admin/confirm: the owner confirms their password before changing theme code. */
    public function Confirm(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403) : $guard;
        $ok = $this->gate->Confirm($request, (string)($request->post['password'] ?? ''));
        if ($request->WantsJson())
            return Response::Json(['ok' => $ok, 'error' => $ok ? null : 'That password isn\'t right.'], $ok ? 200 : 422);
        $this->session->Flash($ok ? 'success' : 'danger', $ok ? 'Confirmed: you can change theme code for the next 15 minutes.' : 'That password isn\'t right.');
        $back = $request->Input('back');
        return Response::Redirect(str_starts_with($back, $request->Url('/admin')) ? $back : $request->Url('/admin/appearance'));
    }

    /** The last changes to a theme's files, for the editor. */
    private function History(Theme $theme, Request $request): array
    {
        return array_map(fn(array $row) => [
            'what' => \Xepress\Repository\AdminLog::LABELS[$row['action']] ?? $row['action'],
            'subject' => str_starts_with($row['subject'], "$theme->slug/") ? substr($row['subject'], strlen($theme->slug) + 1) : $row['subject'],
            'detail' => $row['detail'],
            'who' => $row['user'] ?? '',
            'when' => \Xepress\Database\Clock::Human($row['created_at']) . ' ' . substr($row['created_at'], 11, 5) . ' UTC',
            'ip' => $row['ip'],
        ], $this->gate->Recent(10, $theme->slug));
    }

    /** A theme for the theme grid. */
    private function Card(Theme $theme, Request $request): array
    {
        $base = $request->Url("/admin/appearance/$theme->slug");
        $screenshot = str_starts_with($theme->screenshot, 'assets/') && $this->themes->IsBuilt($theme->slug)
            ? $request->Url("/theme/$theme->slug/" . $this->themes->AssetVersion($theme->slug) . '/' . substr($theme->screenshot, 7))
            : null;
        return [
            'slug' => $theme->slug,
            'name' => $theme->name,
            'version' => $theme->version,
            'author' => $theme->author,
            'homepage' => Fields::SafeUrl($theme->homepage) ? $theme->homepage : '',
            'description' => $theme->description,
            'bundled' => $theme->bundled,
            'screenshot' => $screenshot,
            'built' => $this->themes->IsBuilt($theme->slug),
            'error' => $this->themes->BuildError($theme->slug),
            'settings' => count($theme->settings),
            'regions' => count($theme->regions),
            'previewUrl' => $request->Url('/') . '?preview=' . rawurlencode($theme->slug),
            'customizeUrl' => "$base/customize",
            'layoutUrl' => "$base/layout",
            'editorUrl' => "$base/editor",
            'activateAction' => "$base/activate",
            'copyAction' => "$base/copy",
            'deleteAction' => "$base/delete",
            'buildAction' => "$base/build",
            'downloadUrl' => $request->Url("/admin/plugins/themes/$theme->slug/download"),
        ];
    }

    /** What every theme page (customize, layout, editor) shows at the top. */
    private function Common(Theme $theme, Request $request, string $tab): array
    {
        $base = $request->Url("/admin/appearance/$theme->slug");
        return [
            'theme' => $this->Card($theme, $request) + ['active' => $theme->slug === $this->site->Active()->slug],
            'tab' => $tab,
            'tabs' => [
                ['text' => '← All themes', 'url' => $request->Url('/admin/appearance')],
                ['text' => 'Customize', 'url' => "$base/customize"],
                ['text' => 'Layout', 'url' => "$base/layout"],
                ['text' => 'Edit files', 'url' => "$base/editor"],
            ],
            'tabCurrent' => "$base/$tab",
        ];
    }

    /** A field ready for the customize form: its value, input name, and per-option state for selects. */
    private function FieldView(array $field, mixed $value, string $name, Request $request): array
    {
        if ($field['type'] === 'categories')
        {
            $ticked = array_flip(is_array($value) ? $value : []);
            return $field + ['name' => $name, 'value' => '', 'checked' => false, 'preview' => '', 'unitLabel' => '',
                'options' => array_map(fn(array $c) => $c + ['selected' => isset($ticked[$c['slug']])], $this->site->CategoryChoices())];
        }
        $view = $field + ['name' => $name, 'value' => is_bool($value) ? ($value ? '1' : '') : (string)$value, 'checked' => $value === true, 'preview' => '', 'unitLabel' => $field['unit'] ?? ''];
        if (isset($field['options']))
            $view['options'] = array_map(fn($o) => $o + ['selected' => (string)$value === $o['value']], $field['options']);
        if ($field['type'] === 'image' && (int)$value > 0 && ($row = $this->media->Find((int)$value)) !== null)
            $view['preview'] = Present::Media($row, $request)['url'];
        if ($field['type'] === 'font')
            $view['options'] = array_map(fn($o) => $o + ['stack' => Fields::FontStack($o['value'])], $view['options']);
        return $view;
    }

    /** Runs an action on a theme from a POST, flashing what happened; returns to $back (or the theme list). */
    private function Act(Request $request, string $slug, callable $action, string $back = ''): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
            return $this->Missing($request);
        try
        {
            $this->session->Flash('success', $action($theme));
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        $back = str_starts_with($back, '/admin/') ? $back : '/admin/appearance';
        return Response::Redirect($request->Url($back));
    }

    private function Missing(Request $request): Response
    {
        $this->session->Flash('warning', 'That theme doesn\'t exist (anymore).');
        return Response::Redirect($request->Url('/admin/appearance'));
    }

    private function Guard(Request $request, bool $post = false): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/admin/login'));
        if ($post && !$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }

    // endregion
}
