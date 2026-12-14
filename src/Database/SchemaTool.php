<?php

namespace Xepress\Database;

use Acidtumbleweed\PhpxeSchema\Tool;

/** Developer tools for database/: check, cut, new, run by acidtumbleweed/phpxe-schema's Tool (in memory, SQLite). */
final class SchemaTool
{
    /** @return array{ok: bool, lines: list<string>} */
    public static function Check(?string $dir = null): array
    {
        return (new Tool(Schema::For($dir)))->Check();
    }

    /**
     * Makes baseline N+1 from baseline N and its patches, archives those, and empties migrations/.
     *
     * @return list<string> What was done.
     */
    public static function Cut(?string $dir = null): array
    {
        return (new Tool(Schema::For($dir)))->Cut();
    }

    /** Creates the next empty patch file. Returns its path. */
    public static function NewPatch(string $what, ?string $dir = null): string
    {
        return (new Tool(Schema::For($dir)))->NewPatch($what);
    }
}
