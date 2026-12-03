<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Content\ContentException;
use Xepress\Content\ContentImport;
use Xepress\Content\ContentPackage;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * The first-run installer: site name and the owner's account, and optionally content to start with (a pack from
 * content/ or the owner's own file, docs/CONTENT.md). Creates the SQLite database and storage/config.php.
 */
final class InstallController
{
    /**
     * @param callable(Config): void $installed Called with the new configuration once installed.
     */
    public function __construct(
        private readonly Config $config,
        private readonly Session $session,
        private readonly View $view,
        private $installed,
        private readonly bool $realUploads = true,
    ) {}

    public function Form(Request $request, array $errors = [], array $old = []): Response
    {
        return $this->view->Render('install', [
            'errors' => $errors,
            'old' => $old + ['title' => '', 'tagline' => '', 'name' => '', 'email' => '', 'content' => '', 'url' => $request->Origin(),
                'mail_on' => '', 'host' => '', 'port' => '465', 'noreply_address' => '', 'noreply_name' => '', 'noreply_username' => '',
                'contact_address' => '', 'contact_name' => '', 'contact_username' => ''],
            'encryptions' => array_map(fn(string $k, string $l) => ['value' => $k, 'text' => $l, 'selected' => $k === ($old['encryption'] ?? 'ssl')],
                array_keys(\Xepress\Mail\MailConfig::ENCRYPTIONS), \Xepress\Mail\MailConfig::ENCRYPTIONS),
            'problems' => $this->Problems(),
            'packs' => array_values(array_map(fn(array $p) => ['name' => $p['name'], 'title' => $p['title'], 'summary' => $p['summary'], 'chosen' => ($old['content'] ?? '') === $p['name']],
                ContentPackage::Bundled($this->config->root))),
            'fileChosen' => ($old['content'] ?? '') === 'file',
            'action' => $request->Url('/install'),
        ], $errors === [] ? 200 : 422);
    }

    public function Install(Request $request, \Xepress\Security\Csrf $csrf): Response
    {
        $old = [
            'title' => $request->Input('title'),
            'tagline' => $request->Input('tagline'),
            'name' => $request->Input('name'),
            'email' => $request->Input('email'),
            'content' => $request->Input('content'),
            'url' => $request->Input('url'),
            'mail_on' => $request->Input('mail_on') === '1' ? '1' : '',
            'host' => $request->Input('host'), 'port' => $request->Input('port'), 'encryption' => $request->Input('encryption'),
            'noreply_address' => $request->Input('noreply_address'), 'noreply_name' => $request->Input('noreply_name'),
            'noreply_username' => $request->Input('noreply_username'),
            'contact_address' => $request->Input('contact_address'), 'contact_name' => $request->Input('contact_name'),
            'contact_username' => $request->Input('contact_username'),
        ];
        $password = $request->post['password'] ?? '';
        $confirm = $request->post['password_confirm'] ?? '';

        $errors = [];
        if (!$csrf->Valid($request))
            $errors[] = 'Your session expired. Please submit the form again.';
        if ($old['title'] === '')
            $errors[] = 'Give your site a title.';
        if ($old['name'] === '')
            $errors[] = 'Enter your name.';
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'Enter a valid email address; you\'ll use it to sign in.';
        if (!is_string($password) || strlen($password) < 10)
            $errors[] = 'Choose a password of at least 10 characters.';
        elseif ($password !== $confirm)
            $errors[] = 'The two passwords don\'t match.';
        // The site's address (links in emails start with it) and, optionally, how it sends email. Both can be
        // changed later in Admin → Settings → Email.
        $origin = \Xepress\Mail\MailConfig::CleanOrigin($old['url']);
        if ($old['url'] !== '' && $origin === '')
            $errors[] = 'The site address should look like https://example.com.';
        $mail = \Xepress\Mail\MailConfig::DEFAULTS;
        if ($old['mail_on'] === '1')
        {
            [$mail, $mailErrors] = \Xepress\Mail\MailConfig::Check([
                'transport' => 'smtp', 'host' => $old['host'], 'port' => $old['port'], 'encryption' => $old['encryption'],
                // Each mailbox signs in as itself (hosts like Hostinger require that).
                'noreply' => ['address' => $old['noreply_address'], 'name' => $old['noreply_name'],
                    'username' => $old['noreply_username'], 'password' => (string)($request->post['noreply_password'] ?? '')],
                'contact' => ['address' => $old['contact_address'], 'name' => $old['contact_name'],
                    'username' => $old['contact_username'], 'password' => (string)($request->post['contact_password'] ?? '')],
            ], []);
            $errors = array_merge($errors, $mailErrors);
            if ($origin === '')
                $errors[] = 'Enter the site\'s address: links in emails start with it.';
        }
        $errors = array_merge($errors, $this->Problems());

        // Content to start with: a pack that comes with xepress, or a file of the owner's (docs/CONTENT.md).
        $package = null;
        try
        {
            $package = $this->ContentPackage($old['content'], $request->files[0] ?? null);
        }
        catch (ContentException $e)
        {
            $errors[] = $e->getMessage();
        }

        if ($errors !== [])
            return $this->Form($request, $errors, $old);

        // A random file name keeps the database from being guessed, even if storage/ were ever exposed.
        $database = 'xepress-' . bin2hex(random_bytes(8)) . '.sqlite';
        $db = Database::Sqlite($this->config->storage . '/' . $database);
        Schema::Upgrade($db->Pdo(), $db->Driver());
        $users = new UserRepository($db);
        $userId = $users->Create($old['name'], $old['email'], $password, \Xepress\Security\Roles::OWNER);
        $users->Verified($userId);   // the owner's address is theirs: they typed it while installing
        (new SettingsRepository($db))->Save(['site_base' => $request->base, 'site_asset_base' => $request->assetBase]);

        $imported = null;
        if ($package !== null)
        {
            try
            {
                $imported = (new ContentImport($db, $this->config, $request->base, $request->assetBase))->Apply($package, ContentImport::DEFAULTS, $userId);
                if (!$imported['applied'])
                    throw new ContentException('The content file has problems: ' . implode(' ', array_slice($imported['errors'], 0, 5)) . (count($imported['errors']) > 5 ? ' …' : ''));
            }
            catch (ContentException $e)
            {
                // Nothing is installed: the empty database goes, and so do any files the import stored.
                unset($db);
                @unlink($this->config->storage . '/' . $database);
                return $this->Form($request, [$e->getMessage()], $old);
            }
        }
        // The title typed here wins over the file's; its tagline only when one was typed.
        $settings = new SettingsRepository($db);
        $settings->Save(['title' => $old['title']] + ($old['tagline'] !== '' || $imported === null ? ['tagline' => $old['tagline'] ?: SettingsRepository::DEFAULTS['tagline']] : []));

        $config = $this->config->Write([
            'database' => $database,
            'installed' => gmdate('Y-m-d H:i:s'),
            'version' => Config::VERSION,
        ] + ($origin !== '' ? ['url' => $origin] : []) + ($old['mail_on'] === '1' ? ['mail' => $mail] : []));
        ($this->installed)($config);

        $this->session->Regenerate();
        $this->session->Set('_user', $userId);
        $this->session->Set('_confirmed_until', time() + \Xepress\Security\Auth::CONFIRM_SECONDS);   // the password was just typed
        if ($imported !== null)
        {
            $c = $imported['counts'];
            $this->session->Flash('success', "Welcome to xepress! Your site starts with {$c['create']} imported pages, articles and files."
                . ($imported['warnings'] === [] ? '' : ' Notes from the import: ' . implode(' ', array_slice($imported['warnings'], 0, 3))));
            return Response::Redirect($request->Url('/admin'));
        }
        $this->session->Flash('success', 'Welcome to xepress! Write your first article.');
        return Response::Redirect($request->Url('/admin/articles/new'));
    }

