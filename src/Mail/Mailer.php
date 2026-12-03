<?php

namespace Xepress\Mail;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Repository\SettingsRepository;

/**
 * Sends the site's emails (Templates) through the server in MailConfig, and records each attempt in mail_log.
 * Sending never throws: Send() says whether the server took the email, and the log says why not.
 */
final class Mailer
{
    /** Tests set this to an array: emails are collected here instead of sent. */
    public static ?array $outbox = null;

    private const KEEP_DAYS = 90;

    public function __construct(
        private readonly MailConfig $config,
        private readonly Templates $templates,
        private readonly SettingsRepository $settings,
        private readonly Database $db,
        private readonly string $storage,
        private readonly string $origin,
        private readonly string $base,
    ) {}

    /**
     * A full link to a route of the site, for an email: the configured address (storage/config.php 'url', set by the
     * installer and in Admin → Settings → Email), never the Host header of a request, which a visitor controls.
     */
    public function Link(string $route): string
    {
        return rtrim($this->origin, '/') . $this->base . ($route === '/' ? '/' : $route);
    }

    public function Enabled(): bool
    {
        return $this->config->Enabled() && $this->origin !== '';
    }

    public function Config(): MailConfig
    {
        return $this->config;
    }

    /**
     * Sends template $key to $to ([address, name]) with these placeholder values. $replyTo: where answers go
     * ([address, name]; the contact template's own address otherwise). Returns whether the server accepted it.
     */
    public function Send(string $key, array $to, array $values, ?array $replyTo = null, ?array $template = null): bool
    {
        if (!$this->Enabled())
            return false;
        $values += ['site' => $this->settings->Get('title'), 'site_url' => $this->Link('/')];
        $mail = $this->templates->Render($key, $values, $template);
        $who = Templates::ALL[$key]['from'] ?? 'noreply';
        return $this->Deliver($key, $to, $who, $mail, $replyTo);
    }

    /** A plain test email from the no-reply address: checks the server settings. */
    public function SendTest(string $to): bool
    {
        $site = $this->settings->Get('title');
        $body = "This is a test email from $site ({$this->Link('/')}).\n\nIf you're reading it, the site can send email.";
        $mail = ['subject' => "Test email from $site", 'text' => $body, 'html' => '<p>' . nl2br(htmlspecialchars($body, ENT_QUOTES), false) . '</p>'];
        return $this->Deliver('test', [$to, ''], 'noreply', $mail, null);
    }

    /** @return array{0: bool, 1: ?string} whether it went, and why not */
    private function Transmit(Email $email, string $who): array
    {
        if (self::$outbox !== null)
        {
            self::$outbox[] = $email;
            return [true, null];
        }
        $v = $this->config->values;
        try
        {
            if ($v['transport'] === 'log')
            {
                $dir = "$this->storage/mail";
                if (!is_dir($dir))
                    @mkdir($dir, 0775, true);
                file_put_contents("$dir/" . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $email->toString());
                return [true, null];
            }
            $transport = new EsmtpTransport($v['host'], $v['port'], $v['encryption'] === 'ssl');
            if ($v['encryption'] === 'tls')
                $transport->setRequireTls(true);
            elseif ($v['encryption'] === 'none')
                $transport->setAutoTls(false);
            [$username, $password] = $this->config->Login($who);
            if ($username !== '')
                $transport->setUsername($username)->setPassword($password);
            $stream = $transport->getStream();
            if ($stream instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream)
                $stream->setTimeout(15);
            $transport->send($email);
            $transport->stop();
            return [true, null];
        }
        catch (\Throwable $e)
        {
            // The server's words, without anything that could hold the password.
            $message = preg_replace('/\s+/', ' ', $e->getMessage());
            foreach ([$v['noreply']['password'], $v['contact']['password']] as $secret)
                if ($secret !== '')
                    $message = str_replace($secret, '***', $message);
            return [false, mb_substr($message, 0, 500)];
        }
    }

    private function Deliver(string $key, array $to, string $who, array $mail, ?array $replyTo): bool
    {
        $from = $this->config->Sender($who);
        if ($from['address'] !== $this->config->values[$who]['address'])
            $who = 'noreply';   // no contact address: it all goes as noreply
        $address = strtolower(trim((string)$to[0]));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL))
        {
            $this->Log($key, $address, $mail['subject'], false, 'Not a valid email address.');
            return false;
        }
        $email = (new Email())
            ->from(new Address($from['address'], self::Name($from['name'] ?: $this->settings->Get('title'))))
            ->to(new Address($address, self::Name((string)($to[1] ?? ''))))
            ->subject($mail['subject'])
            ->text($mail['text'])
            ->html($mail['html']);
        if ($replyTo !== null && filter_var($replyTo[0], FILTER_VALIDATE_EMAIL))
            $email->replyTo(new Address($replyTo[0], self::Name((string)($replyTo[1] ?? ''))));
        // Automatic emails say so, so mail servers don't answer them with out-of-office replies.
        if ($key !== 'contact_reply')
            $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        [$ok, $error] = $this->Transmit($email, $who);
        $this->Log($key, $address, $mail['subject'], $ok, $error);
        if (!$ok)
            error_log("xepress: couldn't send the \"$key\" email: $error");
        return $ok;
    }

    /** Recent attempts, newest first (Admin → Settings → Email). */
    public function Recent(int $limit = 20): array
    {
        return $this->db->All('SELECT * FROM mail_log ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    private function Log(string $key, string $to, string $subject, bool $ok, ?string $error): void
    {
        $this->db->Insert('INSERT INTO mail_log (template, recipient, subject, ok, error, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$key, mb_substr($to, 0, 190), mb_substr($subject, 0, 255), $ok ? 1 : 0, $error, Clock::Now()]);
        if (random_int(1, 50) === 1)
            $this->db->Run('DELETE FROM mail_log WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
    }

    private static function Name(string $name): string
    {
        return trim((string)preg_replace('/[\r\n<>"]+/', ' ', $name));
    }
}
