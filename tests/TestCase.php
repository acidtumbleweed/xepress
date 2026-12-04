<?php

namespace Xepress\Tests;

use Xepress\App;
use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Security\ArraySession;

/**
 * Runs the real application in-process: real routing, compiled views and SQLite (in a temp folder), with an in-memory
 * session standing in for the browser's.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected string $storage;
    protected ArraySession $session;
    protected App $app;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/xepress-test-' . bin2hex(random_bytes(4));
        mkdir($this->storage);
        putenv("XEPRESS_UPLOADS=$this->storage/uploads");
        $this->session = new ArraySession();
        $this->Boot();
    }

    protected function tearDown(): void
    {
        \Xepress\Security\Roles::Reset();
        // Themes a test installed or copied live in its storage, but their builds go to build/themes: remove those.
        foreach (glob("$this->storage/themes/*", GLOB_ONLYDIR) ?: [] as $theme)
        {
            $slug = basename($theme);
            if (!is_dir(dirname(__DIR__) . "/themes/$slug"))
            {
                \Xepress\Theme\Themes::Remove(dirname(__DIR__) . "/build/themes/$slug");
                @unlink(dirname(__DIR__) . "/build/themes/$slug.error");
            }
        }
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    /** (Re)creates the app from the files on disk, like a new request in a new process would. */
    protected function Boot(): void
    {
        $root = dirname(__DIR__);
        $file = "$this->storage/config.php";
        $config = new Config($root, is_file($file) ? require $file : null, $this->storage, true);
        $this->app = new App($config, $this->session, false);
    }

    /** POSTs files as if uploaded: name => contents. */
    protected function Upload(array $files, array $query = []): Response
    {
        $list = [];
        foreach ($files as $name => $contents)
        {
            $tmp = tempnam($this->storage, 'upload');
            file_put_contents($tmp, $contents);
            $list[] = ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
        }
        $data = ['_token' => $this->session->Get('_csrf') ?? $this->Token()];
        return $this->app->Handle(new Request('POST', '/admin/media', $query, $data, '/site', '/site', false, '', $list));
    }

    /** POSTs a form with one file (name => contents) in $field, as if uploaded. */
    protected function PostFile(string $route, string $name, string $contents, array $data = []): Response
    {
        $tmp = tempnam($this->storage, 'upload');
        file_put_contents($tmp, $contents);
        $file = ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
        $data += ['_token' => $this->session->Get('_csrf') ?? $this->Token()];
        return $this->app->Handle(new Request('POST', $route, [], $data, '/site', '/site', false, '', [$file]));
    }

    /** A .zip made from path => contents. */
    protected function Zip(array $files): string
    {
        $file = tempnam($this->storage, 'zip');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        foreach ($files as $path => $contents)
            $zip->addFromString($path, $contents);
        $zip->close();
        $data = (string)file_get_contents($file);
        unlink($file);
        return $data;
    }

    /** A small real PNG image. */
    protected static function Png(int $width = 4, int $height = 3): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    protected function Get(string $route, array $query = []): Response
    {
        return $this->app->Handle(new Request('GET', $route, $query, [], '/site', '/site'));
    }

    /** POSTs a form; the CSRF token is added unless $token is false. */
    protected function Post(string $route, array $data = [], bool $token = true): Response
    {
        if ($token)
            $data += ['_token' => $this->session->Get('_csrf') ?? $this->Token()];
        return $this->app->Handle(new Request('POST', $route, [], $data, '/site', '/site'));
    }

    private function Token(): string
    {
        $this->Get('/');
        return $this->session->Get('_csrf');
    }

    protected function Install(string $password = 'correct-horse-battery'): void
    {
        $response = $this->Post('/install', [
            'title' => 'Test Site', 'tagline' => 'Testing things', 'name' => 'Owner',
            'email' => 'owner@example.com', 'password' => $password, 'password_confirm' => $password,
        ]);
        $this->assertSame(303, $response->status, $response->body);
        $this->Boot();
    }

    protected function Database(): Database
    {
        $config = require "$this->storage/config.php";
        return Database::Sqlite($this->storage . '/' . $config['database']);
    }

    /** Creates an article through the editor form and returns its id. */
    protected function Write(string $title, string $body = 'Body text.', string $action = 'publish', array $extra = []): int
    {
        $response = $this->Post('/admin/articles', ['title' => $title, 'body' => $body, 'action' => $action, 'status' => 'draft'] + $extra);
        $this->assertSame(303, $response->status, $response->body);
        preg_match('#/admin/articles/(\d+)/edit#', $response->headers['Location'], $m);
        return (int)$m[1];
    }

    protected static function Text(Response $response): string
    {
        return html_entity_decode(strip_tags($response->body), ENT_QUOTES | ENT_HTML5);
    }
}
