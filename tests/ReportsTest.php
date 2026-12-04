<?php

namespace Xepress\Tests;

use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;

/** People report comments, people, articles and pages; moderators deal with them in Admin → Reports. */
final class ReportsTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        $this->Install();
        (new SettingsRepository($this->Database()))->Save(['comments' => 'on', 'comments_moderation' => 'none']);
        $this->Boot();
    }

    protected function tearDown(): void
    {
        RateLimit::$enabled = true;
        parent::tearDown();
    }

    private function Person(string $name, string $role = Roles::MEMBER): int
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
        $this->assertSame(303, $this->Post('/signin', ['email' => self::Email($name), 'password' => self::PASSWORD])->status);
    }

    private function SignInAsOwner(): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    }

    private function Open(): int
    {
        return (int)$this->Database()->Value("SELECT COUNT(*) FROM reports WHERE status = 'open'");
    }

    public function testACommentIsReportedAndAModeratorHidesIt(): void
    {
        $this->Write('Talk');
        $this->Person('Rae Rude');
        $this->Person('Kim Kind');
        $this->Person('Mo Moderator', Roles::MODERATOR);
        $this->SignInAs('Rae Rude');
        $this->Post('/article/talk/comments', ['body' => 'You are all wrong and stupid']);
        $comment = (int)$this->Database()->Value('SELECT id FROM comments');

        // Others get a Report fold under it; the writer doesn't, and can't report their own.
        $page = $this->Get('/article/talk')->body;
        $this->assertStringNotContainsString('xp-comment-report', $page);
        $this->assertSame(422, $this->Post('/report', ['kind' => 'comment', 'id' => (string)$comment, 'reason' => 'abuse'])->status);
        $this->SignInAs('Kim Kind');
        $this->assertStringContainsString('xp-comment-report', $this->Get('/article/talk')->body);
        $this->assertSame(422, $this->Post('/report', ['kind' => 'comment', 'id' => (string)$comment, 'reason' => 'nonsense'])->status, 'a reason from the list');
        $sent = $this->Post('/report', ['kind' => 'comment', 'id' => (string)$comment, 'reason' => 'abuse', 'note' => 'Name-calling']);
        $this->assertSame(200, $sent->status);
        $this->assertStringContainsString('Thanks for telling us', self::Text($sent));
        // Sending again changes their report: one each.
        $this->Post('/report', ['kind' => 'comment', 'id' => (string)$comment, 'reason' => 'hate']);
        $this->assertSame(1, $this->Open());
        $this->assertSame('hate', $this->Database()->Value('SELECT reason FROM reports'));
        $this->assertSame(303, $this->Get('/admin/reports')->status, 'members don\'t see the admin at all');

        // The moderator sees it with who it belongs to, and hides it from the report.
        $this->SignInAs('Mo Moderator');
        $list = self::Text($this->Get('/admin/reports'));
        $this->assertStringContainsString('You are all wrong', $list);
        $this->assertStringContainsString('Hate or discrimination', $list);
        $this->assertStringContainsString('Hide the comment', $list);
        $this->assertStringContainsString('Reports (1)', $list, 'the admin menu counts things waiting');
        $this->assertMatchesRegularExpression('/Community \((\d+)\)/', $list, 'its group adds up what waits inside');
        $this->assertStringContainsString('admin-group admin-here', $this->Get('/admin/reports')->body, 'the group holding this page is marked');
        $this->Post('/admin/reports/close', ['kind' => 'comment', 'id' => (string)$comment, 'action' => 'hide', 'outcome' => 'Rule 2']);
        $this->assertSame('hidden', $this->Database()->Value('SELECT status FROM comments WHERE id = ?', [$comment]));
        $this->assertSame(0, $this->Open());
        $this->assertSame('Hide the comment: Rule 2', $this->Database()->Value('SELECT outcome FROM reports'));
        $this->assertStringContainsString('Rule 2', self::Text($this->Get('/admin/reports', ['status' => 'closed'])));
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM admin_log WHERE action = 'report.close'"));
        // A hidden comment can't be reported again.
        $this->SignInAs('Kim Kind');
        $this->assertSame(404, $this->Post('/report', ['kind' => 'comment', 'id' => (string)$comment, 'reason' => 'abuse'])->status);
    }

    public function testPagesArticlesAndPeopleAreReportedFromTheAccountMenu(): void
    {
        $this->Write('Hello');
        $author = $this->Person('Ari Author', Roles::AUTHOR);
        $this->Person('Kim Kind');

        // Visitors are asked to sign in first.
        $this->Post('/signout');
        $away = $this->Get('/report', ['on' => '/article/hello']);
        $this->assertSame(303, $away->status);
        $this->assertStringContainsString('/signin?next=', $away->headers['Location']);

        $this->SignInAs('Kim Kind');
        $this->assertStringContainsString('Report this page', self::Text($this->Get('/article/hello')));
        $form = $this->Get('/report', ['on' => '/article/hello']);
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('Hello', self::Text($form));
        $article = (int)$this->Database()->Value('SELECT id FROM articles');
        $this->Post('/report', ['kind' => 'article', 'id' => (string)$article, 'reason' => 'false']);
        $this->Post('/report', ['kind' => 'user', 'id' => (string)$author, 'reason' => 'spam']);
        $this->assertSame(404, $this->Get('/report', ['on' => '/nowhere'])->status);
        $this->assertSame(404, $this->Post('/report', ['kind' => 'page', 'id' => '999', 'reason' => 'spam'])->status);
        $this->assertSame(2, $this->Open());

        // An editor unpublishes the article from its report; the person's report is dismissed.
        $this->Person('Eda Editor', Roles::EDITOR);
        $this->SignInAs('Eda Editor');
        $this->assertStringContainsString('Unpublish the article', self::Text($this->Get('/admin/reports')));
        $this->Post('/admin/reports/close', ['kind' => 'article', 'id' => (string)$article, 'action' => 'unpublish']);
        $this->assertSame('draft', $this->Database()->Value('SELECT status FROM articles WHERE id = ?', [$article]));
        $this->Post('/admin/reports/close', ['kind' => 'user', 'id' => (string)$author, 'status' => 'dismissed']);
        $this->assertSame(0, $this->Open());
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM reports WHERE status = 'dismissed'"));

        // Authors don't deal with reports.
        $this->SignInAs('Ari Author');
        $this->assertSame(403, $this->Get('/admin/reports')->status);
    }

    public function testReportsAreRateLimited(): void
    {
        RateLimit::$enabled = true;
        $this->Write('Hello');
        $this->Person('Kim Kind');
        $this->SignInAs('Kim Kind');
        $article = (int)$this->Database()->Value('SELECT id FROM articles');
        for ($i = 0; $i < 10; $i++)
            $this->assertSame(200, $this->Post('/report', ['kind' => 'article', 'id' => (string)$article, 'reason' => 'spam'])->status);
        $this->assertSame(429, $this->Post('/report', ['kind' => 'article', 'id' => (string)$article, 'reason' => 'spam'])->status);
    }
}
