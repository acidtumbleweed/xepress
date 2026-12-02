<?php

require __DIR__ . '/../vendor/autoload.php';

// The functional tests render the real compiled views, so make sure they're built and current.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/xepress') . ' build > /dev/null', $status);
if ($status !== 0)
    exit("Building the views failed.\n");
