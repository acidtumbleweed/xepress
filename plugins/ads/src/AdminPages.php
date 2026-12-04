<?php

namespace Xepress\Plugins\Ads;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Plugin\Api;

/**
 * Plugins → Ads: every ad with its views and clicks (the last 30 days and ever), switching ads on and off, deleting
 * them, the network script for every page's <head>; and the form for one ad. Code (a network's ad or head script)
 * is saved only through $api->CheckCode (the server allows it, the password was confirmed); every change is logged.
 */
final class AdminPages
{
    private const NAME_MAX = 80;
    private const CODE_MAX = 20000;

    public function __construct(private readonly AdStore $store) {}

    public function Index(Request $request, Api $api): array|Response
    {
        $error = '';
        if ($request->IsPost())
        {
            $id = (int)$request->Input('id');
            $ad = $id > 0 ? $this->store->Find($id) : null;
            switch ($request->Input('do'))
            {
                case 'on':
                case 'off':
                    if ($ad !== null)
                    {
                        $this->store->SetActive($id, $request->Input('do') === 'on');
                        $api->AdminLog(($request->Input('do') === 'on' ? 'Switched on' : 'Switched off') . " the ad “{$ad['name']}”.");
                    }
                    return Response::Redirect($api->AdminUrl());
                case 'delete':
                    if ($ad !== null)
                    {
                        $this->store->Delete($id);
                        $api->AdminLog("Deleted the ad “{$ad['name']}”.");
                    }
                    return Response::Redirect($api->AdminUrl());
                case 'head':
                    $code = trim(str_replace("\r\n", "\n", (string)($request->post['head_code'] ?? '')));
                    if (strlen($code) > self::CODE_MAX)
                        $error = 'That\'s more code than a head script needs (up to 20,000 characters).';
                    elseif ($code !== (string)$api->Get('head_code', '') && ($refused = $api->CheckCode('the ads\' head script')) !== null)
                        $error = $refused;
                    else
                    {
                        if ($code !== (string)$api->Get('head_code', ''))
                        {
                            $api->Set('head_code', $code);
                            $api->AdminLog($code === '' ? 'Removed the head script.' : 'Changed the head script (' . strlen($code) . ' characters, sha256 ' . substr(hash('sha256', $code), 0, 12) . ').');
                        }
                        return Response::Redirect($api->AdminUrl());
                    }
                    break;
            }
        }

        $month = $this->store->Totals(gmdate('Y-m-d', time() - 29 * 86400));
        $ever = $this->store->Totals();
        $ads = [];
        $today = gmdate('Y-m-d');
        foreach ($this->store->All() as $ad)
        {
            $id = (int)$ad['id'];
            $m = $month[$id] ?? ['views' => 0, 'clicks' => 0];
            $all = $ever[$id] ?? ['views' => 0, 'clicks' => 0];
            $status = !$ad['active'] ? 'Off' : ($ad['starts'] !== '' && $ad['starts'] > $today ? 'From ' . $ad['starts'] : ($ad['ends'] !== '' && $ad['ends'] < $today ? 'Ended ' . $ad['ends'] : 'Showing'));
            $ads[] = [
                'id' => (string)$id, 'name' => $ad['name'], 'slot' => $ad['slot'], 'kind' => AdStore::KINDS[$ad['kind']] ?? $ad['kind'],
                'status' => $status, 'showing' => $status === 'Showing', 'active' => (bool)$ad['active'],
                'views' => number_format($m['views']), 'clicks' => $ad['kind'] === 'code' ? '—' : number_format($m['clicks']),
                'rate' => $ad['kind'] === 'code' || $m['views'] === 0 ? '—' : round($m['clicks'] * 100 / $m['views'], 1) . '%',
                'everViews' => number_format($all['views']), 'everClicks' => $ad['kind'] === 'code' ? '—' : number_format($all['clicks']),
                'editUrl' => $api->AdminUrl('edit') . '?id=' . $id,
            ];
        }
        return [
            'ads' => $ads,
            'newUrl' => $api->AdminUrl('edit'),
            'action' => $api->AdminUrl(),
            'headCode' => (string)($request->IsPost() ? ($request->post['head_code'] ?? '') : $api->Get('head_code', '')),
            'error' => $error,
            'askPassword' => $api->CodeNeedsPassword(),
            'articleSlot' => trim((string)$api->Setting('article_slot')),
        ];
    }

