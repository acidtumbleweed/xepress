<?php

namespace Xepress\Tests;

use Symfony\Component\Mime\Email;
use Xepress\Http\Request;
use Xepress\Mail\Mailer;
use Xepress\Mail\Templates;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\RateLimit;

/** Email: confirming addresses, lost passwords, the contact form and its answers, the templates and the settings. */
final class MailTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        Mailer::$outbox = [];
        $this->Install();
    }

    protected function tearDown(): void
    {
        RateLimit::$enabled = true;
        Mailer::$outbox = null;
        parent::tearDown();
    }

    /** Turns email on, as the installer or Settings → Email would. */
    private function MailOn(): void
    {
        $config = require "$this->storage/config.php";
        $config['url'] = 'https://example.test';
        $config['mail'] = [
            'transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl', 'username' => 'noreply@example.test', 'password' => 'secret-mailbox',
            'noreply' => ['address' => 'noreply@example.test', 'name' => ''], 'contact' => ['address' => 'contact@example.test', 'name' => 'Example support'],
        ];
        file_put_contents("$this->storage/config.php", "<?php\n\nreturn " . var_export($config, true) . ";\n");
        $this->Boot();
    }

    /** The last email sent. */
    private function Last(): Email
    {
        $this->assertNotEmpty(Mailer::$outbox, 'No email was sent.');
        return end(Mailer::$outbox);
    }

    private static function LinkIn(Email $email, string $route): string
    {
        preg_match('#https://example\.test/site' . preg_quote($route, '#') . '/([A-Za-z0-9_-]+)#', (string)$email->getTextBody(), $m);
        return $m[1] ?? '';
    }

    private function Join(string $email): void
    {
        $this->Post('/signout');
        $this->Get('/join');
        // A visitor's Host header must never end up in an emailed link.
        $request = new Request('POST', '/join', [], ['name' => 'Jo Joiner', 'email' => $email, 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD,
            '_token' => $this->session->Get('_csrf')], '/site', '/site', false, '', [], 'evil.example');
        $this->assertSame(303, $this->app->Handle($request)->status);
    }

    public function testJoiningSendsAConfirmationLinkThatWorksOnce(): void
    {
        $this->MailOn();
        $this->Join('jo@example.com');
        $email = $this->Last();
        $this->assertSame('jo@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('noreply@example.test', $email->getFrom()[0]->getAddress());
        $this->assertStringNotContainsString('evil.example', (string)$email->getHtmlBody() . $email->getTextBody());
        $token = self::LinkIn($email, '/verify');
        $this->assertNotSame('', $token);
        $this->assertNull($this->Database()->Value('SELECT email_verified_at FROM users WHERE email = ?', ['jo@example.com']));
        // Only a hash of the token is stored.
        $this->assertNull($this->Database()->Value('SELECT id FROM user_tokens WHERE token_hash = ?', [$token]));

        $this->assertStringContainsString('Please confirm your email', self::Text($this->Get('/account')));
        $this->assertSame(200, $this->Get("/verify/$token")->status);
        $this->assertNotNull($this->Database()->Value('SELECT email_verified_at FROM users WHERE email = ?', ['jo@example.com']));
        $this->assertSame(410, $this->Get("/verify/$token")->status);
    }

    public function testTheOwnerIsConfirmedAndNothingIsSentWithoutEmail(): void
    {
        $this->assertNotNull($this->Database()->Value('SELECT email_verified_at FROM users WHERE email = ?', ['owner@example.com']));
        $this->Join('quiet@example.com');
        $this->assertSame([], Mailer::$outbox);
        $this->assertSame(503, $this->Post('/forgot', ['email' => 'owner@example.com'])->status);
    }

    public function testChangingYourEmailWaitsForTheNewAddressToConfirm(): void
    {
        $this->MailOn();
        $this->Join('jo@example.com');
        $this->Get('/verify/' . self::LinkIn($this->Last(), '/verify'));
        $this->Post('/account', ['name' => 'Jo Joiner', 'email' => 'jo@new.example', 'bio' => '', 'website' => '', 'current_password' => self::PASSWORD]);
        $this->assertSame('jo@example.com', $this->Database()->Value('SELECT email FROM users WHERE name = ?', ['Jo Joiner']));
        $email = $this->Last();
        $this->assertSame('jo@new.example', $email->getTo()[0]->getAddress());
        $this->Get('/verify/' . self::LinkIn($email, '/verify'));
        $this->assertSame('jo@new.example', $this->Database()->Value('SELECT email FROM users WHERE name = ?', ['Jo Joiner']));
    }

    public function testALostPasswordCanBeResetOnceAndTheFormGivesNothingAway(): void
    {
        $this->MailOn();
        $this->Post('/signout');
        $unknown = self::Text($this->Post('/forgot', ['email' => 'nobody@example.com']));
        $this->assertSame([], Mailer::$outbox);
        $known = self::Text($this->Post('/forgot', ['email' => 'owner@example.com']));
        $this->assertSame(str_replace('nobody@example.com', 'X', $unknown), str_replace('owner@example.com', 'X', $known));
        $token = self::LinkIn($this->Last(), '/reset');
        $this->assertNotSame('', $token);

        $this->assertSame(200, $this->Get("/reset/$token")->status);
        $this->assertSame(303, $this->Post("/reset/$token", ['password' => 'a-brand-new-password', 'password_confirm' => 'a-brand-new-password'])->status);
        $this->assertSame(410, $this->Get("/reset/$token")->status);
        $this->assertSame(303, $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'a-brand-new-password'])->status);
    }

    public function testTheContactFormStoresMessagesThatCanBeAnswered(): void
    {
        $this->MailOn();
        $page = (new PageRepository($this->Database()))->Save(null, ['title' => 'Contact', 'kind' => 'content', 'body' => '<p>Say hello.</p>', 'status' => 'published']);
        (new SettingsRepository($this->Database()))->Save(['contact_page' => (string)$page]);
        $this->Post('/signout');
        $shown = $this->Get('/contact');
        $this->assertSame(200, $shown->status);
        $this->assertStringContainsString('class="xp-contact"', $shown->body);

        $sent = $this->Post('/contact', ['name' => 'Vi <Visitor>', 'email' => 'vi@example.com', 'subject' => 'Hello', 'body' => "A question.\n<script>x</script>"]);
        $this->assertSame(303, $sent->status);
        $id = (int)$this->Database()->Value('SELECT id FROM contact_messages WHERE email = ?', ['vi@example.com']);
        $this->assertGreaterThan(0, $id);
        $notice = $this->Last();
        $this->assertSame('contact@example.test', $notice->getTo()[0]->getAddress());
        $this->assertSame('vi@example.com', $notice->getReplyTo()[0]->getAddress());
        $this->assertStringNotContainsString('<script>', (string)$notice->getHtmlBody());
        $this->assertStringContainsString("https://example.test/site/admin/messages/$id", (string)$notice->getTextBody());

        // A bot that fills the hidden field gets nowhere.
        $this->Post('/contact', ['name' => 'Bot', 'email' => 'bot@example.com', 'subject' => 'Buy', 'body' => 'Spam', 'homepage' => 'http://spam']);
        $this->assertNull($this->Database()->Value('SELECT id FROM contact_messages WHERE email = ?', ['bot@example.com']));

        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->assertStringContainsString('Hello', self::Text($this->Get('/admin/messages')));
        $this->assertSame(200, $this->Get("/admin/messages/$id")->status);
        $this->assertSame(303, $this->Post("/admin/messages/$id/reply", ['body' => 'Thanks for asking.'])->status);
        $answer = $this->Last();
        $this->assertSame('vi@example.com', $answer->getTo()[0]->getAddress());
        $this->assertSame('contact@example.test', $answer->getFrom()[0]->getAddress());
        $this->assertStringContainsString('Thanks for asking.', (string)$answer->getTextBody());
        $this->assertSame('answered', $this->Database()->Value('SELECT status FROM contact_messages WHERE id = ?', [$id]));

        // The contact page travels with exported content, by slug.
        $config = new \Xepress\Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage);
        $this->assertSame('contact', (new \Xepress\Content\ContentExport($this->Database(), $config))->Build()['data']['site']['contact_page']);
    }

    public function testTemplatesEscapeWhatPeopleTypeAndOnlyLinkSafely(): void
    {
        $templates = new Templates(new SettingsRepository($this->Database()));
        $mail = $templates->Render('verify', ['name' => '<img src=x onerror=alert(1)>', 'email' => 'a@b.c', 'link' => 'https://example.test/v/1', 'hours' => '48', 'site' => 'S', 'site_url' => 'https://example.test/'],
            ['subject' => 'Hi {{name}}', 'body' => "Hello <b>{{name}}</b>\n\n[bad](javascript:alert(1))\n\n[Confirm]({{link}})"]);
        $this->assertStringNotContainsString('<img', $mail['html']);
        $this->assertStringNotContainsString('<b>', $mail['html']);
        $this->assertStringNotContainsString('javascript:', $mail['html']);
        $this->assertStringContainsString('href="https://example.test/v/1"', $mail['html']);
        $this->assertStringContainsString('<img src=x', $mail['text']);
        // The button keeps its own readable colour, and every style attribute stays one attribute.
        $this->assertMatchesRegularExpression('#<a style="display:inline-block[^"]*color:\#ffffff[^"]*" href="https://example.test/v/1">Confirm</a>#', $mail['html']);
        $this->assertDoesNotMatchRegularExpression('#style="[^"]*"[^ >/][^>]*>#', $mail['html']);
    }

    public function testTheInstallerCanSetUpEmail(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage) . '/*');
        clearstatcache();
        $this->Boot();
        $response = $this->Post('/install', [
            'title' => 'Mailing Site', 'tagline' => '', 'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'correct-horse-battery', 'password_confirm' => 'correct-horse-battery',
            'url' => 'https://mailing.example/', 'mail_on' => '1', 'host' => 'smtp.hostinger.com', 'port' => '465', 'encryption' => 'ssl',
            'noreply_address' => 'noreply@mailing.example', 'noreply_username' => '', 'noreply_password' => 'pw-1',
            'contact_address' => 'contact@mailing.example', 'contact_username' => 'contact-login', 'contact_password' => 'pw-2',
        ]);
        $this->assertSame(303, $response->status, self::Text($response));
        $config = require "$this->storage/config.php";
        $this->assertSame('https://mailing.example', $config['url']);
        $this->assertSame('smtp', $config['mail']['transport']);
        $mail = new \Xepress\Mail\MailConfig(\Xepress\Mail\MailConfig::Normalise($config['mail']));
        $this->assertSame(['noreply@mailing.example', 'pw-1'], $mail->Login('noreply'));
        $this->assertSame(['contact-login', 'pw-2'], $mail->Login('contact'));
        $this->assertArrayNotHasKey('username', $config['mail']);
    }

    public function testEachMailboxSignsInAsItself(): void
    {
        $mail = fn(array $raw) => new \Xepress\Mail\MailConfig(\Xepress\Mail\MailConfig::Normalise($raw));
        // Settings saved before each mailbox had its own login: the shared login becomes the no-reply one.
        $old = $mail(['transport' => 'smtp', 'username' => 'shared@x.example', 'password' => 'pw', 'noreply' => ['address' => 'noreply@x.example'],
            'contact' => ['address' => 'contact@x.example']]);
        $this->assertSame(['shared@x.example', 'pw'], $old->Login('noreply'));
        $this->assertSame(['shared@x.example', 'pw'], $old->Login('contact'), 'no contact password: through the no-reply login');
        $this->assertFalse($old->OwnLogin('contact'));

        $both = $mail(['noreply' => ['address' => 'noreply@x.example', 'password' => 'a'], 'contact' => ['address' => 'contact@x.example', 'password' => 'b']]);
        $this->assertSame(['noreply@x.example', 'a'], $both->Login('noreply'), 'an empty user name is the address');
        $this->assertSame(['contact@x.example', 'b'], $both->Login('contact'));
        $this->assertSame(['', ''], $mail(['noreply' => ['address' => 'n@x.example']])->Login('noreply'), 'no login at all: no sign-in');

        // A saved password is kept when the field is left empty, but not when the mailbox moves to another login.
        $current = $both->values;
        [$kept] = \Xepress\Mail\MailConfig::Check(['transport' => 'smtp', 'host' => 'smtp.x.example', 'port' => 465] + ['noreply' => ['address' => 'noreply@x.example'], 'contact' => ['address' => 'contact@x.example']], $current);
        $this->assertSame(['a', 'b'], [$kept['noreply']['password'], $kept['contact']['password']]);
        [$moved] = \Xepress\Mail\MailConfig::Check(['transport' => 'smtp', 'host' => 'smtp.x.example', 'port' => 465] + ['noreply' => ['address' => 'other@x.example'], 'contact' => ['address' => '', 'password' => 'c']], $current);
        $this->assertSame(['', ''], [$moved['noreply']['password'], $moved['contact']['password']]);
    }

    public function testOnlyTheOwnerChangesTheMailServerAndNeedsTheirPassword(): void
    {
        $this->session->Set('_confirmed_until', 0);
        $form = ['transport' => 'smtp', 'url' => 'https://mysite.example', 'host' => 'smtp.hostinger.com', 'port' => '465', 'encryption' => 'ssl',
            'noreply_username' => 'noreply@mysite.example', 'noreply_password' => 'mailbox-secret', 'noreply_address' => 'noreply@mysite.example', 'noreply_name' => '',
            'contact_address' => 'contact@mysite.example', 'contact_name' => '', 'contact_username' => ''];
        $this->assertSame(422, $this->Post('/admin/settings/email', $form)->status);
        $this->assertSame(303, $this->Post('/admin/settings/email', $form + ['password' => 'correct-horse-battery'])->status);
        $config = require "$this->storage/config.php";
        $this->assertSame('https://mysite.example', $config['url']);
        $this->assertSame('mailbox-secret', $config['mail']['noreply']['password']);
        // Saving again without typing the password keeps it.
        $this->Boot();
        $this->Post('/admin/settings/email', array_replace($form, ['noreply_password' => '', 'contact_password' => 'contact-secret']));
        $config = require "$this->storage/config.php";
        $this->assertSame('mailbox-secret', $config['mail']['noreply']['password']);
        $this->assertSame(['contact@mysite.example', 'contact-secret'], \Xepress\Mail\MailConfig::Normalise($config['mail']) === [] ? [] : (new \Xepress\Mail\MailConfig(\Xepress\Mail\MailConfig::Normalise($config['mail'])))->Login('contact'));
        $this->assertSame(['noreply@mysite.example', 'mailbox-secret'], (new \Xepress\Mail\MailConfig(\Xepress\Mail\MailConfig::Normalise($config['mail'])))->Login('noreply'));
        $this->Boot();
        // The password never goes back to the browser.
        $page = $this->Get('/admin/settings/email')->body;
        $this->assertStringNotContainsString('mailbox-secret', $page);
        $this->assertStringNotContainsString('contact-secret', $page);

        (new \Xepress\Repository\UserRepository($this->Database()))->Create('Ada Admin', 'ada@example.com', self::PASSWORD, 'admin');
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);
        $this->assertSame(403, $this->Get('/admin/settings/email')->status);
        $this->assertSame(200, $this->Get('/admin/email')->status);
        $this->assertSame(200, $this->Get('/admin/email/reset')->status);
        $preview = $this->Post('/admin/email/preview', ['key' => 'reset', 'subject' => 'Reset {{site}}', 'body' => 'Go: [here]({{link}})']);
        $this->assertSame(200, $preview->status);
        $this->assertStringContainsString('Reset Test Site', rawurldecode($preview->headers['X-Subject']));
    }
}
