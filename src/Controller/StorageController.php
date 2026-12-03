<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\MediaRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Sites\Sites;
use Xepress\Storage\Quota;
use Xepress\View\View;

/**
 * Admin → Tools → Storage (the owner): how much room uploaded files take, and the limits that keep the sites on a
 * server inside its disk. On the main site the owner sets the global limit (all the sites together) and each
 * sub-site's own; a sub-site only shows them. Changing a limit needs the password and is logged (storage.limit).
 */
final class StorageController
{
    public function __construct(
        private readonly Config $config,
        private readonly MediaRepository $media,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    public function Index(Request $request): Response
    {
        $quota = new Quota($this->config);
        $used = $quota->Used();
        $live = $this->media->Totals();
        $bin = $this->media->BinTotals();
        $main = $this->config->Main();
        $global = Quota::LimitOf($main);

        $sites = [];
        if (!$this->config->IsSub())
        {
            $all = $quota->AllSites();
            $sites[] = $this->SiteRow('', 'This site (the main one)', $main->Url(), $all[''], null);
            foreach ((new Sites($main))->All() as $name => $site)
                $sites[] = $this->SiteRow($name, $name, $site['url'], $all[$name] ?? 0, Quota::LimitOf($main->ForSite($site['folder'])));
        }
        $total = array_sum(array_column($sites, 'bytes'));
        $diskFree = $quota->DiskFree();
        $diskTotal = $quota->DiskTotal();
        return $this->view->Render('admin/storage', [
            'meter' => $quota->Meter(),
            'used' => Quota::Size($used),
            'library' => Quota::Size($live['bytes']), 'libraryFiles' => $live['count'],
            'bin' => Quota::Size($bin['bytes']), 'binFiles' => $bin['count'],
            'other' => Quota::Size(max(0, $used - $live['bytes'] - $bin['bytes'])),
            'isSub' => $this->config->IsSub(),
            'ownLimit' => $this->config->IsSub() ? (($own = Quota::LimitOf($this->config)) === null ? '' : Quota::Size($own)) : '',
            'globalLimit' => $global === null ? '' : Quota::Size($global),
            'globalValue' => $global === null ? '' : self::Field($global),
            'fromEnv' => Quota::FromEnvironment(),
            'sites' => $sites,
            'hasSubSites' => count($sites) > 1,
            'total' => Quota::Size($total),
            'disk' => $diskFree === null ? null : [
                'free' => Quota::Size($diskFree), 'total' => $diskTotal === null ? '' : Quota::Size($diskTotal),
                'percent' => $diskTotal ? (int)floor(100 * ($diskTotal - $diskFree) / $diskTotal) : 0,
                'low' => $diskFree < 1024 ** 3,
            ],
            'confirmed' => $this->auth->Confirmed(),
            'saveAction' => $request->Url('/admin/tools/storage'),
            'countAction' => $request->Url('/admin/tools/storage/count'),
            'mediaUrl' => $request->Url('/admin/media'),
            'toolsUrl' => $request->Url('/admin/tools'),
            'log' => array_map(fn(array $row) => [
                'when' => \Xepress\Database\Clock::Human($row['created_at']), 'detail' => $row['detail'], 'who' => $row['user'] ?? '',
            ], array_values(array_filter($this->log->Recent(100, 'storage'), fn(array $row) => $row['action'] === 'storage.limit'))),
        ]);
    }

    /** Walk the uploads folders again (the counts are otherwise kept up to date as files come and go). */
    public function Count(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $quota = new Quota($this->config);
        $this->config->IsSub() ? $quota->Used(true) : $quota->AllSites(true);
        $this->session->Flash('success', 'Counted again.');
        return Response::Redirect($request->Url('/admin/tools/storage'));
    }

    /**
     * Saves the limits (main site only): `global` = all the sites together, `site[<name>]` = a sub-site's own. Empty
     * = no limit. Needs the password.
     */
    public function Save(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $back = Response::Redirect($request->Url('/admin/tools/storage'));
        if ($this->config->IsSub())
            return $back;
        $password = (string)($request->post['password'] ?? '');
        if (!$this->auth->Confirmed() && !($password !== '' && $this->auth->Confirm($password)))
        {
            $this->session->Flash('danger', 'Enter your password to change the storage limits.');
            return $back;
        }

        $main = $this->config->Main();
        $changes = [];
        $wanted = [];
        $problems = [];
        if (!Quota::FromEnvironment())
            $wanted[''] = [$main, trim($request->Input('global'))];
        $subs = (new Sites($main))->All();
        $posted = is_array($request->post['site'] ?? null) ? $request->post['site'] : [];
        foreach ($subs as $name => $site)
            if (array_key_exists($name, $posted) && is_string($posted[$name]))
                $wanted[$name] = [$main->ForSite($site['folder']), trim($posted[$name])];

        foreach ($wanted as $name => [$config, $text])
        {
            $bytes = Quota::ParseBytes($text);
            if ($text !== '' && $bytes === null)
            {
                $problems[] = "“{$text}” isn't a size: write it like 500 MB, 10 GB or 1 TB.";
                continue;
            }
            if ($bytes !== null && $bytes < 1024 ** 2)
            {
                $problems[] = 'A limit under 1 MB leaves no room for anything.';
                continue;
            }
            if ($bytes === Quota::LimitOf($config))
                continue;
            try
            {
                Quota::SetLimit($config, $bytes);
            }
            catch (\Throwable $e)
            {
                $problems[] = ($name === '' ? 'The global limit' : "$name's limit") . " couldn't be saved: " . $e->getMessage();
                continue;
            }
            $changes[] = ($name === '' ? 'all the sites together' : "the sub-site $name") . ': ' . ($bytes === null ? 'no limit' : Quota::Size($bytes));
        }

        if ($changes !== [])
            $this->log->Add('storage.limit', 'storage', 'Storage limit for ' . implode('; ', $changes) . '.', $this->auth->User()['id'], $request->ip);
        if ($problems !== [])
            $this->session->Flash('danger', implode(' ', $problems) . ($changes ? ' The rest was saved.' : ''));
        else
            $this->session->Flash('success', $changes === [] ? 'Nothing changed.' : 'Saved the storage limits.');
        return $back;
    }

    private function SiteRow(string $name, string $label, string $url, int $bytes, ?int $limit): array
    {
        return [
            'name' => $name, 'label' => $label, 'url' => $url, 'bytes' => $bytes, 'used' => Quota::Size($bytes),
            'limit' => $limit === null ? '' : self::Field($limit),
            'over' => $limit !== null && $bytes >= $limit,
            'isMain' => $name === '',
            'field' => $name === '' ? '' : "site[$name]",
        ];
    }

    /** A limit as it's typed back in a field: "10 GB", "500 MB". */
    private static function Field(int $bytes): string
    {
        foreach (['TB' => 4, 'GB' => 3, 'MB' => 2, 'KB' => 1] as $unit => $power)
            if ($bytes >= 1024 ** $power)
                return rtrim(rtrim(number_format($bytes / 1024 ** $power, 2, '.', ''), '0'), '.') . " $unit";
        return "$bytes B";
    }
}
