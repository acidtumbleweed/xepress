<?php

namespace Xepress\Mail;

use Xepress\Config;

/**
 * How the site sends email: storage/config.php 'mail' (written by the installer or Admin → Settings → Email; the
 * passwords never go back to a browser). Two mailboxes send, each with its own address, sender name and login (user
 * name + password), since hosts like Hostinger only let a mailbox send as itself:
 *
 *   noreply: links and notices nobody should answer (confirm your email, reset your password);
 *   contact: answers to contact-form messages, which people can reply to.
 *
 * An empty user name means the mailbox's address. A contact mailbox without its own password sends through the
 * no-reply login; without its own address, as the no-reply address.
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
        'noreply' => ['address' => '', 'name' => '', 'username' => '', 'password' => ''],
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

    /** A sub-site sends through the main site's mail server until it's given its own (its Settings → Email). */
    public static function From(Config $config): self
    {
        return new self(self::Normalise($config->installation['mail'] ?? $config->Main()->installation['mail'] ?? []));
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
        foreach (['noreply', 'contact'] as $who)
            $out[$who] = [
                'address' => strtolower(trim((string)($raw[$who]['address'] ?? ''))),
                'name' => trim((string)($raw[$who]['name'] ?? '')),
                'username' => trim((string)($raw[$who]['username'] ?? '')),
                'password' => (string)($raw[$who]['password'] ?? ''),
            ];
        // Before each mailbox had its own login, one shared login (top-level username/password) sent as no-reply.
        if ($out['noreply']['username'] === '' && $out['noreply']['password'] === '' && (($raw['username'] ?? '') !== '' || ($raw['password'] ?? '') !== ''))
        {
            $out['noreply']['username'] = trim((string)($raw['username'] ?? ''));
            $out['noreply']['password'] = (string)($raw['password'] ?? '');
        }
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

    /** [user name, password] to sign in to the server with when sending as $who ('' user name: no sign-in). */
    public function Login(string $who): array
    {
        $c = $this->values['contact'];
        $mailbox = $who === 'contact' && $c['address'] !== '' && $c['password'] !== '' ? $c : $this->values['noreply'];
        if ($mailbox['password'] === '' && $mailbox['username'] === '')
            return ['', ''];
        return [$mailbox['username'] !== '' ? $mailbox['username'] : $mailbox['address'], $mailbox['password']];
    }

    /** True when $who signs in with its own login (not the no-reply one). */
    public function OwnLogin(string $who): bool
    {
        return $who === 'noreply' || ($this->values['contact']['address'] !== '' && $this->values['contact']['password'] !== '');
    }

    /** The name a mailbox signs in with: its user name, else its address. */
    private static function LoginName(array $mailbox): string
    {
        return strtolower($mailbox['username'] !== '' ? $mailbox['username'] : $mailbox['address']);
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
        $values = self::Normalise($form);
        $current = self::Normalise($current);
        // An empty password keeps the saved one, unless the mailbox moved to another login.
        foreach (['noreply', 'contact'] as $who)
            if ($values[$who]['password'] === '' && self::LoginName($values[$who]) === self::LoginName($current[$who]))
                $values[$who]['password'] = $current[$who]['password'];
        if ($values['contact']['address'] === '')
            $values['contact']['username'] = $values['contact']['password'] = '';
        $errors = [];
        if ($values['transport'] === 'off')
            return [$values, []];
        if (!filter_var($values['noreply']['address'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'Enter the no-reply address the site sends from.';
        if ($values['contact']['address'] !== '' && !filter_var($values['contact']['address'], FILTER_VALIDATE_EMAIL))
            $errors[] = 'The contact address isn\'t a valid email address.';
        foreach (['noreply', 'contact'] as $who)
        {
            if (preg_match('/[\r\n<>"]/', $values[$who]['name']) || mb_strlen($values[$who]['name']) > 100)
                $errors[] = 'Sender names are plain text, up to 100 characters.';
            if (preg_match('/[\r\n\0]/', $values[$who]['username'] . $values[$who]['password']) || mb_strlen($values[$who]['username']) > 254)
                $errors[] = 'User names and passwords are one line each.';
        }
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
