<?php

namespace Xepress\Desktop;

/** A drive vault call that didn't work: $type is xe-agent's error type (DriveVault::Explain words it for people). */
final class DriveVaultException extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message)
    {
        parent::__construct($message);
    }
}
