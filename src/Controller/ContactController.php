<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Mail\Mailer;
use Xepress\Repository\ContactRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\RateLimit;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * The contact form and Admin → Messages.
 *
 * The form is drawn at the end of the page chosen in setting `contact_page` (any theme: it's part of the page's
 * content), posts to /contact, and lands in Admin → Messages whether or not the site can send email. When it can, the
 * contact address hears about each message (replying to that email answers the sender), and answers written in the
 * admin are sent from the contact address.
 */
final class ContactController
{
    public const NAME_MAX = 100;
    public const SUBJECT_MAX = 200;
    public const BODY_MAX = 5000;

    public function __construct(
        private readonly ContactRepository $messages,
        private readonly SettingsRepository $settings,
        private readonly ?PageRepository $pages,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly RateLimit $limits,
        private readonly ?Mailer $mailer,
    ) {}

    // region The form on the site

    /** The page the form is on, if it's set and published. */
    public function Page(): ?array
    {
        $id = (int)$this->settings->Get('contact_page');
        $page = $id > 0 ? $this->pages?->Find($id) : null;
        return $page !== null && $page['status'] === 'published' ? $page : null;
    }

    /** The form's HTML, put after the contact page's text (with what was typed and what went wrong, after a POST). */
    public function FormHtml(Request $request): string
    {
        $state = $this->session->Get('_contact');
        $this->session->Remove('_contact');
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        if (is_array($state) && ($state['sent'] ?? false))
            return '<div class="xp-contact xp-contact-sent" id="contact" role="status"><p><strong>Thanks, your message is on its way.</strong> We\'ll answer at ' . $e($state['email']) . '.</p></div>';

        $me = $this->auth->User();
        $old = is_array($state['old'] ?? null) ? $state['old'] : ['name' => $me['name'] ?? '', 'email' => $me['email'] ?? '', 'subject' => '', 'body' => ''];
        $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
        $html = '<form class="xp-contact" id="contact" method="post" action="' . $e($request->Url('/contact')) . '" novalidate>'
            . '<input type="hidden" name="_token" value="' . $e($this->csrf->Token()) . '">';
        if ($errors !== [])
            $html .= '<div class="xp-contact-errors" role="alert"><ul>' . implode('', array_map(fn($m) => '<li>' . $e($m) . '</li>', $errors)) . '</ul></div>';
        $field = fn(string $name, string $label, string $input) => '<p class="xp-contact-field"><label for="xp-contact-' . $name . '">' . $label . '</label>' . $input . '</p>';
        $html .= '<div class="xp-contact-row">'
            . $field('name', 'Your name', '<input id="xp-contact-name" name="name" required maxlength="' . self::NAME_MAX . '" autocomplete="name" value="' . $e($old['name']) . '">')
            . $field('email', 'Your email', '<input id="xp-contact-email" type="email" name="email" required maxlength="190" autocomplete="email" value="' . $e($old['email']) . '">')
            . '</div>'
            . $field('subject', 'Subject', '<input id="xp-contact-subject" name="subject" required maxlength="' . self::SUBJECT_MAX . '" value="' . $e($old['subject']) . '">')
            . $field('body', 'Message', '<textarea id="xp-contact-body" name="body" rows="6" required maxlength="' . self::BODY_MAX . '">' . $e($old['body']) . '</textarea>')
            // People never see this field; forms that fill it in are bots.
            . '<p class="xp-contact-trap" aria-hidden="true"><label>Leave this empty <input name="homepage" tabindex="-1" autocomplete="off"></label></p>'
            . '<p><button type="submit" class="xp-contact-send">Send</button></p></form>';
        return $html;
    }

