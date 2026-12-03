<?php

namespace Xepress\Security;

use Xepress\Http\Request;

/**
 * One token per session and site, sent with every form (<csrf-field />) and checked on every POST. Sub-sites share the
 * session with the main site but each has its own token ($site), so a page on one site can't post to another.
 */
final class Csrf
{
    public function __construct(private readonly Session $session, private readonly string $site = '') {}

    public function Token(): string
    {
        $key = $this->site === '' ? '_csrf' : "_csrf.$this->site";
        $token = $this->session->Get($key);
        if (!is_string($token))
            $this->session->Set($key, $token = bin2hex(random_bytes(32)));
        return $token;
    }

    public function Valid(Request $request): bool
    {
        $sent = $request->post['_token'] ?? '';
        return is_string($sent) && $sent !== '' && hash_equals($this->Token(), $sent);
    }
}
