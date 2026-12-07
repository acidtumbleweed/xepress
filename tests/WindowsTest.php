<?php

namespace Xepress\Tests;

/** Several windows: links that open their own, a save another window made in between, and the note saves leave. */
final class WindowsTest extends TestCase
{
    public function testASaveFromAnotherWindowIsNotQuietlyReplaced(): void
    {
        $this->Install();
        $id = $this->Write('First', 'One.');
        $opened = $this->Database()->Value('SELECT updated_at FROM articles WHERE id = ?', [$id]);
        $editor = $this->Get("/admin/articles/$id/edit")->body;
        $this->assertStringContainsString('name="opened_at" value="' . $opened . '"', $editor);
        $this->assertStringContainsString('data-xp-item="article:' . $id . '"', $editor);
        $this->assertStringContainsString('data-window="read-article:' . $id . '"', $editor);

        // Another window saves later.
        $this->Database()->Run('UPDATE articles SET updated_at = ?, title = ? WHERE id = ?', ['2099-01-01 00:00:00', 'From the other window', $id]);
        $refused = $this->Post("/admin/articles/$id", ['title' => 'Mine', 'body' => 'Two.', 'action' => 'save', 'opened_at' => $opened]);
        $this->assertSame(422, $refused->status);
        $this->assertStringContainsString('was saved somewhere else', self::Text($refused));
        $this->assertStringContainsString('name="opened_at" value="2099-01-01 00:00:00"', $refused->body, 'saving again is deliberate');
        $this->assertSame('From the other window', $this->Database()->Value('SELECT title FROM articles WHERE id = ?', [$id]));

        $saved = $this->Post("/admin/articles/$id", ['title' => 'Mine', 'body' => 'Two.', 'action' => 'save', 'opened_at' => '2099-01-01 00:00:00']);
        $this->assertSame(303, $saved->status);
        $this->assertSame('Mine', $this->Database()->Value('SELECT title FROM articles WHERE id = ?', [$id]));
        // The editor that opens next announces the save once (windows.js sends it to the other windows).
        $after = $this->Get("/admin/articles/$id/edit")->body;
        $this->assertMatchesRegularExpression('#data-xp-saved="\{&quot;kind&quot;:&quot;article&quot;,&quot;id&quot;:' . $id . ',&quot;urls&quot;:\[&quot;/site/article/mine&quot;#', $after);
        $this->assertStringNotContainsString('data-xp-saved', $this->Get("/admin/articles/$id/edit")->body);

        // A form without the field (an older page) still saves.
        $this->assertSame(303, $this->Post("/admin/articles/$id", ['title' => 'Mine', 'body' => 'Three.', 'action' => 'save'])->status);
    }

    public function testPagesToo(): void
    {
        $this->Install();
        $this->Post('/admin/pages', ['title' => 'About', 'body' => 'Hi.', 'action' => 'publish']);
        $id = (int)$this->Database()->Value('SELECT id FROM pages');
        $this->assertStringContainsString('data-window="edit-page-' . $id . '"', $this->Get('/admin/pages')->body);
        $this->Database()->Run('UPDATE pages SET updated_at = ? WHERE id = ?', ['2099-01-01 00:00:00', $id]);
        $refused = $this->Post("/admin/pages/$id", ['title' => 'About', 'body' => 'Mine.', 'action' => 'publish', 'opened_at' => '2020-01-01 00:00:00']);
        $this->assertSame(422, $refused->status);
        $this->assertStringContainsString('This page was saved somewhere else', self::Text($refused));
    }

    public function testListsAndSitePagesOpenWindows(): void
    {
        $this->Install();
        $id = $this->Write('Hello');
        $this->assertStringContainsString('data-window="edit-article-' . $id . '"', $this->Get('/admin')->body);
        $page = $this->Get('/article/hello')->body;
        $this->assertStringContainsString('/assets/windows.js', $page);
        $this->assertStringContainsString('data-window="edit-article-' . $id . '"', $page, 'the theme\'s edit link');
    }
}
