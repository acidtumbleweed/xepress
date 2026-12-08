<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Content\ContentException;
use Xepress\Content\ContentExport;
use Xepress\Content\ContentImport;
use Xepress\Content\ContentPackage;
use Xepress\Database\Database;
use Xepress\Desktop\DriveVault;
use Xepress\Desktop\DriveVaultException;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Admin → Tools → Content: import a content file (docs/CONTENT.md) in two steps (upload → see what it would do →
 * import), and export the site's content. The uploaded file waits in storage/imports/ between the two steps.
 *
 * In desktop mode ($vault) the same .zip can be kept in xe-agent's drive vault (DriveVault) and read back from it: the
 * copy read back goes through the same check and import as an uploaded file.
 */
final class ContentController
{
    private const PENDING = '_content_import';

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
        private readonly bool $realUploads = true,
        /** Desktop mode: fn(): ?DriveVault (null = xe-agent isn't running); null elsewhere. */
        private readonly ?\Closure $vault = null,
    ) {}

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $result = $this->session->Get('_content_result');
        $this->session->Remove('_content_result');
        return $this->Render($request, null, is_array($result) ? $result : null);
    }

    /** Step 1: a file (or a pack that comes with xepress) → what importing it would do. */
    public function Check(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $this->Forget();
        $pack = $request->Input('pack');
        $packs = ContentPackage::Bundled($this->config->root);
        try
        {
            if ($pack !== '')
            {
                if (!isset($packs[$pack]))
                    throw new ContentException('That content pack isn\'t here.');
                $pending = ['pack' => $pack, 'name' => $packs[$pack]['title']];
            }
            else
            {
                $file = $request->files[0] ?? null;
                if ($file === null)
                    throw new ContentException('Choose a content file (.json or .zip) to import.');
                if ((int)$file['error'] !== UPLOAD_ERR_OK || ($this->realUploads && !is_uploaded_file($file['tmp_name'])))
                    throw new ContentException('The file didn\'t arrive in one piece (or it\'s larger than the server accepts: ' . ini_get('upload_max_filesize') . ' per file).');
                $directory = $this->config->storage . '/imports';
                if (!is_dir($directory) && !@mkdir($directory, 0775, true))
                    throw new ContentException("Can't create $directory: make storage/ writable by the web server.");
                $this->Tidy($directory);
                $target = $directory . '/' . bin2hex(random_bytes(12)) . '.upload';
                if (!($this->realUploads ? move_uploaded_file($file['tmp_name'], $target) : rename($file['tmp_name'], $target)))
                    throw new ContentException('The file couldn\'t be kept for the import.');
                $pending = ['file' => basename($target), 'name' => basename((string)$file['name'])];
            }
            $this->session->Set(self::PENDING, $pending);
            $plan = $this->Importer($request)->Plan($this->Package($pending), ContentImport::DEFAULTS);
            return $this->Render($request, ['plan' => $plan, 'name' => $pending['name']] , null);
        }
        catch (ContentException $e)
        {
            $this->Forget();
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url('/admin/tools/content'));
        }
    }

    /** Step 2: import the file that was checked, with the options chosen. */
    public function Import(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $back = Response::Redirect($request->Url('/admin/tools/content'));
        $pending = $this->session->Get(self::PENDING);
        if (!is_array($pending))
        {
            $this->session->Flash('warning', 'Choose the file again: the one you checked isn\'t waiting anymore.');
            return $back;
        }
        $options = [
            'update' => $request->Input('mode') === 'update',
            'site' => $request->Input('site') === '1',
            'theme' => $request->Input('theme') === '1',
            'menu' => $request->Input('menu') === '1',
            'pages' => $request->Input('choose_pages') !== '1' || $request->Input('pages') === '1',
        ];
        // Some categories ticked = only their articles; all of them = everything.
        if ($request->Input('choose_categories') === '1')
        {
            $chosen = array_values(array_filter((array)($request->post['categories'] ?? []), 'is_string'));
            if (count($chosen) < (int)$request->Input('category_count'))
                $options['categories'] = $chosen;
        }
        try
        {
            $report = $this->Importer($request)->Apply($this->Package($pending), $options, (int)$this->auth->User()['id']);
            if (!$report['applied'])
                throw new ContentException('The file has problems; nothing was imported: ' . implode(' ', array_slice($report['errors'], 0, 3)));
            $c = $report['counts'];
            $summary = "{$c['create']} new, {$c['update']} updated, {$c['skip']} left as they were, {$c['same']} already there";
            $this->log->Add('content.import', $pending['name'], $summary . ($options['update'] ? ' (update)' : ''), (int)$this->auth->User()['id'], $request->ip);
            $this->session->Set('_content_result', ['name' => $pending['name'], 'summary' => $summary, 'warnings' => $report['warnings'],
                'items' => array_values(array_filter($report['items'], fn($i) => $i['action'] !== 'same'))]);
            $this->session->Flash('success', "Imported “{$pending['name']}”: $summary.");
            $this->Forget();
        }
        catch (ContentException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        return $back;
    }

    public function Cancel(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $this->Forget();
        return Response::Redirect($request->Url('/admin/tools/content'));
    }

    /** The site's content as a .zip (content.json + media/) or one .json. */
    public function Export(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $export = new ContentExport($this->db, $this->config);
        $name = 'content-' . gmdate('Y-m-d');
        try
        {
            if ($request->Query('as') === 'json')
                return new Response($export->Json(), 200, ['Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name.json\"", 'Cache-Control' => 'no-store']);
            $file = tempnam(sys_get_temp_dir(), 'xpexport');
            $export->Zip($file);
            $zip = (string)file_get_contents($file);
            @unlink($file);
            return new Response($zip, 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name.zip\"", 'Cache-Control' => 'no-store']);
        }
        catch (ContentException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
            return Response::Redirect($request->Url('/admin/tools/content'));
        }
    }

    /** POST /admin/tools/content/vault/save: everything (the .zip) into xe-agent's drive vault. */
    public function VaultSave(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $back = Response::Redirect($request->Url('/admin/tools/content'));
        $file = null;
        try
        {
            $vault = $this->Vault();
            $file = tempnam(sys_get_temp_dir(), 'xpvault');
            (new ContentExport($this->db, $this->config))->Zip($file);
            $data = (string)file_get_contents($file);
            $counts = $this->Counts();
            $title = (string)((new \Xepress\Repository\SettingsRepository($this->db))->All()['title'] ?? 'xepress');
            $label = "$title: {$counts['articles']} articles, {$counts['pages']} pages, {$counts['media']} files";
            // xe-agent's window waits for the person: let go of the session meanwhile, so the app's other windows work.
            $saved = $this->session->Released(fn() => $vault->Save(DriveVault::ITEM, $data, $label));
            $drive = (string)($saved['drive_name'] ?? '') !== '' ? (string)$saved['drive_name'] : basename((string)($saved['drive'] ?? ''));
            $where = $drive !== '' ? ' on ' . $drive : '';
            $this->log->Add('content.vault', 'save', $label . ' (' . DriveVault::Size(strlen($data)) . ')', (int)$this->auth->User()['id'], $request->ip);
            $this->session->Flash('success', 'Saved to your drive vault' . $where . ': ' . $label . ' (' . DriveVault::Size(strlen($data)) . ').');
        }
        catch (DriveVaultException $e)
        {
            $this->session->Flash('danger', DriveVault::Explain($e));
        }
        catch (ContentException $e)
        {
            $this->session->Flash('danger', $e->getMessage());
        }
        finally
        {
            if ($file !== null)
                @unlink($file);
        }
        return $back;
    }

    /** POST /admin/tools/content/vault/load: the copy in the drive vault → the same check as an uploaded file. */
    public function VaultLoad(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $this->Forget();
        try
        {
            $vault = $this->Vault();
            $loaded = $this->session->Released(fn() => $vault->Load(DriveVault::ITEM));
            $directory = $this->config->storage . '/imports';
            if (!is_dir($directory) && !@mkdir($directory, 0775, true))
                throw new ContentException("Can't create $directory.");
            $this->Tidy($directory);
            $target = $directory . '/' . bin2hex(random_bytes(12)) . '.upload';
            if (file_put_contents($target, $loaded['data']) === false)
                throw new ContentException('The copy couldn\'t be kept for the import.');
            $saved = substr((string)($loaded['saved'] ?? ''), 0, 10);
            $pending = ['file' => basename($target), 'name' => 'the drive vault\'s copy' . ($saved !== '' ? " of $saved" : '')];
            $this->session->Set(self::PENDING, $pending);
            $plan = $this->Importer($request)->Plan($this->Package($pending), ContentImport::DEFAULTS);
            return $this->Render($request, ['plan' => $plan, 'name' => $pending['name']], null);
        }
        catch (DriveVaultException $e)
        {
            $this->session->Flash('danger', DriveVault::Explain($e));
        }
        catch (ContentException $e)
        {
            $this->Forget();
            $this->session->Flash('danger', $e->getMessage());
        }
        return Response::Redirect($request->Url('/admin/tools/content'));
    }

    private function Vault(): DriveVault
    {
        $vault = $this->vault === null ? null : ($this->vault)();
        if ($vault === null)
            throw new DriveVaultException('unavailable', 'xe-agent isn\'t running: start it (it keeps the drive vault), then try again.');
        return $vault;
    }

    /** The drive vault box: null outside desktop mode. */
    private function VaultView(Request $request): ?array
    {
        if ($this->vault === null)
            return null;
        $view = ['running' => false, 'status' => '', 'allowed' => false, 'items' => [], 'problem' => '',
            'saveAction' => $request->Url('/admin/tools/content/vault/save'), 'loadAction' => $request->Url('/admin/tools/content/vault/load'),
            'max' => DriveVault::Size(DriveVault::MAX_BYTES)];
        try
        {
            $vault = ($this->vault)();
            if ($vault === null)
                return $view;
            $view['running'] = true;
            $view['status'] = $vault->Status();
            $view['allowed'] = $view['status'] === 'allowed';
            if ($view['allowed'])
                foreach ($vault->Items() as $item)
                    if (($item['name'] ?? '') === DriveVault::ITEM)
                        $view['items'][] = ['label' => (string)($item['label'] ?? ''), 'drive' => (string)($item['drive_name'] ?? ''),
                            'saved' => DriveVault::When((string)($item['saved'] ?? '')), 'size' => DriveVault::Size((int)($item['bytes'] ?? 0)), 'locked' => !empty($item['locked'])];
        }
        catch (DriveVaultException $e)
        {
            $view['problem'] = DriveVault::Explain($e);
        }
        return $view;
    }

    private function Counts(): array
    {
        return ['pages' => (int)$this->db->Value('SELECT COUNT(*) FROM pages'), 'articles' => (int)$this->db->Value('SELECT COUNT(*) FROM articles'), 'media' => (int)$this->db->Value('SELECT COUNT(*) FROM media WHERE deleted_at IS NULL')];
    }

    private function Render(Request $request, ?array $check, ?array $result): Response
    {
        $counts = $this->Counts();
        $plan = $check['plan'] ?? null;
        return $this->view->Render('admin/content', [
            'packs' => array_values(array_map(fn(array $p) => ['name' => $p['name'], 'title' => $p['title'], 'summary' => $p['summary']], ContentPackage::Bundled($this->config->root))),
            'checkAction' => $request->Url('/admin/tools/content/check'),
            'importAction' => $request->Url('/admin/tools/content/import'),
            'cancelAction' => $request->Url('/admin/tools/content/cancel'),
            'exportZip' => $request->Url('/admin/tools/content/export'),
            'exportJson' => $request->Url('/admin/tools/content/export') . '?as=json',
            'toolsUrl' => $request->Url('/admin/tools'),
            'docsUrl' => 'https://github.com/acidtumbleweed/xepress/blob/main/docs/CONTENT.md',
            'maxUpload' => ini_get('upload_max_filesize'),
            'zip' => class_exists(\ZipArchive::class),
            'counts' => $counts,
            'vault' => $check === null ? $this->VaultView($request) : null,
            'check' => $plan === null ? null : [
                'name' => $check['name'],
                'errors' => $plan['errors'],
                'warnings' => $plan['warnings'],
                'ok' => $plan['errors'] === [],
                'items' => array_map(fn(array $i) => $i + ['tag' => self::Tag($i['action']), 'actionLabel' => self::Label($i['action'])], $plan['items']),
                'counts' => $plan['counts'],
                'existing' => $plan['counts']['skip'] > 0,
                'has' => $plan['has'],
                'categories' => array_map(fn(array $c) => $c + ['value' => $c['slug']], $plan['categories']),
                'categoryCount' => count($plan['categories']),
            ],
            'result' => $result === null ? null : ['items' => array_map(fn(array $i) => $i + ['tag' => self::Tag($i['action']), 'actionLabel' => self::Label($i['action'])], $result['items'])] + $result,
        ]);
    }

    private static function Label(string $action): string
    {
        return ['create' => 'new', 'update' => 'update', 'skip' => 'already there', 'same' => 'already there', 'set' => 'set', 'replace' => 'replace'][$action] ?? $action;
    }

    private static function Tag(string $action): string
    {
        return ['create' => 'is-success', 'update' => 'is-warning', 'set' => 'is-info', 'replace' => 'is-warning'][$action] ?? '';
    }

    private function Importer(Request $request): ContentImport
    {
        return new ContentImport($this->db, $this->config, $request->base, $request->assetBase);
    }

    private function Package(array $pending): ContentPackage
    {
        if (isset($pending['pack']))
        {
            $packs = ContentPackage::Bundled($this->config->root);
            return ContentPackage::Open($packs[$pending['pack']]['path'] ?? throw new ContentException('That content pack isn\'t here anymore.'));
        }
        $file = $this->config->storage . '/imports/' . basename((string)($pending['file'] ?? ''));
        if (!is_file($file))
            throw new ContentException('Choose the file again: the one you checked isn\'t waiting anymore.');
        return ContentPackage::Open($file, $pending['name']);
    }

    /** Drops the waiting file. */
    private function Forget(): void
    {
        $pending = $this->session->Get(self::PENDING);
        if (is_array($pending) && isset($pending['file']))
            @unlink($this->config->storage . '/imports/' . basename($pending['file']));
        $this->session->Remove(self::PENDING);
    }

    /** Files left waiting for more than a day are removed. */
    private function Tidy(string $directory): void
    {
        foreach (glob("$directory/*.upload") ?: [] as $file)
            if (filemtime($file) < time() - 86400)
                @unlink($file);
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
