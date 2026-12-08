<?php

namespace Xepress\Desktop;

/**
 * The drive vault of xe-agent (acidtumbleweed/xe-agent), for desktop mode: a whole copy of the site (ContentExport's
 * .zip) kept in the encrypted vault on the person's removable drive, and read back through the normal import (Admin →
 * Tools → Import & export). xe-agent opens a window of its own where the person picks the drive and types the vault's
 * password; this app never sees the password or the vault's key, only its own items.
 *
 * xe-agent is another phpxe-desktop app: it advertises its local API in a file only this OS user can read
 * ($XDG_RUNTIME_DIR/phpxe-desktop/services/com.acidtumbleweed.xeagent.json: address + a secret for this run). This is
 * the few lines of phpxe-desktop's LocalApi + xe-agent's client.php that the vault needs, so xepress needs no package
 * for it. The app's own key from xe-agent's hello is kept in storage/xe-agent.key (0600).
 *
 * Errors are DriveVaultException with xe-agent's `type` (pending: the person hasn't allowed the app in xe-agent yet,
 * blocked, rejected, not_confirmed, not_found, no_drive, drive_error, too_large, unavailable).
 */
final class DriveVault
{
    public const AGENT = 'com.acidtumbleweed.xeagent';
    /** The item holding the site (xe-agent keeps each app's items apart). */
    public const ITEM = 'site';
    /** xe-agent's largest item (its Vault::MAX_ITEM). */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * Tests: fn(string $method, string $path, ?array $body, array $headers): array{0: int, 1: mixed} answers instead of
     * xe-agent (the advert isn't read then).
     * @var ?\Closure
     */
    public static ?\Closure $transport = null;

    private string $key;
    private array $hello;

    private function __construct(private readonly string $url, private readonly string $secret, private readonly string $keyFile) {}

    /**
     * Says hello to a running xe-agent (every time: it keeps the app's name current) and returns the connection, or
     * null when xe-agent isn't running. $app = this app's id (PHPXE_APP_ID), $name what the person reads.
     */
    public static function Connect(string $app, string $name, string $keyFile): ?self
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $app))
            return null;
        if (self::$transport !== null)
            $vault = new self('', '', $keyFile);
        else
        {
            $advert = self::Advert();
            if ($advert === null)
                return null;
            $vault = new self($advert['url'], $advert['secret'], $keyFile);
        }
        $vault->key = is_file($keyFile) ? trim((string)file_get_contents($keyFile)) : '';
        $vault->hello = $vault->Call('POST', '/v1/hello', ['app' => $app, 'name' => mb_substr($name, 0, 80),
            'description' => 'Keeps a copy of everything in it in your drive vault.', 'tasks' => []]);
        if (is_string($vault->hello['key'] ?? null) && $vault->hello['key'] !== '')
        {
            $vault->key = $vault->hello['key'];
            @mkdir(dirname($keyFile), 0700, true);
            file_put_contents($keyFile, $vault->key);
            @chmod($keyFile, 0600);
        }
        return $vault;
    }

    /** allowed | pending (the person allows the app in xe-agent's window) | blocked */
    public function Status(): string
    {
        return (string)($this->hello['status'] ?? 'pending');
    }

    /** This app's items in the vaults plugged in: [{drive, drive_name, name, label, saved, bytes, locked}]. */
    public function Items(): array
    {
        $items = $this->Call('POST', '/v1/vault/list', [])['items'] ?? [];
        return array_values(array_filter(is_array($items) ? $items : [], 'is_array'));
    }

    /** Saves $data as $name; waits while the person opens the vault in xe-agent (up to 5 minutes). */
    public function Save(string $name, string $data, string $label): array
    {
        if (strlen($data) > self::MAX_BYTES)
            throw new DriveVaultException('too_large', 'That is ' . self::Size(strlen($data)) . ': the drive vault takes up to ' . self::Size(self::MAX_BYTES) . '. Download the .zip instead and keep it on the drive yourself.');
        return (array)($this->Call('POST', '/v1/vault/save', ['name' => $name, 'data' => base64_encode($data), 'label' => mb_substr($label, 0, 200)])['saved'] ?? []);
    }

    /** Reads $name back (the person opens the vault in xe-agent): {data (bytes), label, saved, bytes, drive…}. */
    public function Load(string $name): array
    {
        $r = $this->Call('POST', '/v1/vault/load', ['name' => $name]);
        $data = base64_decode((string)($r['data'] ?? ''), true);
        if ($data === false)
            throw new DriveVaultException('unavailable', 'xe-agent sent back something that isn\'t base64.');
        return ['data' => $data] + $r;
    }

    /** xe-agent's time (ISO, UTC) as this computer's local time, "2026-12-08 10:21". */
    public static function When(string $iso): string
    {
        $t = strtotime($iso);
        return $t === false ? $iso : date('Y-m-d H:i', $t);
    }

    public static function Size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
    }

    /** A message for the person, by xe-agent's error type. */
    public static function Explain(DriveVaultException $e): string
    {
        return match ($e->type) {
            'pending' => 'xe-agent hasn\'t been told this app may use the drive vault yet: open xe-agent, allow it under Apps, and try again.',
            'blocked' => 'This app is blocked in xe-agent: allow it there under Apps to use the drive vault.',
            'rejected' => 'You said no in xe-agent\'s window: nothing was changed.',
            'not_confirmed' => 'Nobody opened the vault in xe-agent\'s window in time: nothing was changed. Try again and type the vault\'s password there.',
            'not_found' => 'There\'s no copy of this app on the drives plugged in.',
            'no_drive' => 'No removable drive with a vault is plugged in. Plug in the drive and try again.',
            default => $e->getMessage(),
        };
    }

    private function Call(string $method, string $path, ?array $body): array
    {
        $headers = ['Accept: application/json'] + ($this->key !== '' ? [1 => "X-Xe-Agent-Key: $this->key"] : []);
        if (self::$transport !== null)
            [$status, $data] = (self::$transport)($method, $path, $body, $headers);
        else
        {
            $headers[] = "X-Phpxe-Secret: $this->secret";
            $content = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($body !== null)
                $headers[] = 'Content-Type: application/json';
            $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content,
                'timeout' => 1800, 'ignore_errors' => true, 'follow_location' => 0, 'proxy' => '']]);
            $text = @file_get_contents($this->url . $path, false, $context);
            if ($text === false)
                throw new DriveVaultException('unavailable', 'xe-agent didn\'t answer (is it still running?).');
            $status = 0;
            foreach ($http_response_header ?? [] as $h)
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m))
                    $status = (int)$m[1];
            $data = json_decode($text, true);
        }
        if (!is_array($data))
            throw new DriveVaultException('unavailable', 'xe-agent gave an answer that isn\'t JSON.');
        if ($status >= 400)
        {
            $err = is_array($data['error'] ?? null) ? $data['error'] : [];
            throw new DriveVaultException((string)($err['type'] ?? 'unavailable'), (string)($err['message'] ?? "xe-agent answered $status."));
        }
        return $data;
    }

    /** The running xe-agent's address and secret (phpxe-desktop's LocalApi rules), else null. */
    private static function Advert(): ?array
    {
        $uid = function_exists('posix_getuid') ? posix_getuid() : (int)@fileowner(getenv('HOME') ?: '/');
        $runtime = (string)getenv('XDG_RUNTIME_DIR');
        $file = ($runtime !== '' ? "$runtime/phpxe-desktop" : sys_get_temp_dir() . "/phpxe-desktop-$uid") . '/services/' . self::AGENT . '.json';
        if (!is_file($file) || @fileowner($file) !== $uid)
            return null;
        $j = json_decode((string)@file_get_contents($file), true);
        if (!is_array($j) || !is_string($j['url'] ?? null) || !is_string($j['secret'] ?? null) || $j['secret'] === ''
            || !preg_match('#^http://127\.0\.0\.1:\d+$#', $j['url']) || !in_array('/v1/', (array)($j['paths'] ?? []), true))
            return null;
        $pid = (int)($j['pid'] ?? 0);
        if ($pid <= 0 || (is_dir('/proc') && !is_dir("/proc/$pid")))
            return null;
        return ['url' => $j['url'], 'secret' => $j['secret']];
    }
}