    public function Send(Request $request): Response
    {
        $page = $this->Page();
        if ($page === null)
            return Response::Text('Not found', 404);
        $back = $request->Url((int)$page['id'] === (int)$this->settings->Get('front_page') ? '/' : '/' . rawurlencode($page['slug'])) . '#contact';
        $old = [
            'name' => AccountController::CleanName($request->Input('name')),
            'email' => strtolower(trim($request->Input('email'))),
            'subject' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', $request->Input('subject'))), 0, self::SUBJECT_MAX + 1),
            'body' => trim(str_replace("\r\n", "\n", (string)($request->post['body'] ?? ''))),
        ];
        if ($request->Input('homepage') !== '')
            return Response::Redirect($back);   // a bot: say nothing

        $errors = [];
        if (!$this->csrf->Valid($request))
            $errors[] = 'Your session expired. Please send it again.';
        if ($old['name'] === '' || mb_strlen($old['name']) > self::NAME_MAX)
            $errors[] = 'Tell us your name.';
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 190)
            $errors[] = 'Enter your email address, so we can answer.';
        if ($old['subject'] === '' || mb_strlen($old['subject']) > self::SUBJECT_MAX)
            $errors[] = 'Give your message a subject (up to ' . self::SUBJECT_MAX . ' characters).';
        if ($old['body'] === '' || mb_strlen($old['body']) > self::BODY_MAX)
            $errors[] = 'Write your message (up to ' . self::BODY_MAX . ' characters).';
        $bucket = 'contact:' . $request->ip;
        if ($errors === [] && (!$this->limits->Allowed($bucket, 3, 600) || !$this->limits->Allowed($bucket, 20, 86400)))
            $errors[] = 'You\'ve sent several messages already. Please wait a while before sending another.';
        if ($errors !== [])
        {
            $this->session->Set('_contact', ['old' => $old, 'errors' => $errors]);
            return Response::Redirect($back);
        }

