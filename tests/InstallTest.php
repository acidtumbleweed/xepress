<?php

namespace Xepress\Tests;

final class InstallTest extends TestCase
{
    public function testEverythingRedirectsToTheInstallerUntilInstalled(): void
    {
        $response = $this->Get('/');
        $this->assertSame(303, $response->status);
        $this->assertSame('/site/install', $response->headers['Location']);

        $form = $this->Get('/install');
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('Install xepress', $form->body);
        $this->assertStringContainsString('name="_token"', $form->body);
    }

    public function testValidation(): void
    {
        $response = $this->Post('/install', ['title' => '', 'name' => '', 'email' => 'nope', 'password' => 'short', 'password_confirm' => 'short']);
        $this->assertSame(422, $response->status);
        $text = self::Text($response);
        $this->assertStringContainsString('Give your site a title.', $text);
        $this->assertStringContainsString('Enter a valid email address', $text);
        $this->assertStringContainsString('at least 10 characters', $text);
        $this->assertFileDoesNotExist("$this->storage/config.php");

        // The form doesn't rely on the browser's own validation (it can block submitting silently); the server's
        // errors are always shown, and the requirement is visible before typing.
        $form = $this->Get('/install')->body;
        $this->assertStringContainsString('novalidate', $form);
        $this->assertStringContainsString('At least 10 characters.', $form);

        $mismatch = $this->Post('/install', ['title' => 'T', 'name' => 'N', 'email' => 'a@b.co', 'password' => 'long-enough-1', 'password_confirm' => 'long-enough-2']);
        $this->assertStringContainsString('The two passwords don\'t match.', self::Text($mismatch));
    }

    public function testRequiresCsrfToken(): void
    {
        $response = $this->Post('/install', ['title' => 'T', 'name' => 'N', 'email' => 'a@b.co', 'password' => 'long-enough-1', 'password_confirm' => 'long-enough-1'], false);
        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('session expired', self::Text($response));
    }

    public function testInstallCreatesTheSiteAndSignsTheOwnerIn(): void
    {
        $this->Install();

        $config = require "$this->storage/config.php";
        $this->assertMatchesRegularExpression('/^xepress-[0-9a-f]{16}\.sqlite$/', $config['database']);
        $this->assertFileExists("$this->storage/{$config['database']}");
        $this->assertIsInt($this->session->Get('_user'));

        $this->assertStringContainsString('Test Site', $this->Get('/')->body);
        $this->assertSame(200, $this->Get('/admin')->status);
        $this->assertSame('/site/', $this->Get('/install')->headers['Location']);   // can't install twice
    }
}
