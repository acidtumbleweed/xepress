<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Mail\MailConfig;
use Xepress\Mail\Mailer;
use Xepress\Mail\Templates;
use Xepress\Repository\AdminLog;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Settings → Email (the owner: the mail server, the two sender addresses and the site's address for links, written to
 * storage/config.php, never the database) and Email designs (admins: the shared look and each email's words).
 */
final class EmailController
{
    public function __construct(
        private readonly Config $config,
        private readonly Mailer $mailer,
        private readonly Templates $templates,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    // region The server (owner)

    public function Server(Request $request, array $errors = [], ?array $form = null, int $status = 200): Response
    {
        $values = $form ?? MailConfig::From($this->config)->values;
        $origin = $form['url'] ?? (MailConfig::Origin($this->config) ?: $request->Origin());
        $flat = ['url' => $origin, 'host' => $values['host'], 'port' => (string)$values['port'], 'username' => $values['username'],
            'noreply_address' => $values['noreply']['address'], 'noreply_name' => $values['noreply']['name'],
            'contact_address' => $values['contact']['address'], 'contact_name' => $values['contact']['name'], 'contact_username' => $values['contact']['username']];
        return $this->view->Render('admin/email-server', [
            'form' => $flat,
            'transports' => array_map(fn(string $k, string $l) => ['value' => $k, 'text' => $l, 'checked' => $k === $values['transport']],
                ['smtp', 'off', 'log'], ['Send through a mail server (SMTP)', 'Off: send nothing', 'Write emails to storage/mail/ (for trying things out)']),
            'hasPassword' => (MailConfig::From($this->config)->values['password'] ?? '') !== '',
            'hasContactPassword' => (MailConfig::From($this->config)->values['contact']['password'] ?? '') !== '',
            'encryptions' => array_map(fn(string $k, string $l) => ['value' => $k, 'text' => $l, 'selected' => $k === $values['encryption']], array_keys(MailConfig::ENCRYPTIONS), MailConfig::ENCRYPTIONS),
            'errors' => $errors,
            'confirmed' => $this->auth->Confirmed(),
            'enabled' => $this->mailer->Enabled(),
            'action' => $request->Url('/admin/settings/email'),
            'testAction' => $request->Url('/admin/settings/email/test'),
            'templatesUrl' => $request->Url('/admin/email'),
            'log' => array_map(fn(array $r) => [
                'when' => Clock::Human($r['created_at']) . ' ' . substr($r['created_at'], 11, 5), 'to' => $r['recipient'], 'subject' => $r['subject'],
                'what' => Templates::ALL[$r['template']]['label'] ?? ($r['template'] === 'test' ? 'Test' : $r['template']), 'ok' => (bool)$r['ok'], 'error' => (string)$r['error'],
            ], $this->mailer->Recent(15)),
            'tabs' => self::Tabs($request, $this->auth),
            'tabCurrent' => $request->Url('/admin/settings/email'),
        ], $status);
    }

    /**
     * Saves the server settings into storage/config.php. Needs the owner's password (typed here, or in the last
     * few minutes): this decides where the site's emails and their links go.
     */
    public function SaveServer(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $form = [
            'transport' => $request->Input('transport'), 'host' => $request->Input('host'), 'port' => $request->Input('port'),
            'encryption' => $request->Input('encryption'), 'username' => $request->Input('username'),
            'password' => (string)($request->post['smtp_password'] ?? ''),
            'noreply' => ['address' => $request->Input('noreply_address'), 'name' => $request->Input('noreply_name')],
            'contact' => ['address' => $request->Input('contact_address'), 'name' => $request->Input('contact_name'),
                'username' => $request->Input('contact_username'), 'password' => (string)($request->post['contact_password'] ?? '')],
        ];
        $current = MailConfig::From($this->config)->values;
        [$values, $errors] = MailConfig::Check($form, $current);
        $origin = MailConfig::CleanOrigin($request->Input('url'));
        if ($origin === '')
            $errors[] = 'Enter the site\'s address, like https://example.com: links in emails start with it.';
        $confirm = (string)($request->post['password'] ?? '');
        if (!$this->auth->Confirmed() && !($confirm !== '' && $this->auth->Confirm($confirm)))
            $errors[] = 'Enter your password to change how the site sends email.';
        if ($errors !== [])
            return $this->Server($request, $errors, ['url' => $request->Input('url')] + array_replace_recursive($values, ['password' => '', 'contact' => ['password' => '']]), 422);

        $this->config->Write(array_replace($this->config->installation ?? [], ['mail' => $values, 'url' => $origin]));
        $me = $this->auth->User();
        $this->log->Add('mail.settings', 'email', 'Email: ' . ($values['transport'] === 'off' ? 'off' : "{$values['transport']}"
            . ($values['transport'] === 'smtp' ? " via {$values['host']}:{$values['port']}" : '') . ", from {$values['noreply']['address']}") . ", links to $origin.", $me['id'], $request->ip);
        $this->session->Flash('success', $values['transport'] === 'off' ? 'Saved. The site won\'t send email.' : 'Saved. Send yourself a test to check it works.');
        return Response::Redirect($request->Url('/admin/settings/email'));
    }

    public function Test(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $to = strtolower(trim($request->Input('to')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL))
            $this->session->Flash('danger', 'Enter the address to send the test to.');
        elseif (!$this->mailer->Enabled())
            $this->session->Flash('danger', 'Email is off: save the settings first.');
        elseif ($this->mailer->SendTest($to))
            $this->session->Flash('success', "Sent a test to $to. If it doesn't arrive in a minute or two, check the spam folder.");
        else
            $this->session->Flash('danger', 'The mail server didn\'t take it: ' . ($this->mailer->Recent(1)[0]['error'] ?? 'no reason given') . '.');
        return Response::Redirect($request->Url('/admin/settings/email'));
    }

    // endregion

    // region Designs (admins)

    public function Designs(Request $request, array $errors = []): Response
    {
        $design = $this->templates->Design();
        return $this->view->Render('admin/email-designs', [
            'design' => $design,
            'fonts' => array_map(fn(string $k, array $f) => ['value' => $k, 'text' => $f[0], 'selected' => $k === $design['font']], array_keys(Templates::FONTS), Templates::FONTS),
            'emails' => array_map(fn(string $key, array $t) => [
                'label' => $t['label'], 'about' => $t['about'], 'from' => $t['from'] === 'contact' ? 'contact address' : 'no-reply address',
                'customised' => $this->templates->Template($key)['customised'], 'url' => $request->Url("/admin/email/$key"),
            ], array_keys(Templates::ALL), Templates::ALL),
            'errors' => $errors,
            'action' => $request->Url('/admin/email/design'),
            'previewUrl' => $request->Url('/admin/email/preview'),
            'serverUrl' => $this->auth->Can('mail.server') ? $request->Url('/admin/settings/email') : null,
            'enabled' => $this->mailer->Enabled(),
            'previewKey' => 'verify',
            'tabs' => self::Tabs($request, $this->auth),
            'tabCurrent' => $request->Url('/admin/email'),
        ]);
    }

    public function SaveDesign(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $this->templates->SaveDesign($this->DesignForm($request));
        $this->session->Flash('success', 'Saved the design. Every email uses it.');
        return Response::Redirect($request->Url('/admin/email'));
    }

    public function Edit(Request $request, string $key, array $errors = [], ?array $form = null): Response
    {
        if (!isset(Templates::ALL[$key]))
            return Response::Redirect($request->Url('/admin/email'));
        $info = Templates::ALL[$key];
        $form ??= $this->templates->Template($key);
        $placeholders = [['name' => 'site', 'about' => 'the site\'s title'], ['name' => 'site_url', 'about' => 'the site\'s address']];
        foreach ($info['placeholders'] as $name => $about)
            $placeholders[] = ['name' => $name, 'about' => $about];
        return $this->view->Render('admin/email-template', [
            'key' => $key, 'info' => $info, 'form' => $form, 'errors' => $errors,
            'placeholders' => array_map(fn(array $p) => ['code' => '{{' . $p['name'] . '}}', 'about' => $p['about']], $placeholders),
            'from' => $info['from'] === 'contact' ? 'the contact address (people can reply)' : 'the no-reply address',
            'action' => $request->Url("/admin/email/$key"),
            'resetAction' => $request->Url("/admin/email/$key/reset"),
            'testAction' => $request->Url("/admin/email/$key/test"),
            'previewUrl' => $request->Url('/admin/email/preview'),
            'backUrl' => $request->Url('/admin/email'),
            'enabled' => $this->mailer->Enabled(),
        ], $errors === [] ? 200 : 422);
    }

    public function Save(Request $request, string $key): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        if (!isset(Templates::ALL[$key]))
            return Response::Redirect($request->Url('/admin/email'));
        $form = ['subject' => $request->Input('subject'), 'body' => (string)($request->post['body'] ?? '')];
        $errors = [];
        if (trim($form['subject']) === '')
            $errors[] = 'Give the email a subject.';
        if (trim($form['body']) === '')
            $errors[] = 'Write the email.';
        if ($errors !== [])
            return $this->Edit($request, $key, $errors, $form + ['customised' => true]);
        $this->templates->SaveTemplate($key, $form['subject'], $form['body']);
        $this->session->Flash('success', 'Saved “' . Templates::ALL[$key]['label'] . '”.');
        return Response::Redirect($request->Url("/admin/email/$key"));
    }

    public function Reset(Request $request, string $key): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        if (isset(Templates::ALL[$key]))
        {
            $this->templates->ResetTemplate($key);
            $this->session->Flash('success', 'Back to xepress\'s own words.');
        }
        return Response::Redirect($request->Url("/admin/email/$key"));
    }

    /**
     * The email as it will look, with sample values (POST: the draft being edited, and the design form's values):
     * a whole HTML document, shown in a sandboxed frame.
     */
    public function Preview(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Reload the page.', 419);
        $key = $request->Input('key');
        if (!isset(Templates::ALL[$key]))
            $key = 'verify';
        $template = isset($request->post['subject'], $request->post['body']) ? ['subject' => $request->Input('subject'), 'body' => (string)$request->post['body']] : null;
        $design = isset($request->post['accent']) ? Templates::CleanDesign($this->DesignForm($request)) : null;
        $mail = $this->templates->Render($key, Templates::Samples($key, $this->settings->Get('title'), $this->SiteUrl($request)), $template, $design);
        $html = '<!-- Subject: ' . htmlspecialchars($mail['subject'], ENT_QUOTES) . " -->\n" . $mail['html'];
        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; img-src https: http: data:; style-src 'unsafe-inline'",
            'X-Subject' => rawurlencode($mail['subject']),
        ]);
    }

    /** Sends the email (with sample values, as saved) to an address typed on the page. */
    public function TestTemplate(Request $request, string $key): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $to = strtolower(trim($request->Input('to')));
        if (!isset(Templates::ALL[$key]))
            return Response::Redirect($request->Url('/admin/email'));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL))
            $this->session->Flash('danger', 'Enter the address to send the test to.');
        elseif (!$this->mailer->Enabled())
            $this->session->Flash('danger', 'The site can\'t send email yet: Settings → Email.');
        else
        {
            $ok = $this->mailer->Send($key, [$to, ''], Templates::Samples($key, $this->settings->Get('title'), $this->SiteUrl($request)));
            $this->session->Flash($ok ? 'success' : 'danger', $ok ? "Sent a sample to $to." : 'The mail server didn\'t take it: ' . ($this->mailer->Recent(1)[0]['error'] ?? 'no reason given') . '.');
        }
        return Response::Redirect($request->Url("/admin/email/$key"));
    }

    // endregion

    /** The site's address for samples: the configured one, or (only to show the owner a preview) this request's. */
    private function SiteUrl(Request $request): string
    {
        return MailConfig::Origin($this->config) !== '' ? $this->mailer->Link('/') : $request->Origin() . $request->base . '/';
    }

    private function DesignForm(Request $request): array
    {
        return [
            'accent' => $request->Input('accent'), 'background' => $request->Input('background'), 'panel' => $request->Input('panel'),
            'text' => $request->Input('text'), 'logo' => $request->Input('logo'), 'font' => $request->Input('font'),
            'rounded' => $request->Input('rounded') === '1' ? '1' : '0', 'footer' => (string)($request->post['footer'] ?? ''),
        ];
    }

    /** The tabs over the settings screens: Site, and Email for whoever may change the mail server. */
    public static function Tabs(Request $request, Auth $auth): array
    {
        $tabs = [['text' => 'Site', 'url' => $request->Url('/admin/settings')]];
        if ($auth->Can('mail.server'))
            $tabs[] = ['text' => 'Email', 'url' => $request->Url('/admin/settings/email')];
        if ($auth->Can('mail.templates'))
            $tabs[] = ['text' => 'Email designs', 'url' => $request->Url('/admin/email')];
        return $tabs;
    }

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }
}
