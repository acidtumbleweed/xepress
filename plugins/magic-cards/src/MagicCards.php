<?php

namespace Xepress\Plugins\MagicCards;

use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

/**
 * Magic: The Gathering cards from Scryfall:
 *   - card links (the editor's card button, or [[Card name]] in the text) that show the whole card on hover,
 *   - a "card" component (picture, text, price) and a "deck" component (a pasted decklist, by type, with prices),
 *   - an admin page to search Scryfall and copy links.
 * Everything Scryfall says is cached (Scryfall::CARD_CACHE), so pages stay fast and Scryfall isn't asked twice.
 */
final class MagicCards implements Plugin
{
    public const CURRENCIES = ['usd' => 'US dollars (TCGplayer)', 'eur' => 'Euros (Cardmarket)', 'tix' => 'MTGO tickets', 'none' => 'Don\'t show prices'];

    public function Register(Api $api): void
    {
        $api->Settings([
            ['key' => 'hover', 'label' => 'Show the whole card when visitors hover a card link', 'type' => 'toggle', 'default' => true],
            ['key' => 'brackets', 'label' => 'Turn [[Card name]] in articles and pages into card links', 'type' => 'toggle', 'default' => true,
                'help' => '[[Lightning Bolt]], [[Lightning Bolt|M10]] for a set, [[Lightning Bolt|M10|the Bolt]] to show other words.'],
            ['key' => 'currency', 'label' => 'Prices', 'type' => 'select', 'options' => self::CURRENCIES],
            ['key' => 'printing', 'label' => 'When no set is given, show', 'type' => 'select', 'options' => Scryfall::PRINTINGS,
                'help' => 'Which printing a card link, a card or a decklist line shows when it doesn\'t name a set.'],
        ]);
        $scryfall = new Scryfall($api->Http(), (string)$api->Setting('printing'));
        $currency = (string)$api->Setting('currency');

        $api->Component('card', 'Magic card', [
            ['key' => 'name', 'label' => 'Card name', 'type' => 'text', 'placeholder' => 'Lightning Bolt'],
            ['key' => 'set', 'label' => 'Set code (optional)', 'type' => 'text', 'placeholder' => 'M10', 'help' => 'The printing to show: leave empty for Scryfall\'s usual one.'],
            ['key' => 'number', 'label' => 'Collector number (optional)', 'type' => 'text', 'placeholder' => '146'],
            ['key' => 'show', 'label' => 'Show', 'type' => 'select', 'options' => ['full' => 'Picture and text', 'image' => 'Picture only', 'text' => 'Text only']],
            ['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['medium' => 'Medium', 'small' => 'Small', 'large' => 'Large']],
            ['key' => 'price', 'label' => 'Show the price', 'type' => 'toggle', 'default' => true],
            ['key' => 'caption', 'label' => 'Caption', 'type' => 'text'],
        ], fn(array $v, Api $api) => self::CardData($scryfall, $api, $v, $currency),
            'A card from Scryfall: its picture, rules text and price.', '🃏');

        $api->Component('deck', 'Magic decklist', [
            ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'placeholder' => 'Mono-Red Burn'],
            ['key' => 'list', 'label' => 'Decklist', 'type' => 'textarea', 'placeholder' => "4 Lightning Bolt\n4 Monastery Swiftspear\n20 Mountain\n\nSideboard\n2 Smash to Smithereens",
                'help' => 'Paste it from Arena, MTGO or Moxfield, or type one card per line ("4 Lightning Bolt"). "Commander", "Sideboard" and "Maybeboard" lines start those parts; so does a blank line after the main deck.'],
            ['key' => 'display', 'label' => 'Show as', 'type' => 'select', 'options' => ['list' => 'A list (cards show on hover)', 'grid' => 'Card pictures']],
            ['key' => 'group', 'label' => 'Group the main deck by card type', 'type' => 'toggle', 'default' => true],
            ['key' => 'price', 'label' => 'Show prices', 'type' => 'toggle', 'default' => true],
        ], fn(array $v, Api $api) => self::DeckData($scryfall, $v, $currency),
            'A decklist pasted from Arena, MTGO or Moxfield, grouped by type, with prices.', '🗂️');

        // For the editor's card button and the hover pictures: small JSON answers, cached by the HTTP client.
        $api->Route('GET', '/autocomplete', fn($request) => ['names' => $scryfall->Autocomplete((string)$request->Query('q'))]);
        $api->Route('GET', '/card', function ($request) use ($scryfall, $currency) {
            $card = self::FromLink($scryfall, (string)$request->Query('href'), (string)$request->Query('name'));
            return $card === null ? ['found' => false] : ['found' => true] + self::Preview($card, $currency);
        });

        if ($api->Setting('brackets'))
            $api->Filter('content', fn(string $html) => CardLinks::Brackets($html));

        $api->AdminPage('Magic: The Gathering', 'index', fn($request, Api $api) => self::AdminData($scryfall, $api, $request, $currency));

        $api->SiteAsset('magic.css');
        if ($api->Setting('hover'))
            $api->SiteAsset('hover.js');
        $api->EditorAsset('magic.css')->EditorAsset('hover.js')->EditorAsset('editor.js');
    }

    // region Components

