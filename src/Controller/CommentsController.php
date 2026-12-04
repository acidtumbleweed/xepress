<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Mail\Mailer;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CommentRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\RateLimit;
use Xepress\Security\Session;
use Xepress\Security\Roles;
use Xepress\Security\Visibility;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Comments on articles: the section under an article (drawn here as HTML, so every theme gets it: a theme places it
 * with {comments}, else it goes after the article's text), posting and replying (people signed in), taking your own
 * back, and Admin → Comments (editors moderate every comment, authors their own articles').
 *
 * Settings: `comments` on|off (the whole feature) and `comments_moderation` none|first|all; an article can close its
 * own (articles.comments_closed: what it has stays, nothing new). People who moderate the article are never held back.
 */
final class CommentsController
{
    private const PER_PAGE = 30;

    public function __construct(
        private readonly CommentRepository $comments,
        private readonly ArticleRepository $articles,
        private readonly UserRepository $users,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly RateLimit $limits,
        private readonly Visibility $viewer,
        private readonly ?Mailer $mailer = null,
        private readonly string $accountsUrl = '',
        private readonly ?bool $joinOpen = null,
    ) {}

    /** Whether the site takes comments at all (setting `comments`). */
    public function On(): bool
    {
        return $this->settings->Get('comments') === 'on';
    }

    /** Whether $article takes new comments. */
    public function Open(array $article): bool
    {
        return $this->On() && !(int)($article['comments_closed'] ?? 0);
    }

    /**
     * Who may approve, hide and show comments on $article (or, $action delete, delete them): the role's `comments`
     * scope, everyone's or "on their own articles" (authors).
     */
    public function Moderates(?array $user, array $article, string $action = 'update'): bool
    {
        $author = (int)($article['author_id'] ?? $article['article_author'] ?? 0);
        return Roles::Allows($user, 'comments', $action, $author === 0 ? null : $author);
    }

    // region The section under an article

    /** The comment count for templates ({article[comments]}): what the article shows. 0 while comments are off. */
    public function Count(array $article): int
    {
        return $this->On() ? $this->comments->CountVisible((int)$article['id']) : 0;
    }

    /** The comments section for an article's page, '' while comments are off. */
    public function Html(Request $request, array $article): string
    {
        if (!$this->On())
            return '';
        $me = $this->auth->User();
        $state = $this->session->Get('_comment');
        if (is_array($state) && (int)($state['article'] ?? 0) === (int)$article['id'])
            $this->session->Remove('_comment');
        else
            $state = [];
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $list = $this->comments->ForArticle((int)$article['id'], $me === null ? null : (int)$me['id']);
        $count = $this->comments->CountVisible((int)$article['id']);
        $open = $this->Open($article);
        $moderates = $this->Moderates($me, $article);
        $url = $request->Url('/article/' . rawurlencode($article['slug']));

        $html = '<section class="xp-comments" id="comments" aria-labelledby="xp-comments-title">'
            . '<h2 class="xp-comments-title" id="xp-comments-title">' . ($count === 0 ? 'Comments' : ($count === 1 ? '1 comment' : "$count comments")) . '</h2>';
        if (($state['notice'] ?? '') !== '')
            $html .= '<p class="xp-comments-notice" role="status">' . $e($state['notice']) . '</p>';
        if ($list !== [])
        {
            $html .= '<ol class="xp-comment-list">';
            foreach ($list as $comment)
            {
                $replies = '';
                foreach ($comment['replies'] as $reply)
                    $replies .= $this->CommentHtml($request, $reply, $article, $me, $moderates, false, $state);
                $html .= $this->CommentHtml($request, $comment, $article, $me, $moderates, $open && $me !== null && $this->MayComment($me), $state,
                    $replies === '' ? '' : '<ol class="xp-comment-replies">' . $replies . '</ol>');
            }
            $html .= '</ol>';
        }
        elseif ($open)
            $html .= '<p class="xp-comments-empty">No comments yet.</p>';

        if (!$open)
            $html .= '<p class="xp-comments-closed">Comments are closed.</p>';
        elseif ($me === null)
        {
            $next = '?next=' . rawurlencode('/article/' . $article['slug'] . '#comments');
            $base = $this->accountsUrl !== '' ? rtrim($this->accountsUrl, '/') : $request->Url('');
            $join = ($this->joinOpen ?? AccountController::RegistrationOpen($this->settings))
                ? ' or <a href="' . $e($base . '/join' . $next) . '">join</a>' : '';
            $html .= '<p class="xp-comments-signin"><a href="' . $e($base . '/signin' . $next) . '">Sign in</a>' . $join . ' to comment.</p>';
        }
        elseif (!Roles::Can($me, 'comments.create'))
            $html .= '';
        elseif (!$this->MayComment($me))
            $html .= '<p class="xp-comments-signin">Confirm your email address to comment: the link is in the email we sent you, or <a href="'
                . $e($request->Url('/account')) . '">send it again</a>.</p>';
        else
            $html .= $this->FormHtml($request, $article, null, ($state['parent'] ?? null) === null ? $state : []);

        if ($moderates && $this->comments->Counts(Roles::Scope($me['role'], 'comments.read') === Roles::EVERY ? null : (int)$me['id'])[CommentRepository::PENDING] > 0)
            $html .= '<p class="xp-comments-moderate"><a href="' . $e($request->Url('/admin/comments?status=pending')) . '">Comments waiting for approval</a></p>';
        return $html . '</section>';
    }

    private function CommentHtml(Request $request, array $c, array $article, ?array $me, bool $moderates, bool $canReply, array $state, string $replies = ''): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $id = (int)$c['id'];
        $name = $e($c['user_name']);
        $who = Roles::Can(['role' => $c['user_role']], 'author.page') && ($c['user_slug'] ?? '') !== ''
            ? '<a class="xp-comment-name" href="' . $e($request->Url('/author/' . rawurlencode($c['user_slug']))) . '">' . $name . '</a>'
            : '<span class="xp-comment-name">' . $name . '</span>';
        $avatar = AccountController::AvatarUrl(['avatar_path' => $c['user_avatar']], $request);
        $picture = $avatar === null
            ? '<span class="xp-comment-avatar xp-comment-initials" aria-hidden="true">' . $e(AccountController::Initials($c['user_name'])) . '</span>'
            : '<img class="xp-comment-avatar" src="' . $e($avatar) . '" alt="" width="40" height="40" loading="lazy">';
        $badge = (int)$c['user_id'] === (int)($article['author_id'] ?? 0) ? ' <span class="xp-comment-badge">Author</span>' : '';
        $waiting = $c['status'] === CommentRepository::PENDING ? ' <span class="xp-comment-waiting">Waiting for approval: only you can see it</span>' : '';

        $actions = [];
        if ($canReply)
        {
            $old = (int)($state['parent'] ?? 0) === $id ? $state : [];
            $actions[] = '<details class="xp-comment-reply"' . ($old === [] ? '' : ' open') . '><summary>Reply</summary>'
                . $this->FormHtml($request, $article, $id, $old) . '</details>';
        }
        $mine = $me !== null && (int)$me['id'] === (int)$c['user_id'];
        if ($mine || $moderates)
            $actions[] = $this->ButtonForm($request->Url("/comments/$id/delete"), 'Delete', 'xp-comment-delete',
                $mine ? 'Delete your comment' . ($replies === '' ? '' : ' and its replies') . '?' : 'Delete this comment' . ($replies === '' ? '' : ' and its replies') . '?');
        if ($moderates && !$mine)
            $actions[] = $this->ButtonForm($request->Url("/admin/comments/$id/status"), 'Hide', 'xp-comment-hide', null, ['status' => CommentRepository::HIDDEN, 'back' => 'article']);
        if ($me !== null && !$mine && $c['status'] === CommentRepository::VISIBLE)
            $actions[] = $this->ReportHtml($request, $id);

        return '<li class="xp-comment' . ($c['status'] === CommentRepository::PENDING ? ' is-pending' : '') . '" id="comment-' . $id . '">'
            . '<div class="xp-comment-head">' . $picture . '<span class="xp-comment-who">' . $who . $badge
            . ' <a class="xp-comment-date" href="#comment-' . $id . '"><time datetime="' . $e(str_replace(' ', 'T', $c['created_at']) . 'Z') . '">' . $e(Clock::Human($c['created_at'])) . '</time></a>'
            . $waiting . '</span></div>'
            . '<div class="xp-comment-body">' . self::BodyHtml($c['body']) . '</div>'
            . ($actions === [] ? '' : '<div class="xp-comment-actions">' . implode('', $actions) . '</div>')
            . $replies . '</li>';
    }

    private function FormHtml(Request $request, array $article, ?int $parent, array $old): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $field = 'xp-comment-text' . ($parent === null ? '' : "-$parent");
        $html = '<form class="xp-comment-form" method="post" action="' . $e($request->Url('/article/' . rawurlencode($article['slug']) . '/comments')) . '">'
            . '<input type="hidden" name="_token" value="' . $e($this->csrf->Token()) . '">';
        if ($parent !== null)
            $html .= '<input type="hidden" name="parent" value="' . $parent . '">';
        if (($old['errors'] ?? []) !== [])
            $html .= '<div class="xp-comment-errors" role="alert"><ul>' . implode('', array_map(fn($m) => '<li>' . $e($m) . '</li>', $old['errors'])) . '</ul></div>';
        $moderation = (string)$this->settings->Get('comments_moderation');
        $hint = $this->Moderates($this->auth->User(), $article) ? '' : match (true)
        {
            $moderation === 'all' => 'Comments are shown once they\'re approved.',
            $moderation === 'first' && !$this->comments->HasVisible((int)$this->auth->User()['id']) => 'Your first comment is shown once it\'s approved.',
            default => '',
        };
        return $html . '<p class="xp-comment-field"><label for="' . $field . '">' . ($parent === null ? 'Add a comment' : 'Your reply') . '</label>'
            . '<textarea id="' . $field . '" name="body" rows="' . ($parent === null ? 5 : 3) . '" required maxlength="' . CommentRepository::MAX . '">' . $e((string)($old['body'] ?? '')) . '</textarea></p>'
            . ($hint === '' ? '' : '<p class="xp-comment-hint">' . $hint . '</p>')
            . '<p><button type="submit" class="xp-comment-send">' . ($parent === null ? 'Post comment' : 'Post reply') . '</button></p></form>';
    }

    /** "Report" under someone else's comment: the reasons in a fold, no JavaScript (Admin → Reports gets it). */
    private function ReportHtml(Request $request, int $id): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $reasons = '';
        foreach (\Xepress\Repository\ReportRepository::REASONS as $key => $label)
            $reasons .= '<label><input type="radio" name="reason" value="' . $e($key) . '" required> ' . $e($label) . '</label>';
        return '<details class="xp-comment-report"><summary>Report</summary>'
            . '<form method="post" action="' . $e($request->Url('/report')) . '">'
            . '<input type="hidden" name="_token" value="' . $e($this->csrf->Token()) . '">'
            . '<input type="hidden" name="kind" value="comment"><input type="hidden" name="id" value="' . $id . '">'
            . '<fieldset class="xp-comment-reasons"><legend>What\'s wrong?</legend>' . $reasons . '</fieldset>'
            . '<p class="xp-comment-field"><label for="xp-report-' . $id . '">Anything else? (optional)</label>'
            . '<textarea id="xp-report-' . $id . '" name="note" rows="2" maxlength="' . \Xepress\Repository\ReportRepository::NOTE_MAX . '"></textarea></p>'
            . '<p><button type="submit">Send the report</button></p></form></details>';
    }

    private function ButtonForm(string $action, string $label, string $class, ?string $confirm, array $fields = []): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $hidden = '<input type="hidden" name="_token" value="' . $e($this->csrf->Token()) . '">';
        foreach ($fields as $name => $value)
            $hidden .= '<input type="hidden" name="' . $e($name) . '" value="' . $e($value) . '">';
        $form = '<form method="post" action="' . $e($action) . '">' . $hidden;
        if ($confirm === null)
            return '<div class="' . $class . '">' . $form . '<button type="submit">' . $e($label) . '</button></form></div>';
        // Asked without JavaScript: the button opens the question, the second one does it.
        return '<details class="' . $class . '"><summary>' . $e($label) . '</summary>' . $form
            . '<span class="xp-comment-confirm">' . $e($confirm) . '</span> <button type="submit">Yes, ' . $e(mb_strtolower($label)) . '</button></form></details>';
    }

    /** A comment's text as HTML: escaped, blank lines = paragraphs, single line breaks kept. No links, no markup. */
    public static function BodyHtml(string $body): string
    {
        $paragraphs = preg_split('/\n\s*\n/', trim($body)) ?: [];
        return implode('', array_map(fn(string $p) => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES), false) . '</p>', $paragraphs));
    }

    // endregion

    // region Posting, taking back

    /** People who may comment: signed in, and with a confirmed email address when the site sends email. */
    private function MayComment(array $user): bool
    {
        if (!Roles::Can($user, 'comments.create'))
            return false;
        return !($this->mailer?->Enabled() ?? false) || ($user['email_verified_at'] ?? null) !== null;
    }

    public function Post(Request $request, string $slug): Response
    {
        $article = $this->articles->FindPublished($slug);
        if ($article === null || !$this->viewer->Sees($this->articles->Level($article)))
            return Response::Text('Not found', 404);
        $back = $request->Url('/article/' . rawurlencode($article['slug']));
        $me = $this->auth->User();
        if ($me === null)
            return Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode('/article/' . $article['slug'] . '#comments'));
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        if (!$this->Open($article) || !$this->MayComment($me))
            return Response::Redirect($back . '#comments');

        $body = trim((string)preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", (string)($request->post['body'] ?? ''))));
        $parent = ctype_digit($request->Input('parent')) ? $this->comments->Find((int)$request->Input('parent')) : null;
        if ($parent !== null && ((int)$parent['article_id'] !== (int)$article['id'] || $parent['status'] !== CommentRepository::VISIBLE))
            $parent = null;
        // A reply to a reply answers the same top comment: one level.
        $parentId = $parent === null ? null : (int)($parent['parent_id'] ?? $parent['id']);

        $errors = [];
        if ($body === '')
            $errors[] = 'Write something first.';
        elseif (mb_strlen($body) > CommentRepository::MAX)
            $errors[] = 'Keep it under ' . number_format(CommentRepository::MAX) . ' characters.';
        $bucket = 'comment:' . $me['id'];
        if ($errors === [] && (!$this->limits->Allowed($bucket, 6, 600) || !$this->limits->Allowed($bucket, 60, 86400)))
            $errors[] = 'That\'s a lot of comments in a short time. Try again in a few minutes.';
        if ($errors !== [])
        {
            $this->session->Set('_comment', ['article' => (int)$article['id'], 'parent' => $parentId, 'body' => $body, 'errors' => $errors]);
            return Response::Redirect($back . ($parentId === null ? '#comments' : "#comment-$parentId"));
        }
        $this->limits->Hit($bucket);

        $moderation = (string)$this->settings->Get('comments_moderation');
        $status = match (true)
        {
            $this->Moderates($me, $article), $moderation === 'none' => CommentRepository::VISIBLE,
            $moderation === 'first' && $this->comments->HasVisible((int)$me['id']) => CommentRepository::VISIBLE,
            default => CommentRepository::PENDING,
        };
        $id = $this->comments->Add((int)$article['id'], (int)$me['id'], $body, $parentId, $status);
        $this->Notify($article, $me, $id, $body, $status);
        if ($parentId !== null && $status === CommentRepository::VISIBLE)
            $this->NotifyReply($article, $me, $id, $body, array_unique([(int)$parent['user_id'], $this->comments->Find($parentId)['user_id'] ?? 0]));
        $this->session->Set('_comment', ['article' => (int)$article['id'],
            'notice' => $status === CommentRepository::PENDING ? 'Thanks! Your comment is shown once it\'s approved.' : '']);
        return Response::Redirect($back . "#comment-$id");
    }

    /** Tells the article's author about a comment (not their own): one to read, or one waiting for their approval. */
    private function Notify(array $article, array $me, int $id, string $body, string $status): void
    {
        $authorId = (int)($article['author_id'] ?? 0);
        if (!($this->mailer?->Enabled() ?? false) || $authorId === 0 || $authorId === (int)$me['id'])
            return;
        $author = $this->users->Find($authorId);
        if ($author === null || ($author['status'] ?? 'active') !== 'active')
            return;
        $pending = $status === CommentRepository::PENDING;
        // Waiting for approval, and the author can't approve it: an editor will.
        if ($pending && !$this->Moderates($author, $article))
            return;
        $this->mailer->Send('comment_notify', [$author['email'], $author['name']], [
            'name' => $me['name'], 'article' => $article['title'], 'message' => $body,
            'status' => $pending ? 'is waiting for your approval' : 'is on the article',
            'link' => $pending ? $this->mailer->Link('/admin/comments?status=pending') : $this->mailer->Link('/article/' . rawurlencode($article['slug']) . "#comment-$id"),
        ]);
    }

    /**
     * Tells the people a reply answers (the comment clicked, and the top comment it joins) that someone replied: not
     * the replier, not the article's author (they hear through comment_notify), not people who switched these emails
     * off, aren't active, have no confirmed address or can't see the article any more. Only replies anyone can see:
     * one that waits is sent when it's approved.
     */
    private function NotifyReply(array $article, array $me, int $id, string $body, array $to): void
    {
        if (!($this->mailer?->Enabled() ?? false))
            return;
        $level = $this->articles->Level($article);
        $site = (string)($this->settings->Get(Visibility::SETTING) ?: Visibility::PUBLIC);
        foreach ($to as $userId)
        {
            $userId = (int)$userId;
            if ($userId === 0 || $userId === (int)$me['id'] || $userId === (int)($article['author_id'] ?? 0))
                continue;
            $person = $this->users->Find($userId);
            if ($person === null || ($person['status'] ?? 'active') !== 'active' || (int)($person['reply_emails'] ?? 1) !== 1
                || ($person['email_verified_at'] ?? null) === null || !(new Visibility($person['role'], $site))->Sees($level))
                continue;
            $this->mailer->Send('comment_reply', [$person['email'], $person['name']], [
                'name' => $me['name'], 'article' => $article['title'], 'message' => $body,
                'link' => $this->mailer->Link('/article/' . rawurlencode($article['slug']) . "#comment-$id"),
                'account' => $this->mailer->Link('/account'),
            ]);
        }
    }

    /** Deletes a comment (and its replies): its writer, or someone who moderates the article. */
    public function Delete(Request $request, int $id): Response
    {
        $comment = $this->comments->Find($id);
        $me = $this->auth->User();
        if ($comment === null || $me === null)
            return Response::Text('Not found', 404);
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $article = ['id' => $comment['article_id'], 'author_id' => $comment['article_author']];
        if ((int)$comment['user_id'] !== (int)$me['id'] && !$this->Moderates($me, $article, 'delete'))
            return Response::Text('Not found', 404);
        $this->comments->Delete($id);
        if ($request->Input('back') === 'admin')
        {
            $this->session->Flash('success', 'Comment deleted.');
            return Response::Redirect($this->AdminBack($request));
        }
        $this->session->Set('_comment', ['article' => (int)$comment['article_id'], 'notice' => 'Comment deleted.']);
        return Response::Redirect($request->Url('/article/' . rawurlencode($comment['article_slug'])) . '#comments');
    }

    // endregion

    // region Admin → Comments

    public function Index(Request $request): Response
    {
        $me = $this->auth->User();
        $all = Roles::Scope($me['role'], 'comments.read') === Roles::EVERY;
        $author = $all ? null : (int)$me['id'];
        $status = in_array($request->Query('status'), CommentRepository::STATUSES, true) ? $request->Query('status') : null;
        $search = mb_substr(trim($request->Query('q')), 0, 100);
        $total = $this->comments->CountModeration($status, $author, $search);
        $page = max(1, (int)$request->Query('page', '1'));
        $counts = $this->comments->Counts($author);
        $link = fn(?string $s, int $p = 1) => $request->Url('/admin/comments') . '?' . http_build_query(array_filter(['status' => $s, 'q' => $search, 'page' => $p > 1 ? $p : null]));
        $rows = array_map(fn(array $c) => [
            'id' => (int)$c['id'],
            'name' => $c['user_name'],
            'initials' => AccountController::Initials($c['user_name']),
            'avatar' => (string)(AccountController::AvatarUrl(['avatar_path' => $c['user_avatar']], $request) ?? ''),
            'personUrl' => Roles::Can($me, 'people.read') ? $request->Url('/admin/users/' . $c['user_id']) : '',
            'body' => View::Html(self::BodyHtml($c['body'])),
            'status' => $c['status'],
            'pending' => $c['status'] === CommentRepository::PENDING,
            'visible' => $c['status'] === CommentRepository::VISIBLE,
            'hidden' => $c['status'] === CommentRepository::HIDDEN,
            'date' => Clock::Human($c['created_at']),
            'article' => $c['article_title'],
            'articleUrl' => $request->Url('/article/' . rawurlencode($c['article_slug'])) . '#comment-' . $c['id'],
            'replyTo' => $c['parent_name'] ?? '',
            'statusUrl' => $request->Url('/admin/comments/' . $c['id'] . '/status'),
            'deleteUrl' => $request->Url('/comments/' . $c['id'] . '/delete'),
        ], $this->comments->Moderation($status, $author, $search, $page, self::PER_PAGE));

        $tabs = [];
        foreach ([null => 'All', CommentRepository::PENDING => 'Waiting', CommentRepository::VISIBLE => 'Shown', CommentRepository::HIDDEN => 'Hidden'] as $key => $label)
        {
            $key = $key === '' ? null : $key;
            $tabs[] = ['text' => $label . ' (' . ($key === null ? array_sum($counts) : $counts[$key]) . ')', 'url' => $link($key)];
        }
        $pages = Present::Pagination($page, $total, self::PER_PAGE, $link($status));
        return $this->view->Render('admin/comments', [
            'comments' => $rows,
            'tabs' => $tabs,
            'tabCurrent' => $link($status),
            'status' => $status ?? '',
            'search' => $search,
            'mineOnly' => !$all,
            'on' => $this->On(),
            'moderation' => (string)$this->settings->Get('comments_moderation'),
            'settingsUrl' => Roles::Can($me, 'site') ? $request->Url('/admin/settings') . '#comments' : '',
            'action' => $request->Url('/admin/comments'),
            'pagination' => $pages,
            'back' => $request->Query('status') . '|' . $search . '|' . $page,
            'empty' => $total === 0,
        ]);
    }

    /** Approve (visible), hide or take back to waiting one comment. */
    public function Status(Request $request, int $id): Response
    {
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        $comment = $this->comments->Find($id);
        $status = $request->Input('status');
        if ($comment === null || !in_array($status, CommentRepository::STATUSES, true)
            || !$this->Moderates($this->auth->User(), ['id' => $comment['article_id'], 'author_id' => $comment['article_author']]))
            return Response::Text('Not found', 404);
        $this->comments->SetStatus($id, $status);
        // A reply approved now: its top comment's writer hears about it (its writer, not the moderator, replied).
        if ($comment['status'] === CommentRepository::PENDING && $status === CommentRepository::VISIBLE && $comment['parent_id'] !== null
            && ($article = $this->articles->Find((int)$comment['article_id'])) !== null && ($writer = $this->users->Find((int)$comment['user_id'])) !== null)
            $this->NotifyReply($article, $writer, $id, (string)$comment['body'], [$this->comments->Find((int)$comment['parent_id'])['user_id'] ?? 0]);
        $said = match ($status) { CommentRepository::VISIBLE => 'Comment shown.', CommentRepository::HIDDEN => 'Comment hidden.', default => 'Comment set back to waiting.' };
        if ($request->Input('back') === 'article')
        {
            $this->session->Set('_comment', ['article' => (int)$comment['article_id'], 'notice' => $said]);
            return Response::Redirect($request->Url('/article/' . rawurlencode($comment['article_slug'])) . '#comments');
        }
        $this->session->Flash('success', $said);
        return Response::Redirect($this->AdminBack($request));
    }

    /** Back to the list the moderator was on (`list` = "status|search|page"). */
    private function AdminBack(Request $request): string
    {
        [$status, $search, $page] = array_pad(explode('|', $request->Input('list'), 3), 3, '');
        $query = http_build_query(array_filter(['status' => in_array($status, CommentRepository::STATUSES, true) ? $status : null,
            'q' => mb_substr($search, 0, 100), 'page' => ctype_digit($page) && (int)$page > 1 ? $page : null]));
        return $request->Url('/admin/comments') . ($query === '' ? '' : "?$query");
    }

    // endregion
}