    public function Edit(Request $request, Api $api): array|Response
    {
        $id = (int)($request->query['id'] ?? $request->Input('id'));
        $current = $id > 0 ? $this->store->Find($id) : null;
        if ($id > 0 && $current === null)
            return Response::Redirect($api->AdminUrl());
        $form = $current ?? ['name' => '', 'kind' => 'image', 'slot' => $this->store->Slots()[0] ?? 'sidebar', 'image_id' => 0, 'title' => '', 'body' => '',
            'url' => 'https://', 'code' => '', 'weight' => 1, 'active' => 1, 'starts' => '', 'ends' => ''];
        $errors = [];

        if ($request->IsPost())
        {
            $form = [
                'name' => mb_substr(trim($request->Input('name')), 0, self::NAME_MAX + 1),
                'kind' => $request->Input('kind'),
                'slot' => strtolower(trim($request->Input('slot'))),
                'image_id' => max(0, (int)$request->Input('image_id')),
                'title' => mb_substr(trim($request->Input('title')), 0, 121),
                'body' => mb_substr(trim(str_replace("\r\n", "\n", (string)($request->post['body'] ?? ''))), 0, 301),
                'url' => trim($request->Input('url')),
                'code' => trim(str_replace("\r\n", "\n", (string)($request->post['code'] ?? ''))),
                'weight' => (int)$request->Input('weight', '1'),
                'active' => $request->Input('active') === '1' ? 1 : 0,
                'starts' => $request->Input('starts'),
                'ends' => $request->Input('ends'),
            ];
            if ($form['name'] === '' || mb_strlen($form['name']) > self::NAME_MAX)
                $errors[] = 'Give the ad a name (up to 80 characters): only you see it.';
            if (!isset(AdStore::KINDS[$form['kind']]))
                $errors[] = 'Choose what kind of ad it is.';
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $form['slot']))
                $errors[] = 'The spot\'s name takes lower-case letters, digits and dashes (like sidebar or in-articles).';
            if ($form['weight'] < 1 || $form['weight'] > 100)
                $errors[] = 'Weight is a number from 1 to 100.';
            foreach (['starts' => 'start', 'ends' => 'end'] as $key => $word)
                if ($form[$key] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $form[$key]))
                    $errors[] = "The $word date isn't a date.";
            if ($form['starts'] !== '' && $form['ends'] !== '' && $form['ends'] < $form['starts'])
                $errors[] = 'It ends before it starts.';
            if ($form['kind'] === 'code')
            {
                $form['image_id'] = 0;
                $form['url'] = '';
                if ($form['code'] === '' || strlen($form['code']) > self::CODE_MAX)
                    $errors[] = 'Paste the code the ad network gave you (up to 20,000 characters).';
            }
            else
            {
                $form['code'] = '';
                if (!preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', $form['url']) || strlen($form['url']) > 500)
                    $errors[] = 'Where should the ad lead? An address starting with https://.';
                if ($form['kind'] === 'image' && $api->Media($form['image_id']) === null)
                    $errors[] = 'Choose a picture from the media library.';
                if ($form['kind'] === 'text' && $form['title'] === '')
                    $errors[] = 'Give the ad a headline.';
            }
            // Code visitors' browsers run: the same door as theme code.
            $codeChanged = $form['code'] !== '' && $form['code'] !== ($current['code'] ?? '');
            if ($errors === [] && $codeChanged && ($refused = $api->CheckCode("the ad “{$form['name']}”")) !== null)
                $errors[] = $refused;
            if ($errors === [])
            {
                $saved = $this->store->Save($current === null ? null : $id, $form);
                $api->AdminLog(($current === null ? 'Added' : 'Changed') . " the ad “{$form['name']}” (spot {$form['slot']}"
                    . ($codeChanged ? ', code sha256 ' . substr(hash('sha256', $form['code']), 0, 12) : '') . ').');
                return Response::Redirect($api->AdminUrl() . '#ad-' . $saved);
            }
        }

        $image = $api->Media((int)$form['image_id']);
        return [
            'adding' => $current === null,
            'id' => $current === null ? '' : (string)$id,
            'form' => [
                'name' => (string)$form['name'], 'slot' => (string)$form['slot'], 'title' => (string)$form['title'], 'body' => (string)$form['body'],
                'url' => (string)$form['url'], 'code' => (string)$form['code'], 'weight' => (string)$form['weight'], 'active' => (bool)$form['active'],
                'starts' => (string)$form['starts'], 'ends' => (string)$form['ends'], 'kind' => (string)$form['kind'],
            ],
            'kinds' => array_map(fn(string $k, string $label) => ['value' => $k, 'text' => $label, 'checked' => $form['kind'] === $k], array_keys(AdStore::KINDS), AdStore::KINDS),
            'image' => ['type' => 'image', 'key' => 'image_id', 'name' => 'image_id', 'label' => 'Picture', 'value' => (string)$form['image_id'],
                'preview' => $image['thumb'] ?? '', 'help' => 'Shown as wide as the spot allows.', 'checked' => false, 'unitLabel' => '', 'placeholder' => ''],
            'slots' => implode(', ', $this->store->Slots()),
            'errors' => $errors,
            'askPassword' => $api->CodeNeedsPassword(),
            'action' => $api->AdminUrl('edit') . ($current === null ? '' : '?id=' . $id),
            'backUrl' => $api->AdminUrl(),
            'libraryUrl' => $api->Url('/admin/media') . '?format=json&type=images',
            'uploadUrl' => $api->Url('/admin/media') . '?format=json',
        ];
    }
}
