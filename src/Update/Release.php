<?php

namespace Xepress\Update;

/**
 * Signing and checking release packages. A release is `xepress-<version>.zip` plus `xepress-<version>.zip.sig`, a small
 * JSON file: {"version", "sha256" (of the zip), "key" (the public key), "signature" (Ed25519 over Message())}. The
 * version is inside what's signed, so an old release can't be passed off as a new one.
 */
final class Release
{
    public const VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/';

    public static function Message(string $version, string $sha256): string
    {
        return "xepress release\n$version\n$sha256\n";
    }

    /** A new key pair: [secret (base64), public (base64)]. */
    public static function KeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        return [base64_encode(sodium_crypto_sign_secretkey($pair)), base64_encode(sodium_crypto_sign_publickey($pair))];
    }

    /** The .sig file for $zipFile. */
    public static function Sign(string $zipFile, string $version, #[\SensitiveParameter] string $secretKey): string
    {
        $secret = base64_decode($secretKey, true);
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)
            throw new \RuntimeException('That isn\'t a release signing key.');
        $sha256 = hash_file('sha256', $zipFile);
        return json_encode([
            'version' => $version,
            'sha256' => $sha256,
            'key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)),
            'signature' => base64_encode(sodium_crypto_sign_detached(self::Message($version, $sha256), $secret)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** Null when $zipFile is release $version signed by one of $keys, else what's wrong. */
    public static function Verify(string $zipFile, string $sigJson, string $version, array $keys): ?string
    {
        if (!function_exists('sodium_crypto_sign_verify_detached'))
            return 'This PHP has no sodium extension, so the release can\'t be checked.';
        if ($keys === [])
            return 'This copy of xepress has no release key, so it can\'t check a release.';
        $sig = json_decode($sigJson, true);
        if (!is_array($sig) || !is_string($sig['signature'] ?? null) || !is_string($sig['key'] ?? null))
            return 'The release\'s signature file is unreadable.';
        if (($sig['version'] ?? null) !== $version)
            return 'The signature is for another version.';
        if (!in_array($sig['key'], $keys, true))
            return 'The release is signed with a key this site doesn\'t trust.';
        $sha256 = hash_file('sha256', $zipFile);
        if (!hash_equals((string)($sig['sha256'] ?? ''), $sha256))
            return 'The download doesn\'t match its signature (damaged or changed).';
        $signature = base64_decode($sig['signature'], true);
        $key = base64_decode($sig['key'], true);
        if ($signature === false || $key === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
            return 'The release\'s signature file is unreadable.';
        return sodium_crypto_sign_verify_detached($signature, self::Message($version, $sha256), $key) ? null : 'The signature is wrong.';
    }
}
