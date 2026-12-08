<?php

namespace Xepress\Tests;

use Xepress\Desktop\Desktop;
use Xepress\Http\Request;

/** Desktop mode: installs itself, signs the owner in, the optional lock, and never on a web server. */
final class DesktopTest extends TestCase
{
    private const ENV = ['XEPRESS_DESKTOP=1', 'PHPXE_DESKTOP=1', 'PHPXE_TOKEN=run-one', 'XEPRESS_DESKTOP_OWNER=Pat Example',
        'XEPRESS_DESKTOP_TITLE=My journal', 'XEPRESS_DESKTOP_THEME=broadsheet'];

    protected function setUp(): void
    {
        foreach (self::ENV as $pair)
            putenv($pair);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach (self::ENV as $pair)
            putenv(explode('=', $pair)[0]);
        parent::tearDown();
    }

    public function testInstallsItselfAndSignsTheOwnerIn(): void
    {
        $response = $this->Get('/admin');
        $this->assertSame(200, $response->status, $response->body);
        $config = require "$this->storage/config.php";
        $this->assertTrue($config['desktop']);
        $this->assertSame('off', $config['mail']['transport']);
        $this->assertFalse($config['updates']);

        $user = $this->Database()->One('SELECT name, email, role FROM users');
        $this->assertSame(['name' => 'Pat Example', 'email' => Desktop::EMAIL, 'role' => 'owner'], $user);
        $settings = array_column($this->Database()->All('SELECT name, value FROM settings'), 'value', 'name');
        $this->assertSame('My journal', $settings['title']);
        $this->assertSame('broadsheet', $settings['theme']);
        $this->assertSame('closed', $settings['registration']);

        // Account pages step aside; signing out without a lock has nothing to do.
        $this->Boot();
        $this->assertSame('/site/admin', $this->Get('/signin')->headers['Location']);
        $this->assertSame('/site/admin', $this->Get('/join')->headers['Location']);
        $this->assertSame('/site/admin/desktop', $this->Post('/signout')->headers['Location']);
        $this->assertIsInt($this->session->Get('_user'));
        // Code changes need no password: the computer's sign-in is the gate.
        $this->assertStringNotContainsString('name="password"', $this->Get('/admin/tools/storage')->body);
        $this->assertStringContainsString('App lock', $this->Get('/admin')->body);
    }

    public function testTheLockAsksOncePerRun(): void
    {
        $this->Get('/admin');
        $this->Boot();
        $this->assertSame(200, $this->Get('/admin/desktop')->status);
        $short = $this->Post('/admin/desktop', ['action' => 'set', 'passphrase' => 'abc', 'passphrase_confirm' => 'abc']);
        $this->assertSame(303, $short->status);
        $this->assertFalse(Desktop::Locked($this->Config()));
        $this->Post('/admin/desktop', ['action' => 'set', 'passphrase' => 'open sesame', 'passphrase_confirm' => 'open sesame']);
        $this->assertTrue(Desktop::Locked($this->Config()));
        $this->assertStringNotContainsString('open sesame', (string)file_get_contents("$this->storage/config.php"));
        $this->Boot();
        $this->assertSame(200, $this->Get('/admin')->status, 'this run stays unlocked');

        // A new run of the app (a new token): locked.
        putenv('PHPXE_TOKEN=run-two');
        $this->Boot();
        $locked = $this->Get('/admin/articles/new');
        $this->assertSame('/site/unlock?next=%2Fadmin%2Farticles%2Fnew', $locked->headers['Location']);
        $this->assertNull($this->session->Get('_user'));
        $this->assertStringContainsString('Passphrase', $this->Get('/unlock')->body);
        $wrong = $this->Post('/unlock', ['passphrase' => 'nope']);
        $this->assertSame(422, $wrong->status);
        $right = $this->Post('/unlock', ['passphrase' => 'open sesame', 'next' => '/admin/articles/new']);
        $this->assertSame('/site/admin/articles/new', $right->headers['Location']);
        $this->assertSame(200, $this->Get('/admin/articles/new')->status);
        $this->assertSame('/site/admin', $this->Post('/unlock', ['passphrase' => 'x', 'next' => '//evil.example'])->headers['Location']);

        // Confirmations take the passphrase.
        $this->session->Set('_confirmed_until', 0);
        $this->assertStringContainsString('name="password"', $this->Get('/admin/tools/storage')->body);

        // Lock now; then removing the lock needs the current passphrase.
        $this->assertSame('/site/unlock', $this->Post('/lock')->headers['Location']);
        $this->Post('/unlock', ['passphrase' => 'open sesame']);
        $this->Post('/admin/desktop', ['action' => 'remove', 'current' => 'wrong']);
        $this->assertTrue(Desktop::Locked($this->Config()));
        $this->Post('/admin/desktop', ['action' => 'remove', 'current' => 'open sesame']);
        $this->assertFalse(Desktop::Locked($this->Config()));
        putenv('PHPXE_TOKEN=run-three');
        $this->Boot();
        $this->assertSame(200, $this->Get('/admin')->status);
    }

