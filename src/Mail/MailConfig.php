<?php

namespace Xepress\Mail;

use Xepress\Config;

/**
 * How the site sends email: storage/config.php 'mail' (written by the installer or Admin → Settings → Email; the
 * password never goes back to a browser). Two addresses send:
 *
 *   noreply: links and notices nobody should answer (confirm your email, reset your password);
 *   contact: answers to contact-form messages, which people can reply to.
 *
 * transport: smtp (a mail server, e.g. smtp.hostinger.com:465 with SSL) | log (write each email as a .eml file in
 * storage/mail/, for trying things locally) | off (send nothing: no confirmation links, no password resets).
 */
final class MailConfig
{
    public const TRANSPORTS = ['off', 'smtp', 'log'];
    public const ENCRYPTIONS = ['ssl' => 'SSL/TLS (usually port 465)', 'tls' => 'STARTTLS (usually port 587)', 'none' => 'None (not recommended)'];

    public const DEFAULTS = [
        'transport' => 'off',
        'host' => '',
        'port' => 465,
        'encryption' => 'ssl',
        'username' => '',
        'password' => '',
        'noreply' => ['address' => '', 'name' => ''],
        // The contact mailbox's own login, for hosts that only let a mailbox send as itself (Hostinger does). Empty:
        // it sends through the main login.
        'contact' => ['address' => '', 'name' => '', 'username' => '', 'password' => ''],
    ];

    public function __construct(public readonly array $values) {}

    /** The site's address for links in emails: storage/config.php 'url' (scheme and host, e.g. https://example.com). */
    public static function Origin(Config $config): string
    {
        return self::CleanOrigin((string)($config->installation['url'] ?? ''));
    }

    /** "https://example.com" from what was typed ('' if it isn't an http(s) address with a host). */
    public static function CleanOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || !preg_match('/^[a-z0-9.-]+$/i', $parts['host'] ?? ''))
            return '';
        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }

    public static function From(Config $config): self
    {
        return new self(self::Normalise($config->installation['mail'] ?? []));
    }

    /** Fills in defaults and drops anything unknown. */
    public static function Normalise(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = self::DEFAULTS;
        $out['transport'] = in_array($raw['transport'] ?? '', self::TRANSPORTS, true) ? $raw['transport'] : 'off';
        $out['host'] = trim((string)($raw['host'] ?? ''));
        $out['port'] = (int)($raw['port'] ?? 465) ?: 465;
        $out['encryption'] = isset(self::ENCRYPTIONS[$raw['encryption'] ?? '']) ? $raw['encryption'] : 'ssl';
        $out['username'] = (string)($raw['username'] ?? '');
        $out['password'] = (string)($raw['password'] ?? '');
        foreach (['noreply', 'contact'] as $who)
            $out[$who] = ['address' => strtolower(trim((string)($raw[$who]['address'] ?? ''))), 'name' => trim((string)($raw[$who]['name'] ?? ''))];
        $out['contact']['username'] = trim((string)($raw['contact']['username'] ?? ''));
        $out['contact']['password'] = (string)($raw['contact']['password'] ?? '');
        return $out;
    }

    /** True when the site can send email at all. */
    public function Enabled(): bool
    {
        return $this->values['transport'] !== 'off' && $this->values['noreply']['address'] !== '';
    }

    /** The sender for $who (noreply | contact): the contact address falls back to noreply. */
    public function Sender(string $who): array
    {
        $sender = $this->values[$who] ?? $this->values['noreply'];
        return $sender['address'] !== '' ? $sender : $this->values['noreply'];
    }

    /** [user name, password] to sign in to the server with when sending as $who. */
    public function Login(string $who): array
    {
        $c = $this->values['contact'];
        return $who === 'contact' && $c['username'] !== '' && $c['address'] !== ''
            ? [$c['username'], $c['password']]
            : [$this->values['username'], $this->values['password']];
    }

    /** Where contact-form messages are announced: the contact address (or noreply's, if there's no contact one). */
    public function Inbox(): string
    {
        return $this->Sender('contact')['address'];
    }

    /**
     * Checks a form's values; returns [values, errors]. An empty password keeps $current's (the form never shows it).
     *
     * @return array{0: array, 1: string[]}
     */
    public static function Check(array $form, array $current): array
    {
        $values = self::Normalise($form + ['password' => '']);
        if ($values['password'] === '')
            $values['password'] = $current['password'] ?? '';
        if ($values['contact']['username'] === '')
            $values['contact']['password'] = '';
        elseif ($values['contact']['password'] === '')
            $values['contact']['password'] = $current['contact']['password'] ?? '';
        $errors = [];
        if ($values['transport'] === 'off')
            return [$values, []];
        if (!filter_var($values['noreply']['address'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'Enter the no-reply address the site sends from.';
        if ($values['contact']['address'] !== '' && !filter_var($values['contact']['address'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'The contact address isn\'t a valid email address.';
        foreach (['noreply', 'contact'] as $who)
            if (preg_match('/[\r\n<>"]/', $values[$who]['name']) || mb_strlen($values[$who]['name']) > 100)
                $errors[] = 'Sender names are plain text, up to 100 characters.';
        if ($values['transport'] === 'smtp')
        {
            if (!preg_match('/^[a-z0-9.-]{1,253}$/i', $values['host']))
                $errors[] = 'Enter the mail server\'s name (for Hostinger: smtp.hostinger.com).';
            if ($values['port'] < 1 || $values['port'] > 65535)
                $errors[] = 'The port is a number from 1 to 65535.';
        }
        return [$values, array_values(array_unique($errors))];
    }
}
