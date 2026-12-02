<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\PluginRepository;
use Xepress\Security\Auth;
use Xepress\Security\CodeGate;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\ThemeException;
use Xepress\Theme\ThemePackage;
use Xepress\Theme\Themes;
use Xepress\View\View;

/**
 * Admin → Plugins: the site's plugin directory. Themes for now: submit one as a .zip (it's checked, built and added to
 * the directory, ready to activate in Appearance) and download any theme as a .zip to share it.
 */
final class PluginsController
{
    private readonly Themes $themes;

    public function __construct(
        private readonly PluginRepository $plugins,
        private readonly SiteTheme $site,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly CodeGate $gate,
        private readonly bool $realUploads = true,
    ) {
        $this->themes = $site->Themes();
    }

    /** Admin → Plugins → Themes: the theme directory. */
    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;

        $this->plugins->Sync($this->themes);
        $active = $this->site->Active()->slug;
        $rows = array_map(function (array $row) use ($request, $active) {
            $installed = $row['status'] === 'installed' && $this->themes->Get($row['slug']) !== null;
            return [
                'slug' => $row['slug'],
                'name' => $row['name'],
                'version' => $row['version'],
                'author' => $row['author'],
                'description' => $row['description'],
                'notes' => $row['notes'],
                'source' => ['bundled' => 'Built in', 'upload' => 'Submitted', 'copy' => 'Made here'][$row['source']] ?? $row['source'],
                'submitter' => $row['submitter'] ?? '',
                'installed' => $installed,
                'active' => $row['slug'] === $active,
                'date' => Clock::Human($row['created_at']),
                'updated' => Clock::Human($row['updated_at']),
                'size' => $row['size'] > 0 ? \Xepress\Content\MediaStore::Bytes((int)$row['size']) : '',
                'appearanceUrl' => $request->Url("/admin/appearance/{$row['slug']}/customize"),
                'downloadUrl' => $request->Url("/admin/plugins/themes/{$row['slug']}/download"),
            ];
        }, $this->plugins->All());

        return $this->view->Render('admin/plugins-themes', [
            'themes' => $rows,
            'action' => $request->Url('/admin/plugins/themes'),
            'zip' => class_exists(\ZipArchive::class),
            'maxSize' => ini_get('upload_max_filesize'),
            'starterUrl' => $request->Url('/admin/plugins/themes/default/download'),
            'appearanceUrl' => $request->Url('/admin/appearance'),
            'tabs' => PluginController::Tabs($request),
            'tabCurrent' => $request->Url('/admin/plugins/themes'),
            'codeEnabled' => $this->gate->Enabled(),
            'confirmed' => $this->gate->Ready(),
        ]);
    }

    /** A submitted theme .zip: checked, installed into storage/themes, built and added to the directory. */
    public function SubmitTheme(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;

        $file = $request->files[0] ?? null;
        $back = Response::Redirect($request->Url('/admin/plugins/themes'));
        if ($file === null || (int)$file['error'] === UPLOAD_ERR_NO_FILE)
        {
            $this->session->Flash('warning', 'Choose a theme .zip to submit.');
            return $back;
        }
        if ((int)$file['error'] !== UPLOAD_ERR_OK)
        {
            $this->session->Flash('danger', in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'The file is larger than the server accepts (' . ini_get('upload_max_filesize') . '). See Admin → Tools.'
                : 'The upload didn\'t arrive in one piece. Try again.');
            return $back;
        }
        if ($this->realUploads && !is_uploaded_file($file['tmp_name']))
        {
            $this->session->Flash('danger', 'That isn\'t a valid upload.');
            return $back;
        }

        if (($refused = $this->gate->Check($request, 'theme upload: ' . basename((string)$file['name']))) !== null)
        {
            $this->session->Flash('danger', $refused['message']);
            @unlink($file['tmp_name']);
            return $back;
        }
        try
        {
            $result = (new ThemePackage($this->themes))->Install($file['tmp_name'], $request->Input('replace') === '1');
            $theme = $result['theme'];
            $this->plugins->Record($theme, 'upload', $this->auth->User()['id'] ?? null, $result['checksum'], $result['size'], trim($request->Input('notes')));
            $this->gate->Log($request, 'theme.submit', $theme->slug, ($result['replaced'] ? 'Replaced' : 'Added') . " $theme->name $theme->version from " . basename((string)$file['name']) . ' (sha256 ' . substr($result['checksum'], 0, 12) . ').');
            $this->session->Flash('success', ($result['replaced'] ? "Updated $theme->name to $theme->version." : "Added $theme->name $theme->version to your themes.")
                . ' Preview it, then activate it in Appearance.');
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        finally
        {
            if (is_file($file['tmp_name']))
                @unlink($file['tmp_name']);
        }
        return $back;
    }

    public function DownloadTheme(Request $request, string $slug): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $theme = $this->themes->Get($slug);
        if ($theme === null)
        {
            $this->session->Flash('warning', 'That theme doesn\'t exist (anymore).');
            return Response::Redirect($request->Url('/admin/plugins/themes'));
        }
        try
        {
            $file = (new ThemePackage($this->themes))->Export($theme);
        }
        catch (ThemeException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url('/admin/plugins/themes'));
        }
        $zip = (string)file_get_contents($file);
        @unlink($file);
        return new Response($zip, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $theme->slug . '-' . preg_replace('/[^0-9A-Za-z.-]/', '', $theme->version) . '.zip"',
            'Content-Length' => (string)strlen($zip),
        ]);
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
