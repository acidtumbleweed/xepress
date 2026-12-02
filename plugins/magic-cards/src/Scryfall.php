<?php

namespace Xepress\Plugins\MagicCards;

use Xepress\Plugin\Http;

/**
 * Scryfall (https://scryfall.com/docs/api), through the plugin API's HTTP client: every answer is cached, so a page
 * asks Scryfall at most once a day per card (prices change daily), and searches for an hour.
 *
 * Cards come back as plain arrays (Normalize()): name, uri, faces (name, mana, type, text, stats, image), set,
 * rarity, prices.
 */
final class Scryfall
{
    public const API = 'https://api.scryfall.com';
    public const CARD_CACHE = 86400;
    public const SEARCH_CACHE = 3600;
    public const COLLECTION_SIZE = 75;   // Scryfall's limit for /cards/collection

    /** Which printing to show when none is chosen (a plugin setting). */
    public const PRINTINGS = [
        'usual' => 'Scryfall\'s usual printing, skipping crossovers (Universes Beyond)',
        'newest' => 'Scryfall\'s usual printing (often the newest, crossovers included)',
        'first' => 'The first printing',
        'cheapest' => 'The cheapest printing',
    ];

    public function __construct(private readonly Http $http, private readonly string $printing = 'usual') {}

    /** One card by name (exact, then fuzzy), optionally a set and collector number. Null when Scryfall knows none. */
    public function Card(string $name, string $set = '', string $number = ''): ?array
    {
        $name = trim($name);
        $set = strtolower(trim($set));
        $number = trim($number);
        if ($set !== '' && $number !== '' && preg_match('/^[a-z0-9]{2,6}$/', $set))
        {
            $card = $this->Fetch('/cards/' . rawurlencode($set) . '/' . rawurlencode($number));
            if ($card !== null)
                return $card;
        }
        if ($name === '')
            return null;
        $setQuery = $set !== '' && preg_match('/^[a-z0-9]{2,6}$/', $set) ? '&set=' . rawurlencode($set) : '';
        if ($setQuery !== '')
            return $this->Fetch('/cards/named?exact=' . rawurlencode($name) . $setQuery)
                ?? $this->Fetch('/cards/named?fuzzy=' . rawurlencode($name) . $setQuery)
                ?? $this->Card($name);
        // No printing chosen: Scryfall's search picks a better "usual" printing than /cards/named (which takes the
        // newest, often a crossover), and can sort by release or price.
        $card = $this->Printing($name);
        if ($card !== null)
            return $card;
        $card = $this->Fetch('/cards/named?fuzzy=' . rawurlencode($name));
        return $card === null || $card['name'] === $name ? $card : ($this->Printing($card['name']) ?? $card);
    }

    /** The card named exactly $name, in the printing the setting asks for. */
    private function Printing(string $name, bool $crossovers = false): ?array
    {
        $query = '!"' . str_replace('"', '', $name) . '"' . ($this->printing === 'usual' && !$crossovers ? ' -is:ub' : '');
        $params = match ($this->printing)
        {
            'first' => '&unique=prints&order=released&dir=asc',
            'cheapest' => '&unique=prints&order=usd&dir=asc',
            default => '&unique=cards',
        };
        if ($this->printing === 'cheapest')
            $query .= ' usd>0';
        $r = $this->http->Get(self::API . '/cards/search?q=' . rawurlencode($query) . $params, ['cache' => self::CARD_CACHE]);
        // A card named exactly that wins over one with a face of that name ("Emeritus of Conflict // Lightning Bolt").
        $faceMatch = null;
        foreach ($r['ok'] ? (array)($r['json']['data'] ?? []) : [] as $card)
        {
            if (!is_array($card))
                continue;
            $c = self::Normalize($card);
            if (self::Key($c['name']) === self::Key($name))
                return $c;
            if ($faceMatch === null && in_array(self::Key($name), array_map([self::class, 'Key'], array_column($c['faces'], 'name')), true))
                $faceMatch = $c;
        }
        if ($faceMatch !== null)
            return $faceMatch;
        if ($this->printing === 'usual' && !$crossovers)
            return $this->Printing($name, true);   // a card printed only as a crossover
        return $this->printing === 'cheapest' ? (new self($this->http, 'newest'))->Printing($name) : null;
    }

