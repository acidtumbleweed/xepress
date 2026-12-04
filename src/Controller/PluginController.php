<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Plugin\Api;
use Xepress\Plugin\PluginException;
use Xepress\Plugin\PluginInfo;
use Xepress\Plugin\PluginPackage;
use Xepress\Plugin\Plugins;
use Xepress\Plugin\Registry;
use Xepress\Repository\PluginRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\CodeGate;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Theme\Fields;
use Xepress\View\View;

/**
 * Admin → Plugins: the plugins on the site (switch them on and off, install, delete), their settings, and the admin
 * pages they add. Installing and switching on runs PHP, so both go through the CodeGate (the owner's password, the
 * server's 'plugin_code' switch, the admin log).
 */
final class PluginController
{
    public function __construct(
        private readonly Plugins $plugins,
        private readonly Registry $registry,
        private readonly PluginRepository $directory,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly CodeGate $gate,
        private readonly bool $realUploads = true,
    ) {}

    public static function Tabs(Request $request): array
    {
        return [
            ['text' => 'Plugins', 'url' => $request->Url('/admin/plugins')],
            ['text' => 'Themes', 'url' => $request->Url('/admin/plugins/themes')],
        ];
    }

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $this->directory->SyncPlugins($this->plugins);

        $rows = [];
        $broken = [];
        foreach ($this->plugins->All() as $slug => $plugin)
        {
            if ($plugin instanceof PluginException)
            {
                $broken[] = ['slug' => $slug, 'error' => $plugin->getMessage()];
                continue;
            }
            $record = $this->directory->Find(PluginRepository::PLUGIN, $slug);
            $changes = $plugin->bundled ? null : PluginPackage::Changes($plugin, $this->plugins->InstalledDirectory());
            $base = $request->Url("/admin/plugins/$slug");
            $enabled = $this->plugins->IsEnabled($slug);
            $components = array_values(array_filter($this->registry->components, fn($c) => $c['slug'] === $slug));
            $rows[] = [
                'slug' => $slug,
                'name' => $plugin->name,
                'version' => $plugin->version,
                'author' => $plugin->author,
                'homepage' => Fields::SafeUrl($plugin->homepage) ? $plugin->homepage : '',
                'description' => $plugin->description,
                'bundled' => $plugin->bundled,
                'enabled' => $enabled && !$this->plugins->SafeMode(),
                'error' => $this->plugins->Error($slug),
                'changed' => $changes === null ? [] : $changes,
                'php' => $plugin->main !== '',
                'components' => implode(', ', array_map(fn($c) => $c['icon'] . ' ' . $c['label'], $components)),
                'hasPage' => isset($this->registry->adminPages[$slug]['']),
                'hasSettings' => isset($this->registry->settings[$slug]),
                'installed' => $record === null ? '' : Clock::Human($record['created_at']),
                'pageUrl' => $base,
                'settingsUrl' => "$base/settings",
                'enableAction' => "$base/enable",
                'disableAction' => "$base/disable",
                'deleteAction' => "$base/delete",
            ];
        }
        usort($rows, fn($a, $b) => [!$a['enabled'], $a['name']] <=> [!$b['enabled'], $b['name']]);

