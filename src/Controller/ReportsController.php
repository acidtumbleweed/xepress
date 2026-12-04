<?php

namespace Xepress\Controller;

use Xepress\Content\ReportTargets;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Plugin\Registry;
use Xepress\Repository\AdminLog;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CommentRepository;
use Xepress\Repository\ReportRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Reports. On the site: /report (a form for one thing: ?kind=&id=, or ?on=<a site address> for "Report this page"),
 * for signed-in people, about things they can see and that aren't their own, rate limited. In the admin: Admin →
 * Reports (`reports.read`), the things reported grouped, each closed as resolved or dismissed (`reports.update`),
 * optionally doing something to it on the way (hide a comment, unpublish an article, a plugin's own actions).
 */
final class ReportsController
{
    public function __construct(
        private readonly ReportRepository $reports,
        private readonly ReportTargets $targets,
        private readonly CommentRepository $comments,
        private readonly ArticleRepository $articles,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly RateLimit $limits,
        private readonly AdminLog $log,
        private readonly ?Registry $registry = null,
    ) {}

    // region On the site

    public function Form(Request $request, array $errors = [], array $old = [], int $status = 200): Response
    {
        $target = isset($old['kind']) ? $this->targets->Find($old['kind'], $old['id']) : $this->Target($request);
        if (($me = $this->auth->User()) === null)
            return Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode('/report?' . http_build_query(array_filter([
                'kind' => $request->Query('kind'), 'id' => $request->Query('id'), 'on' => $request->Query('on')]))));
        if ($target === null)
            return $this->Notice($request, 'Nothing to report', 'There\'s nothing to report there (any more).', 404);
        if ($target['owner'] === (int)$me['id'])
            return $this->Notice($request, 'That\'s yours', 'You can\'t report your own ' . ($target['kind'] === 'user' ? 'account' : 'things') . '.', 422, $target);
        return $this->view->Render('account/report', [
            'target' => ['title' => $target['title'], 'kind' => strtolower($this->targets->Label($target['kind'])), 'url' => self::Link($request, $target['url'])],
            'kind' => $target['kind'], 'id' => $target['id'],
            'reasons' => array_map(fn(string $k, string $l) => ['value' => $k, 'text' => $l, 'selected' => ($old['reason'] ?? '') === $k],
                array_keys(ReportRepository::REASONS), ReportRepository::REASONS),
            'note' => (string)($old['note'] ?? ''),
            'noteMax' => ReportRepository::NOTE_MAX,
            'errors' => $errors,
            'action' => $request->Url('/report'),
        ], $status);
    }

    public function Send(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/signin'));
        $reason = $request->Input('reason');
        $note = trim((string)preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", (string)($request->post['note'] ?? ''))));
        $errors = [];
        if (!isset(ReportRepository::REASONS[$reason]))
            $errors[] = 'Choose what\'s wrong.';
        if (mb_strlen($note) > ReportRepository::NOTE_MAX)
            $errors[] = 'Keep the note under ' . number_format(ReportRepository::NOTE_MAX) . ' characters.';
        if ($errors !== [])
            return $this->Form($request, $errors, ['reason' => $reason, 'note' => $note, 'kind' => $request->Input('kind'), 'id' => $request->Input('id')], 422);
        $target = null;
        $id = $this->File($request->Input('kind'), $request->Input('id'), $reason, $note, $target);
        if ($id === null)
            return match (true)
            {
                $target === null => $this->Notice($request, 'Nothing to report', 'There\'s nothing to report there (any more).', 404),
                $target['owner'] === (int)$this->auth->User()['id'] => $this->Notice($request, 'That\'s yours', 'You can\'t report your own ' . ($target['kind'] === 'user' ? 'account' : 'things') . '.', 422, $target),
                default => $this->Notice($request, 'Not sent', 'You\'ve sent a lot of reports lately. Try again later.', 429, $target),
            };
        return $this->Notice($request, 'Thanks for telling us', 'Your report is with the people who look after this site. They\'ll take it from here.', 200, $target);
    }

    /**
     * Files a report from the signed-in person (the form, and plugins' Api::Report): null when nobody's signed in, the
     * thing isn't there or isn't theirs to report, the reason is unknown, or they've sent too many lately.
     */
    public function File(string $kind, string $id, string $reason, string $note, ?array &$target = null): ?int
    {
        $me = $this->auth->User();
        $target = $me === null ? null : $this->targets->Find($kind, $id);
        if ($target === null || !isset(ReportRepository::REASONS[$reason]) || $target['owner'] === (int)$me['id'])
            return null;
        $bucket = 'report:' . $me['id'];
        if (!$this->limits->Allowed($bucket, 10, 3600) || !$this->limits->Allowed($bucket, 40, 86400))
            return null;
        $this->limits->Hit($bucket);
        [$reportId, $new] = $this->reports->Add($target, (int)$me['id'], $reason, mb_substr(trim($note), 0, ReportRepository::NOTE_MAX));
        if ($new)
            $this->registry?->Fire('report.created', $reportId, $target['kind'], $target['id']);
        return $reportId;
    }

    // endregion

    // region Admin → Reports

    public function Index(Request $request): Response
    {
        $me = $this->auth->User();
        $closed = $request->Query('status') === 'closed';
        $page = max(1, (int)$request->Query('page', '1'));
        $canClose = Roles::Can($me, 'reports.update');
        $groups = [];
        if (!$closed)
            foreach ($this->reports->OpenGroups($page) as $g)
            {
                $target = $this->AdminTarget($g['kind'], $g['target']);
                $groups[] = [
                    'kind' => $this->targets->Label($g['kind']) ?: $g['kind'],
                    'key' => $g['kind'], 'id' => $g['target'],
                    'title' => $g['title'], 'url' => self::Link($request, $g['url']),
                    'gone' => $target === null,
                    'adminUrl' => $target !== null && $target['admin'] !== '' ? $request->Url($target['admin']) : '',
                    'owner' => $g['owner_name'] ?? '',
                    'ownerUrl' => $g['owner_id'] !== null && Roles::Can($me, 'people.read') ? $request->Url('/admin/users/' . $g['owner_id']) : '',
                    'count' => $g['count'],
                    'last' => \Xepress\Database\Clock::Human($g['last']),
                    'reports' => array_map(fn(array $r) => [
                        'reason' => ReportRepository::REASONS[$r['reason']] ?? $r['reason'],
                        'note' => (string)($r['note'] ?? ''),
                        'who' => (string)($r['reporter_name'] ?? 'Someone whose account is gone'),
                        'when' => \Xepress\Database\Clock::Human($r['created_at']),
                    ], $g['reports']),
                    'actions' => $canClose ? $this->Actions($g['kind'], $g['target'], $target) : [],
                ];
            }
        $history = [];
        if ($closed)
            foreach ($this->reports->Closed($page) as $r)
                $history[] = [
                    'kind' => $this->targets->Label($r['kind']) ?: $r['kind'], 'title' => $r['title'], 'url' => self::Link($request, $r['url']),
                    'reason' => ReportRepository::REASONS[$r['reason']] ?? $r['reason'], 'note' => (string)($r['note'] ?? ''),
                    'who' => (string)($r['reporter_name'] ?? '—'), 'status' => $r['status'] === ReportRepository::RESOLVED ? 'Resolved' : 'Dismissed',
                    'resolved' => $r['status'] === ReportRepository::RESOLVED,
                    'outcome' => (string)($r['outcome'] ?? ''), 'closer' => (string)($r['closer_name'] ?? '—'),
                    'when' => $r['closed_at'] === null ? '' : \Xepress\Database\Clock::Human($r['closed_at']),
                ];
        $open = $this->reports->OpenCount();
        return $this->view->Render('admin/reports', [
            'groups' => $groups,
            'history' => $history,
            'closed' => $closed,
            'canClose' => $canClose,
            'tabs' => [
                ['text' => 'Open' . ($open > 0 ? " ($open)" : ''), 'url' => $request->Url('/admin/reports')],
                ['text' => 'Closed', 'url' => $request->Url('/admin/reports') . '?status=closed'],
            ],
            'tabCurrent' => $request->Url('/admin/reports') . ($closed ? '?status=closed' : ''),
            'closeAction' => $request->Url('/admin/reports/close'),
            'newer' => $page > 1 ? $request->Url('/admin/reports') . '?' . http_build_query(array_filter(['status' => $closed ? 'closed' : null, 'page' => $page - 1])) : '',
            'older' => count($closed ? $history : $groups) === ReportRepository::PER_PAGE ? $request->Url('/admin/reports') . '?' . http_build_query(array_filter(['status' => $closed ? 'closed' : null, 'page' => $page + 1])) : '',
        ]);
    }

    /**
     * Closes every open report of one thing: status resolved|dismissed, an optional note (outcome), and optionally an
     * action done to the thing first (its key from Actions()). The thing's people's permissions still apply.
     */
    public function Close(Request $request): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $me = $this->auth->User();
        if (!Roles::Can($me, 'reports.update'))
            return Response::Text('Your role can\'t deal with reports.', 403);
        $kind = $request->Input('kind');
        $id = $request->Input('id');
        $status = $request->Input('status') === ReportRepository::DISMISSED ? ReportRepository::DISMISSED : ReportRepository::RESOLVED;
        $note = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $request->Input('outcome'))), 0, 200);
        if ($this->reports->OpenFor($kind, $id) === 0)
        {
            $this->session->Flash('info', 'Someone already dealt with that.');
            return Response::Redirect($request->Url('/admin/reports'));
        }
        $done = '';
        $action = $request->Input('action');
        if ($action !== '')
        {
            $target = $this->AdminTarget($kind, $id);
            $actions = array_column($this->Actions($kind, $id, $target), null, 'key');
            if (!isset($actions[$action]))
            {
                $this->session->Flash('warning', 'That can\'t be done to it (any more).');
                return Response::Redirect($request->Url('/admin/reports'));
            }
            try
            {
                $this->Run($kind, $id, $action);
            }
            catch (\Throwable $e)
            {
                error_log("xepress: report action $action on $kind $id failed: " . $e->getMessage());
                $this->session->Flash('danger', 'That didn\'t work: ' . $e->getMessage());
                return Response::Redirect($request->Url('/admin/reports'));
            }
            $done = $actions[$action]['label'];
            $status = ReportRepository::RESOLVED;
        }
        $outcome = trim($done . ($done !== '' && $note !== '' ? ': ' : '') . $note);
        $count = $this->reports->Close($kind, $id, $status, (int)$me['id'], $outcome);
        $this->registry?->Fire('report.closed', $kind, $id, $status, $outcome);
        $label = ($this->targets->Label($kind) ?: $kind) . " $id";
        $this->log->Add('report.close', $label, ($status === ReportRepository::RESOLVED ? 'Resolved' : 'Dismissed') . " $count report" . ($count === 1 ? '' : 's')
            . " about $label" . ($outcome === '' ? '.' : ": $outcome."), (int)$me['id'], $request->ip);
        $this->session->Flash('success', ($status === ReportRepository::RESOLVED ? 'Resolved' : 'Dismissed') . ($done === '' ? '.' : " ($done)."));
        return Response::Redirect($request->Url('/admin/reports'));
    }

    // endregion

    // region Helpers

    /** What a moderator may do to a reported thing from its report: [{key, label, danger}]. */
    private function Actions(string $kind, string $id, ?array $target): array
    {
        if ($target === null)
            return [];
        $me = $this->auth->User();
        $out = [];
        if ($kind === 'comment' && ($c = $this->comments->Find((int)$id)) !== null)
        {
            $owner = (int)($c['article_author'] ?? 0);
            if ($c['status'] !== CommentRepository::HIDDEN && Roles::Allows($me, 'comments', 'update', $owner === 0 ? null : $owner))
                $out[] = ['key' => 'hide', 'label' => 'Hide the comment', 'danger' => false];
            if (Roles::Allows($me, 'comments', 'delete', $owner === 0 ? null : $owner))
                $out[] = ['key' => 'delete', 'label' => 'Delete the comment', 'danger' => true];
        }
        elseif ($kind === 'article' && ($a = $this->articles->Find((int)$id)) !== null && $a['status'] === ArticleRepository::PUBLISHED
            && Roles::Allows($me, 'articles', 'publish', $a['author_id'] === null ? null : (int)$a['author_id']))
            $out[] = ['key' => 'unpublish', 'label' => 'Unpublish the article', 'danger' => false];
        elseif (isset($this->registry?->reportables[$kind]))
            foreach ($this->registry->reportables[$kind]['actions'] as $key => $a)
                $out[] = ['key' => $key, 'label' => $a['label'], 'danger' => false];
        return $out;
    }

    private function Run(string $kind, string $id, string $action): void
    {
        match (true)
        {
            $kind === 'comment' && $action === 'hide' => $this->comments->SetStatus((int)$id, CommentRepository::HIDDEN),
            $kind === 'comment' && $action === 'delete' => $this->comments->Delete((int)$id),
            $kind === 'article' && $action === 'unpublish' => $this->articles->SetStatus((int)$id, ArticleRepository::DRAFT),
            default => ($this->registry->reportables[$kind]['actions'][$action]['run'])($id),
        };
    }

    /** The thing as the moderator sees it (they may see more than the reporter did). */
    private function AdminTarget(string $kind, string $id): ?array
    {
        return $this->targets->Find($kind, $id);
    }

    /** The report's target from ?kind=&id= or ?on=<site address>. */
    private function Target(Request $request): ?array
    {
        $on = $request->Query('on');
        if ($on !== '')
            return preg_match('#^/[^\s]*$#', $on) ? $this->targets->ForRoute(strtok($on, '?#')) : null;
        return $this->targets->Find($request->Query('kind'), $request->Query('id'));
    }

    private function Notice(Request $request, string $title, string $text, int $status, ?array $target = null): Response
    {
        $url = $target !== null && $target['url'] !== '' ? self::Link($request, $target['url']) : $request->Url('/');
        return $this->view->Render('account/notice', ['title' => $title, 'text' => $text, 'url' => $url,
            'label' => $target !== null && $target['url'] !== '' ? 'Back to ' . mb_strimwidth($target['title'], 0, 40, '…') : 'Back to the site'], $status);
    }

    /** A stored address as a link: site paths get the site's base; plugins' full URLs stay. */
    private static function Link(Request $request, string $url): string
    {
        return $url === '' ? '' : (str_starts_with($url, '/') ? $request->Url($url) : $url);
    }
}
