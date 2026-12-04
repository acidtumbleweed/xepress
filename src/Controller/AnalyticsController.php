<?php

namespace Xepress\Controller;

use Xepress\Analytics\Analytics;
use Xepress\Database\Database;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Admin → Analytics (power `analytics`: admins and editors as the site comes): views by visitors and by signed-in
 * people, different visitors, a chart by day, the most viewed articles, pages, categories and author pages, where
 * visitors came from and the links to other sites they clicked. Counting can be switched off and the counts cleared
 * (both logged).
 */
final class AnalyticsController
{
    public const PERIODS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last year'];

    public function __construct(
        private readonly Analytics $analytics,
        private readonly Database $db,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly AdminLog $log,
    ) {}

    public function Index(Request $request): Response
    {
        $days = (int)$request->Query('days', '30');
        if (!isset(self::PERIODS[$days]))
            $days = 30;
        $since = Analytics::Since($days);
        $totals = $this->analytics->Totals($since);
        $series = $this->analytics->Days($since);
        $periods = [];
        foreach (self::PERIODS as $n => $label)
            $periods[] = ['text' => $label, 'url' => $request->Url('/admin/analytics') . "?days=$n", 'class' => $n === $days ? 'button is-small is-link is-selected' : 'button is-small'];

        return $this->view->Render('admin/analytics', [
            'on' => $this->settings->Get(Analytics::SETTING) !== 'off',
            'periods' => $periods,
            'days' => (string)$days,
            'totals' => array_map(fn(int $n) => number_format($n), $totals),
            'memberShare' => $totals['views'] === 0 ? '0' : (string)round($totals['members'] * 100 / $totals['views']),
            'chart' => View::Html(self::Chart($series)),
            'articles' => $this->Named($request, $this->analytics->Top($since, 'article')),
            'pages' => $this->Named($request, $this->analytics->Top($since, 'page')),
            'others' => $this->Named($request, array_merge($this->analytics->Top($since, 'home', 1), $this->analytics->Top($since, 'category', 5), $this->analytics->Top($since, 'author', 5))),
            'referrers' => array_map(fn(array $r) => ['host' => $r['host'], 'views' => number_format($r['views'])], $this->analytics->Referrers($since)),
            'clicks' => array_map(fn(array $c) => ['url' => $c['url'], 'short' => mb_strimwidth((string)preg_replace('#^https?://(www\.)?#', '', $c['url']), 0, 60, '…'),
                'clicks' => number_format($c['clicks'])], $this->analytics->Clicks($since)),
            'action' => $request->Url('/admin/analytics'),
        ]);
    }

    /** Switches counting on or off, or clears every count. */
    public function Save(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $me = (int)$this->auth->User()['id'];
        $do = $request->Input('do');
        if ($do === 'clear')
        {
            $this->analytics->Clear();
            $this->log->Add('analytics.clear', 'analytics', 'Cleared every count.', $me, $request->ip);
            $this->session->Flash('success', 'Every count is cleared: counting starts again from now.');
        }
        elseif ($do === 'on' || $do === 'off')
        {
            $this->settings->Save([Analytics::SETTING => $do]);
            $this->log->Add('analytics.setting', 'analytics', $do === 'on' ? 'Switched counting visits on.' : 'Switched counting visits off.', $me, $request->ip);
            $this->session->Flash('success', $do === 'on' ? 'Counting visits again.' : 'Visits aren\'t counted any more. What was counted stays.');
        }
        return Response::Redirect($request->Url('/admin/analytics'));
    }

    // region Helpers

    /** Top rows with the thing's name and links (on the site, in the admin); things since deleted keep their address. */
    private function Named(Request $request, array $rows): array
    {
        $out = [];
        foreach ($rows as $r)
        {
            [$name, $admin] = match ($r['kind']) {
                'home' => ['Home page', ''],
                'article' => [$this->db->Value('SELECT title FROM articles WHERE id = ?', [$r['target_id']]), "/admin/articles/{$r['target_id']}/edit"],
                'page' => [$this->db->Value('SELECT title FROM pages WHERE id = ?', [$r['target_id']]), "/admin/pages/{$r['target_id']}/edit"],
                'category' => [$this->db->Value('SELECT name FROM categories WHERE id = ?', [$r['target_id']]), '/admin/articles/categories'],
                'author' => [$this->db->Value('SELECT name FROM users WHERE id = ?', [$r['target_id']]), "/admin/users/{$r['target_id']}"],
                default => [null, ''],
            };
            $gone = $name === null;
            $out[] = [
                'name' => $gone ? $r['path'] : (string)$name,
                'kind' => Analytics::KINDS[$r['kind']] ?? $r['kind'],
                'gone' => $gone,
                'url' => $request->Url($r['path']),
                'adminUrl' => $gone || $admin === '' ? '' : $request->Url($admin),
                'views' => number_format($r['views']),
                'public' => number_format($r['public']),
                'members' => number_format($r['members']),
            ];
        }
        usort($out, fn($a, $b) => (int)str_replace(',', '', $b['views']) <=> (int)str_replace(',', '', $a['views']));
        return $out;
    }

    /** Views by day as an SVG bar chart: visitors and signed-in people stacked, with a title per bar for the numbers. */
    private static function Chart(array $series): string
    {
        $n = count($series);
        $max = max(1, ...array_map(fn($d) => $d['public'] + $d['members'], $series));
        $w = 720;
        $h = 160;
        $gap = $n > 60 ? 0.5 : 2;
        $bar = ($w - $gap * ($n - 1)) / $n;
        $svg = '<svg class="xp-chart" viewBox="0 0 ' . $w . ' ' . ($h + 18) . '" role="img" aria-label="Views by day">';
        foreach ($series as $i => $d)
        {
            $x = round($i * ($bar + $gap), 2);
            $pub = $d['public'] * $h / $max;
            $mem = $d['members'] * $h / $max;
            $title = htmlspecialchars(gmdate('D j M', strtotime($d['day'] . ' UTC')) . ': ' . number_format($d['public'] + $d['members']) . ' views ('
                . number_format($d['public']) . ' by visitors, ' . number_format($d['members']) . ' signed in), ' . number_format($d['visitors']) . ' visitors', ENT_QUOTES);
            $svg .= '<g><title>' . $title . '</title>'
                . '<rect class="xp-chart-hit" x="' . $x . '" y="0" width="' . round($bar, 2) . '" height="' . $h . '"/>'
                . ($pub > 0 ? '<rect class="xp-chart-public" x="' . $x . '" y="' . round($h - $pub, 2) . '" width="' . round($bar, 2) . '" height="' . round($pub, 2) . '"/>' : '')
                . ($mem > 0 ? '<rect class="xp-chart-members" x="' . $x . '" y="' . round($h - $pub - $mem, 2) . '" width="' . round($bar, 2) . '" height="' . round($mem, 2) . '"/>' : '')
                . '</g>';
        }
        // A date under the first, middle and last bars.
        foreach (array_unique([0, intdiv($n - 1, 2), $n - 1]) as $i)
        {
            $x = round($i * ($bar + $gap) + $bar / 2, 2);
            $anchor = $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle');
            $svg .= '<text class="xp-chart-label" x="' . ($i === 0 ? 0 : ($i === $n - 1 ? $w : $x)) . '" y="' . ($h + 14) . '" text-anchor="' . $anchor . '">'
                . htmlspecialchars(gmdate('j M', strtotime($series[$i]['day'] . ' UTC'))) . '</text>';
        }
        return $svg . '</svg>';
    }

    // endregion
}
