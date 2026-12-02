<?php

namespace Xepress\Security;

use Xepress\Http\Request;

/**
 * One token per session, sent with every form (<csrf-field />) and checked on every POST.
 */
final class Csrf
{
    public function __construct(private readonly Session $session) {}

    public function Token(): string
    {
        $token = $this->session->Get('_csrf');
        if (!is_string($token))
            $this->session->Set('_csrf', $token = bin2hex(random_bytes(32)));
        return $token;
    }

    public function Valid(Request $request): bool
    {
        $sent = $request->post['_token'] ?? '';
        return is_string($sent) && $sent !== '' && hash_equals($this->Token(), $sent);
    }
}
