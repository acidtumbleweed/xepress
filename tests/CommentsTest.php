<?php

namespace Xepress\Tests;

use Xepress\Mail\Mailer;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\RateLimit;

/** Comments on articles (posting, replies, moderation, closing) and author pages. */
final class CommentsTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        Mailer::$outbox = [];
        $this->Install();
    }

    protected function tearDown(): void
    {
        RateLimit::$enabled = true;
        Mailer::$outbox = null;
        parent::tearDown();
    }

    private function Person(string $name, string $role = 'member'): int
    {
        return (new UserRepository($this->Database()))->Create($name, self::Email($name), self::PASSWORD, $role);
    }

    private static function Email(string $name): string
    {
        return strtolower(str_replace(' ', '.', $name)) . '@example.com';
    }

    private function SignInAs(string $name): void
    {
        $this->Post('/signout');
        $response = $this->Post('/signin', ['email' => self::Email($name), 'password' => self::PASSWORD]);
        $this->assertSame(303, $response->status, self::Text($response));
    }

    private function SignInAsOwner(): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    }

    private function Comments(string $on = 'on', string $moderation = 'none'): void
    {
        (new SettingsRepository($this->Database()))->Save(['comments' => $on, 'comments_moderation' => $moderation]);
        $this->Boot();
    }

    private function Comment(string $slug, string $body, array $extra = []): \Xepress\Http\Response
    {
        return $this->Post("/article/$slug/comments", ['body' => $body] + $extra);
    }

    private function StatusOf(int $id): string
    {
        return (string)$this->Database()->Value('SELECT status FROM comments WHERE id = ?', [$id]);
    }

    private static function IdFrom(\Xepress\Http\Response $response): int
    {
        preg_match('/#comment-(\d+)$/', $response->headers['Location'] ?? '', $m);
        return (int)($m[1] ?? 0);
    }

    public function testCommentsAreOffUntilTurnedOn(): void
    {
        $this->SignInAsOwner();
        $this->Write('Hello');
        $this->assertStringNotContainsString('xp-comments', $this->Get('/article/hello')->body);
        $this->Person('Mo Member');
        $this->SignInAs('Mo Member');
        $this->Comment('hello', 'Nice!');
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));

        $this->Comments();
        $page = $this->Get('/article/hello')->body;
        $this->assertStringContainsString('id="comments"', $page);
        $this->assertStringContainsString('Add a comment', $page);
    }

    public function testMembersCommentAndReplyAndTheTextIsEscaped(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $this->Write('Hello');
        $this->Person('Mo Member');
        $this->SignInAs('Mo Member');

        $response = $this->Comment('hello', "<script>alert(1)</script>\n\nSecond paragraph");
        $this->assertSame(303, $response->status);
        $id = self::IdFrom($response);
        $this->assertSame('visible', $this->StatusOf($id));
        $page = $this->Get('/article/hello')->body;
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringContainsString('<p>Second paragraph</p>', $page);
        $this->assertStringContainsString('1 comment', $page);

        // A reply to a reply answers the same top comment: one level only.
        $reply = self::IdFrom($this->Comment('hello', 'A reply', ['parent' => (string)$id]));
        $deeper = self::IdFrom($this->Comment('hello', 'A deeper reply', ['parent' => (string)$reply]));
        $this->assertSame($id, (int)$this->Database()->Value('SELECT parent_id FROM comments WHERE id = ?', [$deeper]));
        $this->assertStringContainsString('xp-comment-replies', $this->Get('/article/hello')->body);

        // The count shows on lists too.
        $this->assertStringContainsString('3 comments', $this->Get('/')->body);
    }

    public function testVisitorsAreAskedToSignInAndCantPost(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $this->Write('Hello');
        $this->Post('/signout');
        $page = $this->Get('/article/hello')->body;
        $this->assertStringContainsString('to comment', $page);
        $this->assertStringNotContainsString('Add a comment', $page);
        $response = $this->Comment('hello', 'Spam');
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('/signin', $response->headers['Location']);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
    }

    public function testAFirstCommentWaitsAndTheAuthorApprovesIt(): void
    {
        $this->Comments('on', 'first');
        $this->Person('Ari Author', 'author');
        $this->SignInAs('Ari Author');
        $this->Write('Mine');
        $this->SignInAsOwner();
        $this->Write('Theirs');
        $this->Person('Mo Member');
        $this->SignInAs('Mo Member');

        $first = self::IdFrom($this->Comment('mine', 'First words'));
        $this->assertSame('pending', $this->StatusOf($first));
        $this->assertStringContainsString('Waiting for approval', $this->Get('/article/mine')->body, 'The writer sees theirs, marked.');
        $other = self::IdFrom($this->Comment('theirs', 'On the owner\'s article'));
        $this->Post('/signout');
        $this->assertStringNotContainsString('First words', $this->Get('/article/mine')->body, 'Nobody else does.');

        // The author moderates comments on their own article only.
        $this->SignInAs('Ari Author');
        $list = $this->Get('/admin/comments', ['status' => 'pending'])->body;
        $this->assertStringContainsString('First words', $list);
        $this->assertStringNotContainsString('On the owner', $list);
        $this->assertSame(404, $this->Post("/admin/comments/$other/status", ['status' => 'visible'])->status);
        $this->assertSame(303, $this->Post("/admin/comments/$first/status", ['status' => 'visible'])->status);
        $this->assertSame('visible', $this->StatusOf($first));
        $this->assertSame('pending', $this->StatusOf($other));

        // Once one is shown, the rest are too.
        $this->SignInAs('Mo Member');
        $this->assertSame('visible', $this->StatusOf(self::IdFrom($this->Comment('mine', 'Second words'))));
    }

    public function testEveryCommentWaitsExceptThoseOfPeopleWhoApprove(): void
    {
        $this->Comments('on', 'all');
        $this->SignInAsOwner();
        $this->Write('Hello');
        $this->assertSame('visible', $this->StatusOf(self::IdFrom($this->Comment('hello', 'From the owner'))));
        $this->Person('Mo Member');
        $this->SignInAs('Mo Member');
        $this->Comment('hello', 'One');
        $this->SignInAsOwner();
        $this->Comment('hello', 'Two');
        $this->SignInAs('Mo Member');
        $this->assertSame('pending', $this->StatusOf(self::IdFrom($this->Comment('hello', 'Three'))));
    }

    public function testClosedArticlesKeepTheirCommentsButTakeNoMore(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $id = $this->Write('Hello');
        $this->Comment('hello', 'Before closing');
        $this->Post("/admin/articles/$id", ['title' => 'Hello', 'body' => 'Body text.', 'action' => 'publish', 'comments_shown' => '1']);
        $this->assertSame(1, (int)$this->Database()->Value('SELECT comments_closed FROM articles WHERE id = ?', [$id]));
        $page = $this->Get('/article/hello')->body;
        $this->assertStringContainsString('Before closing', $page);
        $this->assertStringContainsString('Comments are closed', $page);
        $this->Comment('hello', 'After closing');
        $this->assertSame(1, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
    }

    public function testPeopleDeleteTheirOwnButNotOthers(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $this->Write('Hello');
        $this->Person('Mo Member');
        $this->Person('Bo Member');
        $this->SignInAs('Mo Member');
        $mine = self::IdFrom($this->Comment('hello', 'Mine'));
        $this->SignInAs('Bo Member');
        $this->assertSame(404, $this->Post("/comments/$mine/delete")->status);
        $this->assertStringNotContainsString("/comments/$mine/delete", $this->Get('/article/hello')->body);
        $this->SignInAs('Mo Member');
        $this->assertSame(303, $this->Post("/comments/$mine/delete")->status);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
    }

    public function testDeletingAnArticleOrATopCommentTakesTheReplies(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $id = $this->Write('Hello');
        $top = self::IdFrom($this->Comment('hello', 'Top'));
        $this->Comment('hello', 'Reply', ['parent' => (string)$top]);
        $this->Post("/comments/$top/delete");
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
        $this->Comment('hello', 'Again');
        $this->Post("/admin/articles/$id/delete");
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
    }

    public function testMembersCantOpenTheModerationScreen(): void
    {
        $this->Person('Mo Member');
        $this->Person('Cy Contributor', 'contributor');
        $this->SignInAs('Cy Contributor');
        $this->assertSame(403, $this->Get('/admin/comments')->status);
        $this->SignInAs('Mo Member');
        $this->assertNotSame(200, $this->Get('/admin/comments')->status);
    }

    public function testNoCommentsOnArticlesYouCantSee(): void
    {
        $this->Comments();
        $this->SignInAsOwner();
        $this->Write('Staff only', 'Secret.', 'publish', ['visibility' => 'editor']);
        $this->Person('Mo Member');
        $this->SignInAs('Mo Member');
        $this->assertSame(404, $this->Comment('staff-only', 'Let me in')->status);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
    }

    private function MailOn(): void
    {
        $config = require "$this->storage/config.php";
        $config['url'] = 'https://example.test';
        $config['mail'] = ['transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl', 'username' => 'n@example.test', 'password' => 'x',
            'noreply' => ['address' => 'noreply@example.test', 'name' => ''], 'contact' => ['address' => 'contact@example.test', 'name' => '']];
        file_put_contents("$this->storage/config.php", "<?php\n\nreturn " . var_export($config, true) . ";\n");
    }

    public function testTheArticlesAuthorHearsAboutComments(): void
    {
        $this->MailOn();
        $this->Comments('on', 'first');
        (new UserRepository($this->Database()))->Verified($this->Person('Ari Author', 'author'));
        $this->SignInAs('Ari Author');
        $this->Write('Mine');
        $this->Comment('mine', 'My own');
        $this->assertSame([], Mailer::$outbox, 'Nobody hears about their own comments.');

        // Unconfirmed addresses can't comment while the site sends email.
        $member = $this->Person('Mo Member');
        $this->SignInAs('Mo Member');
        $this->Comment('mine', 'Too soon');
        $this->assertSame(1, (int)$this->Database()->Value('SELECT COUNT(*) FROM comments'));
        (new UserRepository($this->Database()))->Verified($member);
        $this->SignInAs('Mo Member');
        $this->Comment('mine', 'Hello there');
        $mail = end(Mailer::$outbox);
        $this->assertSame('ari.author@example.com', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('waiting for your approval', (string)$mail->getTextBody());
        $this->assertStringContainsString('https://example.test/site/admin/comments', (string)$mail->getTextBody());
    }

    /** @return list<string> who got a reply email since the outbox was emptied */
    private static function RepliedTo(): array
    {
        return array_values(array_map(fn($m) => $m->getTo()[0]->getAddress(),
            array_filter(Mailer::$outbox, fn($m) => str_contains((string)$m->getSubject(), 'replied to your comment'))));
    }

    public function testPeopleHearWhenSomeoneRepliesToTheirComment(): void
    {
        $this->MailOn();
        $this->Comments('on', 'none');
        $users = new UserRepository($this->Database());
        foreach (['Mo Member', 'Rae Reader', 'Cy Commenter'] as $name)
            $users->Verified($this->Person($name));
        $this->SignInAsOwner();
        $this->Write('Talk');

        $this->SignInAs('Mo Member');
        $top = self::IdFrom($this->Comment('talk', 'First!'));
        $this->SignInAs('Rae Reader');
        Mailer::$outbox = [];
        $reply = self::IdFrom($this->Comment('talk', 'Welcome', ['parent' => (string)$top]));
        $this->assertSame(['mo.member@example.com'], self::RepliedTo());
        $mail = end(Mailer::$outbox);
        $this->assertStringContainsString('Rae Reader', (string)$mail->getSubject());
        $this->assertStringContainsString('Welcome', (string)$mail->getTextBody());
        $this->assertStringContainsString("https://example.test/site/article/talk#comment-", (string)$mail->getTextBody());
        $this->assertStringContainsString('https://example.test/site/account', (string)$mail->getTextBody());

        // A reply to a reply: both the reply's writer and the top comment's hear; nobody hears about their own.
        $this->SignInAs('Cy Commenter');
        Mailer::$outbox = [];
        $this->Comment('talk', 'Agreed', ['parent' => (string)$reply]);
        $replied = self::RepliedTo();
        sort($replied);
        $this->assertSame(['mo.member@example.com', 'rae.reader@example.com'], $replied);
        $this->SignInAs('Mo Member');
        Mailer::$outbox = [];
        $this->Comment('talk', 'Thanks all', ['parent' => (string)$top]);
        $this->assertSame([], self::RepliedTo());

        // Switched off on the account page.
        $this->SignInAs('Rae Reader');
        $this->assertStringContainsString('Email me when someone replies', self::Text($this->Get('/account')));
        $this->Post('/account', ['name' => 'Rae Reader', 'email' => 'rae.reader@example.com', 'email_choices' => '1']);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT reply_emails FROM users WHERE email = ?', ['rae.reader@example.com']));
        $this->SignInAs('Cy Commenter');
        Mailer::$outbox = [];
        $this->Comment('talk', 'Me again', ['parent' => (string)$reply]);
        $this->assertSame(['mo.member@example.com'], self::RepliedTo());

        // A reply that waits for approval is sent once it's approved.
        $this->Comments('on', 'all');
        $this->SignInAs('Cy Commenter');
        Mailer::$outbox = [];
        $waiting = self::IdFrom($this->Comment('talk', 'Held back', ['parent' => (string)$top]));
        $this->assertSame('pending', $this->StatusOf($waiting));
        $this->assertSame([], self::RepliedTo());
        $this->SignInAsOwner();
        $this->Post("/admin/comments/$waiting/status", ['status' => 'visible']);
        $this->assertSame('visible', $this->StatusOf($waiting));
        $this->assertSame(['mo.member@example.com'], self::RepliedTo());
    }

    public function testAuthorPagesListTheirArticles(): void
    {
        $this->Comments();
        $ari = $this->Person('Ari Author', 'author');
        (new UserRepository($this->Database()))->Update($ari, ['bio' => "Writes <b>things</b>.", 'website' => 'javascript:alert(1)']);
        $this->SignInAs('Ari Author');
        $this->Write('First story');
        $this->Write('Members story', 'Body.', 'publish', ['visibility' => 'member']);
        $this->Post('/signout');

        $page = $this->Get('/author/ari-author');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Ari Author', $page->body);
        $this->assertStringContainsString('Writes &lt;b&gt;things&lt;/b&gt;.', $page->body);
        $this->assertStringNotContainsString('javascript:', $page->body);
        $this->assertStringContainsString('First story', $page->body);
        $this->assertStringNotContainsString('Members story', $page->body, 'Only what the viewer may see.');
        $this->assertStringContainsString('href="/site/author/ari-author"', $this->Get('/article/first-story')->body, 'The byline links to it.');

        // Members without articles have no page; nobody unknown does either.
        $this->Person('Mo Member');
        $this->assertSame(404, $this->Get('/author/mo-member')->status);
        $this->assertSame(404, $this->Get('/author/nobody')->status);
    }
}