    /** The package chosen to start with ('' = none, a pack's name, or 'file' = the uploaded one). */
    private function ContentPackage(string $choice, ?array $file): ?ContentPackage
    {
        if ($choice === '')
            return null;
        if ($choice === 'file')
        {
            if ($file === null)
                throw new ContentException('Choose the content file to start with (or start with an empty site).');
            if ((int)$file['error'] !== UPLOAD_ERR_OK || ($this->realUploads && !is_uploaded_file($file['tmp_name'])))
                throw new ContentException('The content file didn\'t arrive in one piece (or it\'s larger than the server accepts: ' . ini_get('upload_max_filesize') . ').');
            // Kept until the end of this request: a .zip is read file by file.
            $copy = tempnam(sys_get_temp_dir(), 'xpinstall');
            copy($file['tmp_name'], $copy);
            register_shutdown_function(fn() => @unlink($copy));
            return ContentPackage::Open($copy, (string)$file['name']);
        }
        $packs = ContentPackage::Bundled($this->config->root);
        if (!isset($packs[$choice]))
            throw new ContentException('Choose what to start with again.');
        return ContentPackage::Open($packs[$choice]['path']);
    }

    /** Things that would stop installation, e.g. storage/ or public/uploads/ not writable. */
    private function Problems(): array
    {
        $problems = [];
        $storage = $this->config->storage;
        if (!is_dir($storage) && !@mkdir($storage, 0775, true))
            $problems[] = "Create the folder $storage and make it writable by the web server.";
        elseif (!is_writable($storage))
            $problems[] = "Make $storage writable by the web server (for example: chown www-data $storage).";
        $uploads = $this->config->Uploads();
        if (!is_dir($uploads) && !@mkdir($uploads, 0775, true))
            $problems[] = "Create the folder $uploads and make it writable by the web server, for uploaded images and files.";
        elseif (!is_writable($uploads))
            $problems[] = "Make $uploads writable by the web server (for example: chown www-data $uploads), for uploaded images and files.";
        if (!extension_loaded('pdo_sqlite'))
            $problems[] = 'Enable the pdo_sqlite PHP extension (for example: apt install php-sqlite3).';
        return $problems;
    }
}