        return $this->view->Render('admin/plugins', [
            'plugins' => $rows,
            'broken' => $broken,
            'tabs' => self::Tabs($request),
            'tabCurrent' => $request->Url('/admin/plugins'),
            'uploadAction' => $request->Url('/admin/plugins/upload'),
            'safeMode' => $this->plugins->SafeMode(),
            'allowed' => $this->gate->PluginsAllowed(),
            'confirmed' => $this->auth->Confirmed(),
            'zip' => class_exists(\ZipArchive::class),
            'docsUrl' => 'https://github.com/acidtumbleweed/xepress/blob/main/docs/PLUGINS.md',
        ]);
    }

    public function Upload(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $back = Response::Redirect($request->Url('/admin/plugins'));
        $file = $request->files[0] ?? null;
        if ($file === null || (int)$file['error'] !== UPLOAD_ERR_OK || ($this->realUploads && !is_uploaded_file($file['tmp_name'])))
        {
            $this->session->Flash('warning', $file === null ? 'Choose a plugin .zip to install.' : 'The upload didn\'t arrive in one piece (or is larger than the server accepts: ' . ini_get('upload_max_filesize') . ').');
            return $back;
        }
        try
        {
            if (($refused = $this->gate->CheckPlugin($request, 'plugin upload: ' . basename((string)$file['name']))) !== null)
                throw new PluginException($refused['message']);
            $result = (new PluginPackage($this->plugins))->Install($file['tmp_name'], $request->Input('replace') === '1');
            $plugin = $result['plugin'];
            $this->directory->RecordPlugin($plugin, 'upload', isset($this->auth->User()['id']) ? (int)$this->auth->User()['id'] : null, $result['checksum'], $result['size'], trim($request->Input('notes')));
            $this->gate->Log($request, 'plugin.install', $plugin->slug, ($result['replaced'] ? 'Replaced' : 'Installed') . " $plugin->name $plugin->version from " . basename((string)$file['name']) . ' (sha256 ' . substr($result['checksum'], 0, 12) . ').');
            $this->session->Flash('success', ($result['replaced'] ? "Updated $plugin->name to $plugin->version." : "Installed $plugin->name $plugin->version.") . ($this->plugins->IsEnabled($plugin->slug) ? '' : ' It\'s off until you switch it on.'));
        }
        catch (PluginException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        finally
        {
            @unlink($file['tmp_name']);
        }
        return $back;
    }

    public function Enable(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $plugin = $this->plugins->Get($slug);
        try
        {
            if ($plugin === null)
                throw new PluginException('That plugin doesn\'t exist (anymore).');
            if (($refused = $this->gate->CheckPlugin($request, "plugin: $slug")) !== null)
                throw new PluginException($refused['message']);
            $this->plugins->Enable($plugin);
            $this->gate->Log($request, 'plugin.enable', $slug, "Switched $plugin->name $plugin->version on.");
            $this->session->Flash('success', "$plugin->name is on." . ($this->plugins->SafeMode() ? ' (Safe mode is on, so no plugin loads until it\'s switched off.)' : ''));
        }
        catch (PluginException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        return Response::Redirect($request->Url('/admin/plugins'));
    }

    public function Disable(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $this->plugins->Disable($slug);
        $this->gate->Log($request, 'plugin.disable', $slug, 'Switched it off.');
        $this->session->Flash('success', 'Switched ' . ($this->plugins->Get($slug)->name ?? $slug) . ' off. Its components no longer show; your articles keep their places for them.');
        return Response::Redirect($request->Url('/admin/plugins'));
    }

    public function Delete(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        try
        {
            $name = $this->plugins->Get($slug)->name ?? $slug;
            $this->plugins->Delete($slug);
            $this->directory->MarkRemoved(PluginRepository::PLUGIN, $slug);
            $this->gate->Log($request, 'plugin.delete', $slug, "Deleted $name and its files.");
            $this->session->Flash('success', "Deleted $name.");
        }
        catch (PluginException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        return Response::Redirect($request->Url('/admin/plugins'));
    }

    // region A plugin's settings and admin pages

    public function Settings(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request, $request->IsPost()))
            return $guard;
        $plugin = $this->Loaded($slug);
        $fields = $this->registry->settings[$slug] ?? null;
        if ($plugin === null || $fields === null)
            return $this->Missing($request, $plugin === null ? 'That plugin isn\'t on.' : 'That plugin has no settings.');

        if ($request->IsPost())
        {
            $input = is_array($request->post['settings'] ?? null) ? $request->post['settings'] : [];
            $values = [];
            foreach ($fields as $field)
                $values[$field['key']] = Fields::Clean($field, $input[$field['key']] ?? ($field['type'] === 'toggle' ? false : null));
            $this->settings->Save(["plugin.$slug.settings" => json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            $this->gate->Log($request, 'plugin.settings', $slug, 'Saved the settings.');
            $this->session->Flash('success', "Saved {$plugin->name}'s settings.");
            return Response::Redirect($request->Url("/admin/plugins/$slug/settings"));
        }

        $values = Api::Values($this->settings, $slug, $fields);
        $view = [];
        foreach ($fields as $field)
        {
            $value = $values[$field['key']];
            $item = $field + ['name' => "settings[{$field['key']}]", 'value' => is_bool($value) ? ($value ? '1' : '') : (string)$value, 'checked' => $value === true, 'preview' => '', 'unitLabel' => $field['unit'] ?? ''];
            if (isset($field['options']))
                $item['options'] = array_map(fn($o) => $o + ['selected' => (string)$value === $o['value'], 'stack' => Fields::FontStack($o['value'])], $field['options']);
            $view[] = $item;
        }
        return $this->view->Render('admin/plugin-settings', [
            'plugin' => $this->PluginView($plugin, $request),
            'fields' => $view,
            'action' => $request->Url("/admin/plugins/$slug/settings"),
            'libraryUrl' => $request->Url('/admin/media') . '?format=json&type=images',
            'uploadUrl' => $request->Url('/admin/media') . '?format=json',
        ]);
    }

    /** A plugin's own admin page (GET or POST): its handler's variables, drawn with its admin/<view>.html. */
    public function Page(Request $request, string $slug, string $page = ''): Response
    {
        if ($guard = $this->Guard($request, $request->IsPost()))
            return $guard;
        $plugin = $this->Loaded($slug);
        $definition = $this->registry->adminPages[$slug][$page] ?? null;
        if ($plugin === null || $definition === null)
            return $this->Missing($request, $plugin === null ? 'That plugin isn\'t on.' : 'That plugin has no such page.');

        try
        {
            $result = $definition['handler'] === null ? [] : ($definition['handler'])($request, $this->ApiFor($plugin, $request));
        }
        catch (\Throwable $e)
        {
            error_log("xepress plugin $slug: " . $e);
            return Response::Text("$plugin->name's page failed: " . $e->getMessage(), 500);
        }
        if ($result instanceof Response)
            return $result;

        $build = $this->plugins->AdminBuildDirectory($slug);
        if (!is_file("$build/{$definition['view']}.php"))
        {
            try
            {
                $this->plugins->BuildAdmin($plugin);
            }
            catch (PluginException $e)
            {
                return Response::Text($e->getMessage(), 500);
            }
        }
        return $this->view->ForBuild($build)->Render($definition['view'], (array)$result + ['plugin' => $this->PluginView($plugin, $request), 'title' => $definition['title']]);
    }

    // endregion

    /** fn(PluginInfo): Api, the same Api the plugin got in Register() (set by App). */
    public ?\Closure $makeApi = null;

    private function ApiFor(PluginInfo $plugin, Request $request): Api
    {
        if ($this->makeApi !== null)
            return ($this->makeApi)($plugin);
        return new Api($plugin, $this->registry, $this->settings, $this->plugins->Config(), $request, $this->auth->User(), \Closure::fromCallable(fn() => $this->plugins->Rebuild($plugin)));
    }

    /** What plugin admin views get as {plugin[...]}. */
    private function PluginView(PluginInfo $plugin, Request $request): array
    {
        return [
            'slug' => $plugin->slug, 'name' => $plugin->name, 'version' => $plugin->version,
            'assets' => $request->Url("/plugin/$plugin->slug/" . Plugins::AssetVersion($plugin)),
            'url' => $request->Url("/admin/plugins/$plugin->slug"),
            'settingsUrl' => $request->Url("/admin/plugins/$plugin->slug/settings"),
            'hasSettings' => isset($this->registry->settings[$plugin->slug]),
            'listUrl' => $request->Url('/admin/plugins'),
        ];
    }

    /** An enabled plugin that registered this request. */
    private function Loaded(string $slug): ?PluginInfo
    {
        return $this->registry->plugins[$slug] ?? null;
    }

    private function Missing(Request $request, string $message): Response
    {
        $this->session->Flash('warning', $message);
        return Response::Redirect($request->Url('/admin/plugins'));
    }

    /**
     * The editor's live view of components: POST items = [{key, config}, ...] (JSON) → {ok, html: [...]}, each drawn
     * by its plugin with the active theme's build, exactly as on the site (just not placed: the editor places it).
     */
    public function Preview(Request $request, ?\Xepress\Plugin\Components $components): Response
    {
        if ($this->auth->User() === null || !$this->csrf->Valid($request))
            return Response::Json(['ok' => false, 'error' => 'Your session expired: reload the page.'], 403);
        $items = json_decode($request->Input('items'), true);
        if (!is_array($items) || $components === null)
            return Response::Json(['ok' => true, 'html' => []]);
        $html = [];
        foreach (array_slice($items, 0, 60) as $item)
        {
            $key = is_array($item) ? (string)($item['key'] ?? '') : '';
            $config = is_array($item) && is_array($item['config'] ?? null) ? $item['config'] : [];
            $html[] = $this->registry->Component($key) === null ? '' : $components->Render($key, $config);
        }
        return Response::Json(['ok' => true, 'html' => $html]);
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
