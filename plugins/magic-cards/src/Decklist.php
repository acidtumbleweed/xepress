<?php

namespace Xepress\Plugins\MagicCards;

/**
 * Reads a decklist the way people paste them (MTG Arena, MTGO, Moxfield, by hand) and lays it out in sections.
 *
 *   4 Lightning Bolt            4x Lightning Bolt          Lightning Bolt (1)
 *   1 Sol Ring (C21) 263        1 Brainstorm [MH2]         SB: 2 Duress
 *   Commander / Deck / Sideboard / Maybeboard / Companion: a heading starts that section
 *   a blank line after the main deck starts the sideboard (Arena's export)
 */
final class Decklist
{
    public const MAX_LINES = 250;

    /** Main-deck groups, in the order they're shown; a card goes in the first that its front face's type has. */
    public const GROUPS = [
        'Creature' => 'Creatures', 'Planeswalker' => 'Planeswalkers', 'Battle' => 'Battles', 'Instant' => 'Instants',
        'Sorcery' => 'Sorceries', 'Artifact' => 'Artifacts', 'Enchantment' => 'Enchantments', 'Land' => 'Lands',
    ];

    private const HEADINGS = [
        'commander' => 'Commander', 'commanders' => 'Commander', 'companion' => 'Companion',
        'deck' => 'Main', 'main' => 'Main', 'maindeck' => 'Main', 'main deck' => 'Main', 'mainboard' => 'Main',
        'sideboard' => 'Sideboard', 'side' => 'Sideboard', 'sb' => 'Sideboard', 'maybeboard' => 'Maybeboard', 'considering' => 'Maybeboard',
    ];

    /** @return array<int, array{qty: int, name: string, set: string, number: string, board: string}> */
    public static function Parse(string $text): array
    {
        $lines = [];
        $board = 'Main';
        $seenMain = false;
        $blank = false;
        foreach (array_slice(preg_split('/\R/', $text), 0, self::MAX_LINES * 2) as $raw)
        {
            $line = trim(preg_replace('/\s+/u', ' ', $raw));
            if ($line === '' || str_starts_with($line, '//') || str_starts_with($line, '#'))
            {
                $blank = $line === '' && $seenMain;
                continue;
            }
            $heading = mb_strtolower(rtrim(preg_replace('/\s*\(\d+\)$/', '', $line), ':'));
            if (isset(self::HEADINGS[$heading]))
            {
                $board = self::HEADINGS[$heading];
                $blank = false;
                continue;
            }
            $lineBoard = $board;
            if (preg_match('/^SB:\s*(.*)$/i', $line, $m))
            {
                $line = $m[1];
                $lineBoard = 'Sideboard';
            }
            elseif ($blank && $board === 'Main')
            {
                $board = $lineBoard = 'Sideboard';
            }
            $blank = false;

            $qty = 1;
            if (preg_match('/^(\d{1,3})\s*x?\s+(.+)$/i', $line, $m))
                [$qty, $line] = [(int)$m[1], $m[2]];
            elseif (preg_match('/^(.+?)\s+(?:x\s*(\d{1,3})|\((\d{1,3})\))$/i', $line, $m))
                [$qty, $line] = [(int)($m[2] !== '' ? $m[2] : $m[3]), $m[1]];
            $line = trim(preg_replace('/\s\*[A-Z]+\*$|\s#\S+$/', '', $line));   // *F* (foil), #tags

            $set = $number = '';
            if (preg_match('/^(.+?)\s+[(\[]([A-Za-z0-9]{2,6})[)\]](?:\s+(\S+))?$/', $line, $m))
                [$line, $set, $number] = [$m[1], strtolower($m[2]), $m[3] ?? ''];
            $name = trim($line);
            if ($name === '' || $qty < 1)
                continue;
            if ($lineBoard === 'Main')
                $seenMain = true;
            $lines[] = ['qty' => min($qty, 999), 'name' => mb_substr($name, 0, 150), 'set' => $set, 'number' => mb_substr($number, 0, 10), 'board' => $lineBoard];
            if (count($lines) >= self::MAX_LINES)
                break;
        }
        return $lines;
    }

    /** The section of the main deck a card belongs in. */
    public static function Group(array $card): string
    {
        $front = $card['faces'][0]['type'] ?? $card['type'];
        foreach (self::GROUPS as $type => $group)
            if (str_contains($front, $type))
                return $group;
        return 'Other';
    }
}