    public function testTheDriveVaultKeepsACopyAndBringsItBack(): void
    {
        putenv('PHPXE_APP_ID=com.example.journal');
        $vault = ['status' => 'pending', 'items' => [], 'calls' => [], 'refuse' => null];
        $fake = function (string $method, string $path, ?array $body, array $headers) use (&$vault) {
            $vault['calls'][] = $path;
            if ($path === '/v1/hello')
                return [200, ['app' => $body['app'], 'status' => $vault['status']] + (in_array('X-Xe-Agent-Key: k1', $headers, true) ? [] : ['key' => 'k1'])];
            if ($vault['status'] !== 'allowed')
                return [403, ['error' => ['type' => 'pending', 'message' => 'Waiting.']]];
            if ($vault['refuse'] !== null)
                return [408, ['error' => ['type' => $vault['refuse'], 'message' => 'No.']]];
            return match ($path) {
                '/v1/vault/list' => [200, ['items' => array_values(array_map(fn($i) => array_diff_key($i, ['data' => 1]) + ['drive_name' => 'KEY'], $vault['items']))]],
                '/v1/vault/save' => [200, ['saved' => $vault['items'][$body['name']] = ['drive' => '/media/me/KEY', 'name' => $body['name'],
                    'label' => $body['label'], 'saved' => '2026-12-08 10:00:00', 'bytes' => strlen(base64_decode($body['data'])), 'locked' => false, 'data' => $body['data']]]],
                '/v1/vault/load' => isset($vault['items'][$body['name']]) ? [200, $vault['items'][$body['name']]] : [404, ['error' => ['type' => 'not_found', 'message' => 'Not there.']]],
            };
        };
        // xe-agent not running (no advert): the box says how to start it.
        putenv('XDG_RUNTIME_DIR=' . $this->storage . '/no-runtime');
        $this->assertStringContainsString('Start <strong>xe-agent</strong>', $this->Get('/admin/tools/content')->body);
        putenv('XDG_RUNTIME_DIR');
        \Xepress\Desktop\DriveVault::$transport = $fake;

        // Running, but the person hasn't allowed the app in xe-agent yet.
        $this->assertStringContainsString('allow it under <strong>Apps</strong>', $this->Get('/admin/tools/content')->body);
        $this->assertSame('k1', trim((string)file_get_contents("$this->storage/xe-agent.key")), 'the key xe-agent issued is kept');
        $this->Post('/admin/tools/content/vault/save');
        $this->assertStringContainsString('xe-agent hasn', (string)($this->session->Get('_flash')['text'] ?? ''));

        // Allowed: save a copy, see it, write more, bring it back.
        $vault['status'] = 'allowed';
        $this->Write('Before the trip', 'Packing list.');
        $this->assertStringContainsString('No copy on the drives', $this->Get('/admin/tools/content')->body);
        $saved = $this->Post('/admin/tools/content/vault/save');
        $this->assertSame(303, $saved->status);
        $this->assertStringContainsString('Saved to your drive vault on KEY', (string)$this->session->Get('_flash')['text']);
        $this->assertArrayHasKey('site', $vault['items']);
        $this->assertStringContainsString('articles', $vault['items']['site']['label']);
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM admin_log WHERE action = 'content.vault'"));
        $this->assertStringContainsString('<strong>KEY</strong>', $this->Get('/admin/tools/content')->body);

        $this->Database()->Run("DELETE FROM articles WHERE title = 'Before the trip'");
        $check = $this->Post('/admin/tools/content/vault/load');
        $this->assertSame(200, $check->status, $check->body);
        $this->assertStringContainsString('the drive vault', $check->body);
        $this->assertStringContainsString('Before the trip', $check->body);
        $this->Post('/admin/tools/content/import', ['mode' => 'skip']);
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM articles WHERE title = 'Before the trip'"));

        // Nobody opened the vault in time: said plainly, nothing changes.
        $vault['refuse'] = 'not_confirmed';
        $this->Post('/admin/tools/content/vault/load');
        $this->assertStringContainsString('Nobody opened the vault', (string)$this->session->Get('_flash')['text']);
        \Xepress\Desktop\DriveVault::$transport = null;
        putenv('PHPXE_APP_ID');
    }

    public function testNeverOnAWebServer(): void
    {
        putenv('PHPXE_TOKEN');
        $this->assertSame('/site/install', $this->Get('/')->headers['Location'], 'no per-run token: the normal installer');
        putenv('PHPXE_TOKEN=run-one');
        $this->assertFalse(Desktop::On(new Request('GET', '/', [], [], '', '', false, '203.0.113.9')), 'someone else\'s address');
        $this->assertTrue(Desktop::On(new Request('GET', '/', [], [], '', '', false, '127.0.0.1')));
        putenv('PHPXE_DESKTOP');
        $this->assertFalse(Desktop::On(new Request('GET', '/', [], [], '', '', false, '127.0.0.1')));
        putenv('PHPXE_DESKTOP=1');
    }

    private function Config(): \Xepress\Config
    {
        return new \Xepress\Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage);
    }
}
