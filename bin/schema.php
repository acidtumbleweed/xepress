<?php

/*
 * The database schema from the command line, like Mirage Board and Yellow Brick: php bin/schema.php status | upgrade |
 * check | new "what it does" | cut. Same as `php bin/xepress schema ...`; database/README.md explains it all.
 */

if (PHP_SAPI !== 'cli')
    exit("Command line only.\n");

$argv = [$argv[0], 'schema', ...array_slice($argv, 1)];
require __DIR__ . '/xepress';