    /** Every variable components/card.html uses, found or not. */
    public static function CardData(Scryfall $scryfall, Api $api, array $v, string $currency): array
    {
        $card = trim($v['name']) === '' && trim($v['set']) === '' ? null : $scryfall->Card($v['name'], $v['set'], $v['number']);
        $data = ['found' => $card !== null, 'name' => $v['name'], 'uri' => '', 'images' => [], 'faces' => [], 'set_name' => '',
            'rarity' => '', 'artist' => '', 'cost' => ''];
        if ($card === null)
            return $data;
        $data['name'] = $card['name'];
        $data['uri'] = $card['uri'];
        $data['set_name'] = $card['set_name'];
        $data['rarity'] = $card['rarity'];
        $data['artist'] = $card['artist'];
        $data['cost'] = $v['price'] ? Scryfall::Price($card, $currency) : '';
        foreach ($card['faces'] as $face)
        {
            if ($face['image'] !== '')
                $data['images'][] = ['src' => $v['size'] === 'large' ? $face['large'] : $face['image'], 'alt' => $face['name']];
            $data['faces'][] = [
                'name' => $face['name'],
                'mana' => $api->Html(Scryfall::SymbolsHtml($face['mana'])),
                'type' => $face['type'],
                'text' => $api->Html(Scryfall::SymbolsHtml($face['text'], true)),
                'flavor' => $face['flavor'],
                'stats' => $face['stats'],
            ];
        }
        return $data;
    }

    /** Every variable components/deck.html uses. */
    public static function DeckData(Scryfall $scryfall, array $v, string $currency): array
    {
        $lines = Decklist::Parse($v['list']);
        $result = $lines === [] ? ['cards' => [], 'missing' => []] : $scryfall->Collection($lines);
        $boards = [];   // board => group => cards
        $pairs = [];
        $count = 0;
        foreach ($lines as $i => $line)
        {
            $card = $result['cards'][$i] ?? null;
            if ($card === null)
                continue;
            $group = $line['board'] === 'Main' && $v['group'] ? Decklist::Group($card) : ($line['board'] === 'Main' ? 'Main deck' : $line['board']);
            $image = '';
            foreach ($card['faces'] as $face)
                if ($face['image'] !== '') { $image = $face['image']; break; }
            $price = $v['price'] ? Scryfall::Price($card, $currency) : '';
            $boards[$line['board']][$group][] = ['qty' => $line['qty'], 'name' => $card['name'], 'uri' => $card['uri'], 'image' => $image, 'price' => $price];
            $pairs[] = [$card, $line['qty']];
            if ($line['board'] === 'Main' || $line['board'] === 'Commander')
                $count += $line['qty'];
        }
        $sections = [];
        $order = array_merge(['Commander', 'Companion'], array_values(Decklist::GROUPS), ['Other', 'Main deck', 'Sideboard', 'Maybeboard']);
        foreach (['Commander', 'Companion', 'Main', 'Sideboard', 'Maybeboard'] as $board)
            foreach ($boards[$board] ?? [] as $group => $cards)
                $sections[$group] = ['name' => $group, 'count' => array_sum(array_column($cards, 'qty')), 'cards' => $cards, 'side' => in_array($board, ['Sideboard', 'Maybeboard'], true)];
        uksort($sections, fn($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));
        return [
            'sections' => array_values($sections),
            'count' => $count,
            'total' => $v['price'] ? Scryfall::Total($pairs, $currency) : '',
            'missing' => implode(', ', $result['missing']),
        ];
    }

    // endregion

    // region Links and hover pictures

    /** The card a link points at: a Scryfall card page (set + number), a Scryfall search for !"Name", or a name. */
    public static function FromLink(Scryfall $scryfall, string $href, string $name): ?array
    {
        if (preg_match('#^https://scryfall\.com/card/([a-z0-9]{2,6})/([^/?\#]+)#i', $href, $m))
            return $scryfall->Card($name, $m[1], rawurldecode($m[2]));
        if (preg_match('#^https://scryfall\.com/search\?(.+)$#', $href, $m))
        {
            parse_str($m[1], $query);
            $q = (string)($query['q'] ?? '');
            if (preg_match('/^!"([^"]+)"(?:\s+set:([a-z0-9]{2,6}))?/i', $q, $n))
                return $scryfall->Card($n[1], $n[2] ?? '');
        }
        return trim($name) === '' ? null : $scryfall->Card(mb_substr($name, 0, 150));
    }

    /** What the hover picture and the editor need. */
    public static function Preview(array $card, string $currency): array
    {
        $images = [];
        foreach ($card['faces'] as $face)
            if ($face['image'] !== '')
                $images[] = ['src' => $face['image'], 'alt' => $face['name']];
        return [
            'name' => $card['name'],
            'uri' => $card['uri'],
            'images' => $images,
            'type' => $card['type'],
            'set' => $card['set_name'],
            'price' => Scryfall::Price($card, $currency),
        ];
    }

    // endregion

    // region Admin

    public static function AdminData(Scryfall $scryfall, Api $api, $request, string $currency): array
    {
        $query = trim((string)$request->Query('q'));
        $page = max(1, (int)$request->Query('page'));
        $search = $scryfall->Search($query, $page);
        $cards = [];
        foreach ($search['cards'] as $card)
        {
            $preview = self::Preview($card, $currency);
            $cards[] = [
                'name' => $card['name'], 'uri' => $card['uri'], 'type' => $card['type'], 'set' => $card['set_name'],
                'image' => $preview['images'][0]['src'] ?? '', 'price' => $preview['price'],
                'brackets' => '[[' . $card['name'] . '|' . strtoupper($card['set']) . ']]',
            ];
        }
        return [
            'query' => $query,
            'searched' => $query !== '',
            'cards' => $cards,
            'total' => $search['total'],
            'error' => (string)$search['error'],
            'page' => $page,
            'previous' => $page > 1 ? $api->AdminUrl() . '?q=' . rawurlencode($query) . '&page=' . ($page - 1) : '',
            'next' => $search['more'] ? $api->AdminUrl() . '?q=' . rawurlencode($query) . '&page=' . ($page + 1) : '',
            'hover' => (bool)$api->Setting('hover'),
            'brackets' => (bool)$api->Setting('brackets'),
        ];
    }

    // endregion
}