    /** @return string[] up to 20 card names starting like $text */
    public function Autocomplete(string $text): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 2)
            return [];
        $r = $this->http->Get(self::API . '/cards/autocomplete?q=' . rawurlencode(mb_substr($text, 0, 100)), ['cache' => self::CARD_CACHE]);
        return $r['ok'] ? array_values(array_filter((array)($r['json']['data'] ?? []), 'is_string')) : [];
    }

    /**
     * A Scryfall search (their syntax: "t:dragon c:r", "o:flying mv<=3"...).
     *
     * @return array{cards: array[], total: int, more: bool, error: ?string}
     */
    public function Search(string $query, int $page = 1): array
    {
        $query = trim($query);
        if ($query === '')
            return ['cards' => [], 'total' => 0, 'more' => false, 'error' => null];
        $r = $this->http->Get(self::API . '/cards/search?order=name&page=' . max(1, $page) . '&q=' . rawurlencode(mb_substr($query, 0, 500)), ['cache' => self::SEARCH_CACHE]);
        if (!$r['ok'])
            return ['cards' => [], 'total' => 0, 'more' => false,
                'error' => $r['status'] === 404 ? null : ($r['json']['details'] ?? $r['error'] ?? 'Scryfall didn\'t answer.')];
        return [
            'cards' => array_map([self::class, 'Normalize'], array_filter((array)($r['json']['data'] ?? []), 'is_array')),
            'total' => (int)($r['json']['total_cards'] ?? 0),
            'more' => (bool)($r['json']['has_more'] ?? false),
            'error' => null,
        ];
    }

    /**
     * Many cards at once (a decklist). Lines with a set go through /cards/collection (75 a call); lines without one
     * through one search per few names, in the printing the setting asks for; anything not found as written gets one
     * fuzzy lookup. Everything is cached a day.
     *
     * @param array<int, array{name: string, set?: string, number?: string}> $wanted
     * @return array{cards: array<int, ?array>, missing: string[]} cards with the same keys as $wanted (null = not found)
     */
    public function Collection(array $wanted): array
    {
        $found = array_fill_keys(array_keys($wanted), null);
        $withSet = $withoutSet = [];
        foreach ($wanted as $i => $w)
        {
            if (strtolower(trim($w['set'] ?? '')) !== '')
                $withSet[$i] = $w;
            else
                $withoutSet[self::Key($w['name'])][] = $i;
        }

        foreach (array_chunk($withSet, self::COLLECTION_SIZE, true) as $chunk)
        {
            $identifiers = [];
            foreach ($chunk as $w)
            {
                $set = strtolower(trim($w['set']));
                $number = trim($w['number'] ?? '');
                $identifiers[] = $number !== '' ? ['set' => $set, 'collector_number' => $number] : ['name' => $w['name'], 'set' => $set];
            }
            $r = $this->http->Post(self::API . '/cards/collection', ['identifiers' => $identifiers], ['cache' => self::CARD_CACHE]);
            $byKey = [];
            foreach ($r['ok'] ? (array)($r['json']['data'] ?? []) : [] as $card)
            {
                if (!is_array($card))
                    continue;
                $c = self::Normalize($card);
                foreach (array_merge([$c['name']], array_column($c['faces'], 'name')) as $name)
                    $byKey['n:' . $c['set'] . ':' . self::Key($name)] ??= $c;
                $byKey['s:' . $c['set'] . '/' . $c['number']] = $c;
            }
            foreach ($chunk as $i => $w)
            {
                $set = strtolower(trim($w['set']));
                $number = trim($w['number'] ?? '');
                $found[$i] = ($number !== '' ? ($byKey["s:$set/$number"] ?? null) : null) ?? ($byKey["n:$set:" . self::Key($w['name'])] ?? null);
            }
        }

        if ($this->printing === 'usual' || $this->printing === 'newest')
        {
            // `!"A" or !"B" …` in groups, so a 60-card deck is a handful of calls.
            foreach (array_chunk(array_keys($withoutSet), 15) as $names)
            {
                $query = implode(' or ', array_map(fn($k) => '!"' . str_replace('"', '', $wanted[$withoutSet[$k][0]]['name']) . '"', $names));
                if ($this->printing === 'usual')
                    $query = "($query) -is:ub";   // crossover-only cards are found one by one below
                $r = $this->http->Get(self::API . '/cards/search?unique=cards&q=' . rawurlencode($query), ['cache' => self::CARD_CACHE]);
                foreach ($r['ok'] ? (array)($r['json']['data'] ?? []) : [] as $card)
                {
                    if (!is_array($card))
                        continue;
                    $c = self::Normalize($card);
                    foreach ($withoutSet[self::Key($c['name'])] ?? [] as $i)
                        $found[$i] = $c;   // the exact name wins
                    foreach (array_column($c['faces'], 'name') as $name)
                        foreach ($withoutSet[self::Key($name)] ?? [] as $i)
                            $found[$i] ??= $c;
                }
            }
        }
        else
        {
            foreach ($withoutSet as $indexes)
            {
                $card = $this->Printing($wanted[$indexes[0]]['name']);
                foreach ($indexes as $i)
                    $found[$i] = $card;
            }
        }

        $missing = [];
        foreach ($found as $i => $card)
        {
            // Not found as written (a typo, a set code Scryfall doesn't know...): one fuzzy lookup.
            $found[$i] = $card ?? $this->Card($wanted[$i]['name']);
            if ($found[$i] === null)
                $missing[] = $wanted[$i]['name'];
        }
        return ['cards' => $found, 'missing' => array_values(array_unique($missing))];
    }

    private function Fetch(string $path): ?array
    {
        $r = $this->http->Get(self::API . $path, ['cache' => self::CARD_CACHE]);
        return $r['ok'] && is_array($r['json']) && ($r['json']['object'] ?? '') === 'card' ? self::Normalize($r['json']) : null;
    }

    private static function Key(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /** The parts of a Scryfall card object the plugin uses. */
    public static function Normalize(array $card): array
    {
        $faces = [];
        $cardFaces = is_array($card['card_faces'] ?? null) ? $card['card_faces'] : [];
        foreach ($cardFaces ?: [$card] as $face)
        {
            $image = $face['image_uris'] ?? $card['image_uris'] ?? [];
            $faces[] = [
                'name' => (string)($face['name'] ?? $card['name'] ?? ''),
                'mana' => (string)($face['mana_cost'] ?? ''),
                'type' => (string)($face['type_line'] ?? $card['type_line'] ?? ''),
                'text' => (string)($face['oracle_text'] ?? ''),
                'flavor' => (string)($face['flavor_text'] ?? ''),
                'stats' => isset($face['power']) ? "{$face['power']}/{$face['toughness']}" : (isset($face['loyalty']) ? "Loyalty {$face['loyalty']}" : (isset($face['defense']) ? "Defense {$face['defense']}" : '')),
                'image' => self::SafeImage($image['normal'] ?? ''),
                'large' => self::SafeImage($image['large'] ?? $image['normal'] ?? ''),
            ];
        }
        // Split, adventure and flip cards have faces but one picture: keep it on the first face only.
        $seen = [];
        foreach ($faces as $i => $face)
        {
            if ($face['image'] !== '' && isset($seen[$face['image']]))
                $faces[$i]['image'] = $faces[$i]['large'] = '';
            $seen[$face['image']] = true;
        }
        $uri = (string)($card['scryfall_uri'] ?? '');
        $uri = preg_match('#^https://scryfall\.com/card/[^?\s]+#', $uri, $m) ? $m[0] : 'https://scryfall.com/search?q=' . rawurlencode('!"' . ($card['name'] ?? '') . '"');
        return [
            'name' => (string)($card['name'] ?? ''),
            'uri' => $uri,
            'faces' => $faces,
            'type' => (string)($card['type_line'] ?? ($faces[0]['type'] ?? '')),
            'set' => strtolower((string)($card['set'] ?? '')),
            'set_name' => (string)($card['set_name'] ?? ''),
            'number' => (string)($card['collector_number'] ?? ''),
            'rarity' => ucfirst((string)($card['rarity'] ?? '')),
            'artist' => (string)($card['artist'] ?? ''),
            'prices' => array_filter((array)($card['prices'] ?? []), fn($p) => is_string($p) && is_numeric($p)),
        ];
    }

    /** Only Scryfall's own picture addresses. */
    private static function SafeImage(mixed $url): string
    {
        return is_string($url) && preg_match('#^https://cards\.scryfall\.io/[\w./-]+(\?\d+)?$#', $url) ? $url : '';
    }

    /** "$1.50", "€1.20", "0.03 tix" (falls back to the foil price), or '' for none. */
    public static function Price(array $card, string $currency): string
    {
        $p = $card['prices'];
        return match ($currency)
        {
            'usd' => isset($p['usd']) || isset($p['usd_foil']) ? '$' . number_format((float)($p['usd'] ?? $p['usd_foil']), 2) : '',
            'eur' => isset($p['eur']) || isset($p['eur_foil']) ? '€' . number_format((float)($p['eur'] ?? $p['eur_foil']), 2) : '',
            'tix' => isset($p['tix']) ? number_format((float)$p['tix'], 2) . ' tix' : '',
            default => '',
        };
    }

    /** A total price over [card, quantity] pairs, in the same format. */
    public static function Total(array $pairs, string $currency): string
    {
        $sum = 0.0;
        $any = false;
        foreach ($pairs as [$card, $qty])
        {
            $price = self::Price($card, $currency);
            if ($price === '')
                continue;
            $any = true;
            $sum += (float)preg_replace('/[^0-9.]/', '', $price) * $qty;
        }
        if (!$any)
            return '';
        return match ($currency) { 'usd' => '$', 'eur' => '€', default => '' } . number_format($sum, 2) . ($currency === 'tix' ? ' tix' : '');
    }

    /**
     * Card text as HTML: escaped, with mana and tap symbols as Scryfall's pictures, paragraphs per line, reminder
     * text in italics.
     */
    public static function SymbolsHtml(string $text, bool $paragraphs = false): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = preg_replace_callback('/\{([A-Z0-9½∞\/]{1,6})\}/u', function (array $m): string {
            $file = rawurlencode(str_replace('/', '', $m[1]));
            return '<img class="mtg-symbol" src="https://svgs.scryfall.io/card-symbols/' . $file . '.svg" alt="{' . $m[1] . '}" title="{' . $m[1] . '}">';
        }, $html);
        if (!$paragraphs)
            return $html;
        $html = preg_replace('/\(([^()]*)\)/u', '<i>($1)</i>', $html);
        return implode('', array_map(fn($line) => '<p>' . $line . '</p>', preg_split('/\R/', $html)));
    }
}
