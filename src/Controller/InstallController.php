<?php

namespace Xepress\Controller;

use Xepress\Config;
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
 * The first-run installer: site name and the owner's account. Creates the SQLite database and storage/config.php.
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
        private $installed
    ) {}

    public function Form(Request $request, array $errors = [], array $old = []): Response
    {
        return $this->view->Render('install', [
            'errors' => $errors,
            'old' => $old + ['title' => '', 'tagline' => '', 'name' => '', 'email' => ''],
            'problems' => $this->Problems(),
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
        $errors = array_merge($errors, $this->Problems());

        if ($errors !== [])
            return $this->Form($request, $errors, $old);

        // A random file name keeps the database from being guessed, even if storage/ were ever exposed.
        $database = 'xepress-' . bin2hex(random_bytes(8)) . '.sqlite';
        $db = Database::Sqlite($this->config->storage . '/' . $database);
        Schema::Upgrade($db->Pdo(), $db->Driver());
        $userId = (new UserRepository($db))->Create($old['name'], $old['email'], $password);
        (new SettingsRepository($db))->Save(['title' => $old['title'], 'tagline' => $old['tagline'] ?: SettingsRepository::DEFAULTS['tagline']]);

        $config = $this->config->Write([
            'database' => $database,
            'installed' => gmdate('Y-m-d H:i:s'),
            'version' => Config::VERSION,
        ]);
        ($this->installed)($config);

        $this->session->Regenerate();
        $this->session->Set('_user', $userId);
        $this->session->Set('_confirmed_until', time() + \Xepress\Security\Auth::CONFIRM_SECONDS);   // the password was just typed
        $this->session->Flash('success', 'Welcome to xepress! Write your first article.');
        return Response::Redirect($request->Url('/admin/articles/new'));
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