        $this->limits->Hit($bucket);
        $me = $this->auth->User();
        $id = $this->messages->Add($old['name'], $old['email'], $old['subject'], $old['body'], $me['id'] ?? null, $request->ip);
        if ($this->mailer?->Enabled())
            $this->mailer->Send('contact_notify', [$this->mailer->Config()->Inbox(), $this->settings->Get('title')],
                ['name' => $old['name'], 'email' => $old['email'], 'subject' => $old['subject'], 'message' => $old['body'], 'link' => $this->mailer->Link("/admin/messages/$id")],
                [$old['email'], $old['name']]);
        $this->session->Set('_contact', ['sent' => true, 'email' => $old['email']]);
        return Response::Redirect($back);
    }

    // endregion

    // region Admin → Messages

    public function Index(Request $request): Response
    {
        $status = $request->Query('status');
        $status = isset(ContactRepository::STATUSES[$status]) ? $status : '';
        $counts = $this->messages->Counts();
        $tabs = [['text' => 'All (' . (array_sum($counts) - $counts['spam']) . ')', 'url' => $request->Url('/admin/messages')]];
        foreach (ContactRepository::STATUSES as $key => $label)
            $tabs[] = ['text' => "$label ({$counts[$key]})", 'url' => $request->Url('/admin/messages') . "?status=$key"];
        $page = $this->Page();
        return $this->view->Render('admin/messages', [
            'messages' => array_map(fn(array $m) => $this->Present($m, $request), $this->messages->All($status)),
            'tabs' => $tabs,
            'tabCurrent' => $request->Url('/admin/messages') . ($status === '' ? '' : "?status=$status"),
            'formPage' => $page === null ? null : ['title' => $page['title'], 'url' => $request->Url('/' . rawurlencode($page['slug']))],
            'settingsUrl' => $request->Url('/admin/settings'),
            'mail' => $this->mailer?->Enabled() ?? false,
        ]);
    }

    public function Show(Request $request, int $id, array $errors = [], string $draft = ''): Response
    {
        $message = $this->messages->Find($id);
        if ($message === null)
            return $this->Gone($request);
        if ($message['status'] === 'new')
        {
            $this->messages->SetStatus($id, 'open');
            $message['status'] = 'open';
        }
        return $this->view->Render('admin/message', [
            'message' => $this->Present($message, $request),
            'replies' => array_map(fn(array $r) => [
                'body' => $r['body'], 'author' => $r['author'] ?? 'Someone', 'date' => Clock::Human($r['created_at']), 'sent' => (bool)$r['sent'],
            ], $this->messages->Replies($id)),
            'errors' => $errors,
            'draft' => $draft,
            'mail' => $this->mailer?->Enabled() ?? false,
            'from' => $this->mailer?->Enabled() ? $this->mailer->Config()->Sender('contact')['address'] : '',
            'replyAction' => $request->Url("/admin/messages/$id/reply"),
            'statusAction' => $request->Url("/admin/messages/$id/status"),
            'deleteAction' => $request->Url("/admin/messages/$id/delete"),
            'statuses' => array_map(fn(string $k, string $l) => ['value' => $k, 'text' => $l, 'current' => $k === $message['status']], array_keys(ContactRepository::STATUSES), ContactRepository::STATUSES),
            'backUrl' => $request->Url('/admin/messages'),
            'emailSettingsUrl' => $request->Url('/admin/settings/email'),
        ], $errors === [] ? 200 : 422);
    }

    /** Sends an answer from the contact address and keeps it with the message. */
    public function Reply(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $message = $this->messages->Find($id);
        if ($message === null)
            return $this->Gone($request);
        $body = trim(str_replace("\r\n", "\n", (string)($request->post['body'] ?? '')));
        if ($body === '' || mb_strlen($body) > 20000)
            return $this->Show($request, $id, ['Write your answer (up to 20,000 characters).'], $body);
        if (!($this->mailer?->Enabled()))
            return $this->Show($request, $id, ['The site can\'t send email yet: set it up in Settings → Email, or answer from your own mailbox.'], $body);
        $me = $this->auth->User();
        $sent = $this->mailer->Send('contact_reply', [$message['email'], $message['name']], [
            'name' => $message['name'], 'reply' => $body, 'subject' => $message['subject'], 'message' => $message['body'], 'staff' => $me['name'],
        ], [$this->mailer->Config()->Sender('contact')['address'], $this->mailer->Config()->Sender('contact')['name']]);
        if (!$sent)
            return $this->Show($request, $id, ['The mail server didn\'t take the email, so nothing was sent. Settings → Email shows why.'], $body);
        $this->messages->AddReply($id, $me['id'], $body, true);
        $this->messages->SetStatus($id, 'answered');
        $this->session->Flash('success', "Sent your answer to {$message['email']}.");
        return Response::Redirect($request->Url("/admin/messages/$id"));
    }

    public function Status(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        if ($this->messages->Find($id) === null)
            return $this->Gone($request);
        $this->messages->SetStatus($id, $request->Input('status'));
        $this->session->Flash('success', 'Marked as ' . strtolower(ContactRepository::STATUSES[$request->Input('status')] ?? '…') . '.');
        return Response::Redirect($request->Input('back') === 'list' ? $request->Url('/admin/messages') : $request->Url("/admin/messages/$id"));
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $this->messages->Delete($id);
        $this->session->Flash('success', 'Deleted the message.');
        return Response::Redirect($request->Url('/admin/messages'));
    }

    /** New messages, for the admin menu's badge. */
    public function NewCount(): int
    {
        return $this->messages->Counts()['new'];
    }

    private function Present(array $m, Request $request): array
    {
        return [
            'id' => (int)$m['id'], 'name' => $m['name'], 'email' => $m['email'], 'subject' => $m['subject'], 'body' => $m['body'],
            'excerpt' => mb_strimwidth(preg_replace('/\s+/u', ' ', $m['body']), 0, 120, '…'),
            'status' => $m['status'], 'statusLabel' => ContactRepository::STATUSES[$m['status']] ?? $m['status'],
            'isNew' => $m['status'] === 'new', 'date' => Clock::Human($m['created_at']), 'time' => substr($m['created_at'], 11, 5),
            'member' => $m['user_id'] !== null, 'url' => $request->Url('/admin/messages/' . $m['id']),
        ];
    }

    // endregion

    private function Guard(Request $request): ?Response
    {
        return $this->csrf->Valid($request) ? null : Response::Text('Your session expired. Go back, reload the page and try again.', 419);
    }

    private function Gone(Request $request): Response
    {
        $this->session->Flash('warning', 'That message doesn\'t exist anymore.');
        return Response::Redirect($request->Url('/admin/messages'));
    }
}
