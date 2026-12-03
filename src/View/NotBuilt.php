<?php

namespace Xepress\View;

/** A screen that hasn't been compiled: the code is newer than the build. */
final class NotBuilt extends \RuntimeException
{
    public function __construct(public readonly string $page)
    {
        parent::__construct("The screen \"$page\" hasn't been built yet.");
    }
}
