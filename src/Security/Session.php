<?php

namespace Xepress\Security;

/**
 * Session storage. NativeSession uses PHP sessions; ArraySession keeps everything in memory (tests, CLI).
 */
abstract class Session
{
    abstract public function Get(string $key, mixed $default = null): mixed;

    abstract public function Set(string $key, mixed $value): void;

    abstract public function Remove(string $key): void;

    /** New session id (after logging in), keeping the data. */
    abstract public function Regenerate(): void;

    abstract public function Destroy(): void;

    /**
     * Runs $wait without holding the session (a long wait for another program: the person's other windows go on
     * working meanwhile), then carries on with it, reading what they changed. Nothing may be Set inside $wait.
     */
    public function Released(callable $wait): mixed
    {
        return $wait();
    }

    /** A message shown once on the next page: Flash('success', 'Saved.'). */
    public function Flash(string $type, string $text): void
    {
        $this->Set('_flash', ['type' => $type, 'text' => $text]);
    }

    /** @return array{type: string, text: string}|null */
    public function TakeFlash(): ?array
    {
        $flash = $this->Get('_flash');
        $this->Remove('_flash');
        return $flash;
    }
}
