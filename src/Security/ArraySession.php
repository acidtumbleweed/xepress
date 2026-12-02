<?php

namespace Xepress\Security;

final class ArraySession extends Session
{
    public array $data = [];
    public int $regenerated = 0;

    public function Get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }

    public function Set(string $key, mixed $value): void { $this->data[$key] = $value; }

    public function Remove(string $key): void { unset($this->data[$key]); }

    public function Regenerate(): void { ++$this->regenerated; }

    public function Destroy(): void { $this->data = []; }
}
