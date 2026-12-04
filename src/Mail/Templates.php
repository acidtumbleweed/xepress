<?php

namespace Xepress\Mail;

use Xepress\Content\Markdown;
use Xepress\Repository\SettingsRepository;

/**
 * The emails the site sends, as the owner wrote them (Admin → Email): one shared design (colours, logo, footer) and,
 * per email, a subject and a body in Markdown with {{placeholders}}. A paragraph that is only a link becomes a button.
 *
 * Stored in settings: `mail.design` and `mail.template.<key>` (JSON). Placeholder values are escaped; the owner's
 * Markdown can't add raw HTML (a "<" stays a "<"), and links only go to http(s)/mailto addresses or placeholders.
 */
final class Templates
{
    /**
     * key => what it is, who sends it (noreply | contact), the placeholders it knows, and the defaults.
     * Every template also knows {{site}} (the site's title) and {{site_url}}.
     */
    public const ALL = [
        'verify' => [
            'label' => 'Confirm your email',
            'about' => 'Sent when someone signs up or changes their email: the link proves the address is theirs.',
            'from' => 'noreply',
            'placeholders' => ['name' => 'their name', 'email' => 'the address to confirm', 'link' => 'the confirmation link', 'hours' => 'how long the link works'],
            'subject' => 'Confirm your email for {{site}}',
            'body' => "Hi {{name}},\n\nPlease confirm that **{{email}}** is your email address for {{site}}.\n\n[Confirm my email]({{link}})\n\nThe link works for {{hours}} hours. If you didn't ask for this, you can ignore this email: nothing changes.",
        ],
        'reset' => [
            'label' => 'Reset your password',
            'about' => 'Sent when someone asks for a new password ("Forgot your password?").',
            'from' => 'noreply',
            'placeholders' => ['name' => 'their name', 'link' => 'the link to choose a new password', 'minutes' => 'how long the link works'],
            'subject' => 'Reset your password for {{site}}',
            'body' => "Hi {{name}},\n\nSomeone (hopefully you) asked to reset the password for your account at {{site}}.\n\n[Choose a new password]({{link}})\n\nThe link works for {{minutes}} minutes and only once. If you didn't ask, ignore this email: your password stays the same.",
        ],
        'contact_notify' => [
            'label' => 'New contact message (to you)',
            'about' => 'Sent to the contact address when someone uses the contact form. Replying to it answers them directly; answering in Admin → Messages keeps a record.',
            'from' => 'noreply',
            'placeholders' => ['name' => 'who wrote', 'email' => 'their address', 'subject' => 'their subject', 'message' => 'what they wrote', 'link' => 'the message in the admin'],
            'subject' => '[{{site}}] {{subject}}',
            'body' => "**{{name}}** ({{email}}) wrote through the contact form:\n\n> {{message}}\n\n[Answer in the admin]({{link}})",
        ],
        'comment_notify' => [
            'label' => 'New comment (to the article\'s author)',
            'about' => 'Sent to an article\'s author when someone comments on it, or when a comment waits for their approval. Nobody hears about their own comments.',
            'from' => 'noreply',
            'placeholders' => ['name' => 'who commented', 'article' => 'the article\'s title', 'message' => 'the comment', 'status' => '"is on the article" or "is waiting for your approval"', 'link' => 'the comment (or the comments to approve)'],
            'subject' => '[{{site}}] A comment on “{{article}}”',
            'body' => "**{{name}}** commented on “{{article}}”. It {{status}}.\n\n> {{message}}\n\n[See it]({{link}})",
        ],
        'comment_reply' => [
            'label' => 'Reply to your comment',
            'about' => 'Sent to the person whose comment someone answered, once the reply is on the article. People switch these off on their account page.',
            'from' => 'noreply',
            'placeholders' => ['name' => 'who replied', 'article' => 'the article\'s title', 'message' => 'the reply', 'link' => 'the reply on the article', 'account' => 'their account page (to stop these emails)'],
            'subject' => '[{{site}}] {{name}} replied to your comment',
            'body' => "**{{name}}** replied to your comment on “{{article}}”:\n\n> {{message}}\n\n[See the reply]({{link}})\n\nDon't want these? Switch them off on [your account page]({{account}}).",
        ],
        'contact_reply' => [
            'label' => 'Answer to a contact message',
            'about' => 'Sent when someone on your team answers a message in Admin → Messages.',
            'from' => 'contact',
            'placeholders' => ['name' => 'who wrote to you', 'reply' => 'your answer', 'subject' => 'their subject', 'message' => 'what they wrote', 'staff' => 'who answered'],
            'subject' => 'Re: {{subject}}',
            'body' => "Hi {{name}},\n\n{{reply}}\n\n{{staff}}, {{site}}\n\n---\n\nYou wrote:\n\n> {{message}}",
        ],
    ];

    public const FONTS = [
        // Single quotes: these go inside style="…" attributes.
        'system' => ['Sans-serif', "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif"],
        'serif' => ['Serif', "Georgia, 'Times New Roman', serif"],
    ];

    public const DESIGN = [
        'accent' => '#0f766e',
        'background' => '#f3f4f6',
        'panel' => '#ffffff',
        'text' => '#1f2937',
        'logo' => '',
        'font' => 'system',
        'rounded' => '1',
        'footer' => 'You received this email from {{site}} ({{site_url}}).',
    ];

    public function __construct(private readonly SettingsRepository $settings) {}

    public function Design(): array
    {
        return self::CleanDesign(json_decode($this->settings->Get('mail.design') ?: '[]', true));
    }

    public function SaveDesign(array $form): array
    {
        $design = self::CleanDesign($form);
        $this->settings->Save(['mail.design' => json_encode($design, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        return $design;
    }

    /** @return array{subject: string, body: string, customised: bool} */
    public function Template(string $key): array
    {
        $default = self::ALL[$key] ?? throw new \InvalidArgumentException("No email template \"$key\".");
        $saved = json_decode($this->settings->Get("mail.template.$key") ?: '[]', true);
        $saved = is_array($saved) ? $saved : [];
        return [
            'subject' => is_string($saved['subject'] ?? null) && $saved['subject'] !== '' ? $saved['subject'] : $default['subject'],
            'body' => is_string($saved['body'] ?? null) && $saved['body'] !== '' ? $saved['body'] : $default['body'],
            'customised' => $saved !== [],
        ];
    }

    public function SaveTemplate(string $key, string $subject, string $body): void
    {
        if (!isset(self::ALL[$key]))
            throw new \InvalidArgumentException("No email template \"$key\".");
        $subject = mb_substr(trim((string)preg_replace('/[\r\n]+/', ' ', $subject)), 0, 200);
        $body = mb_substr(str_replace("\r\n", "\n", $body), 0, 10000);
        $this->settings->Save(["mail.template.$key" => json_encode(['subject' => $subject, 'body' => $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    public function ResetTemplate(string $key): void
    {
        $this->settings->Save(["mail.template.$key" => '']);
    }

    /**
     * An email ready to send: subject, HTML (the design around the body) and plain text.
     *
     * @param array<string, scalar> $values placeholder => value (site and site_url are filled in by the caller)
     * @param array{subject: string, body: string}|null $template a draft to preview instead of the saved one
     * @return array{subject: string, html: string, text: string}
     */
    public function Render(string $key, array $values, ?array $template = null, ?array $design = null): array
    {
        $template ??= $this->Template($key);
        $design ??= $this->Design();
        $values = array_map(fn($v) => (string)$v, $values);

        $subject = trim((string)preg_replace('/[\r\n]+/', ' ', self::Fill($template['subject'], $values)));
        $text = self::Fill($template['body'], $values);
        $bodyHtml = self::BodyHtml($template['body'], $values, $design);
        $footer = self::Fill($design['footer'], $values);
        return [
            'subject' => $subject,
            'html' => self::Layout($bodyHtml, $design, $subject, self::BodyHtml($design['footer'], $values, $design, true), $values['site'] ?? ''),
            'text' => self::PlainText($text) . ($footer === '' ? '' : "\n\n--\n" . self::PlainText($footer)),
        ];
    }

    /** Sample values for previews and test sends. */
    public static function Samples(string $key, string $site, string $siteUrl): array
    {
        $samples = [
            'name' => 'Sam Example', 'email' => 'sam@example.com', 'link' => $siteUrl . '/example-link', 'hours' => '48', 'minutes' => '60',
            'subject' => 'A question about your site', 'message' => "Hello! I wanted to ask about your latest article.\nThanks!",
            'reply' => "Thanks for writing! Here's the answer to your question.", 'staff' => 'Ada',
            'article' => 'Our first article', 'status' => 'is on the article', 'account' => $siteUrl . '/account',
        ];
        return array_intersect_key($samples, self::ALL[$key]['placeholders']) + ['site' => $site, 'site_url' => $siteUrl];
    }

    // region Drawing

    private static function Fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn(array $m) => $values[$m[1]] ?? $m[0], $text);
    }

    /**
     * The owner's Markdown with values put in: the placeholders become markers first, so values are escaped and never
     * read as Markdown; raw HTML in the owner's text stays text.
     */
    private static function BodyHtml(string $markdown, array $values, array $design, bool $small = false): string
    {
        $marks = [];
        $source = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $m) use ($values, &$marks) {
            if (!array_key_exists($m[1], $values))
                return $m[0];
            $mark = 'XPMARK' . count($marks) . 'X';
            $marks[$mark] = $values[$m[1]];
            return $mark;
        }, str_replace('<', '&lt;', $markdown));
        $html = Markdown::ToHtml($source);
        // Links only to the web, email, or a placeholder (whose value is checked below).
        $html = preg_replace_callback('/href="([^"]*)"/', function (array $m) use ($marks) {
            $url = html_entity_decode($m[1], ENT_QUOTES);
            $url = strtr($url, $marks);
            return preg_match('#^(https?://|mailto:)#i', $url) ? 'href="' . htmlspecialchars($url, ENT_QUOTES) . '"' : 'href="#"';
        }, $html);
        $html = preg_replace_callback('/src="([^"]*)"/', function (array $m) use ($marks) {
            $url = strtr(html_entity_decode($m[1], ENT_QUOTES), $marks);
            return preg_match('#^https?://#i', $url) ? 'src="' . htmlspecialchars($url, ENT_QUOTES) . '"' : 'src=""';
        }, $html);
        // Values: escaped, with their own line breaks kept.
        foreach ($marks as $mark => $value)
            $html = str_replace($mark, nl2br(htmlspecialchars($value, ENT_QUOTES), false), $html);
        return self::Inline($html, $design, $small);
    }

    /** Email clients ignore stylesheets: the styles go on each tag. A paragraph that's only a link is a button. */
    private static function Inline(string $html, array $design, bool $small): string
    {
        $radius = $design['rounded'] === '1' ? '6px' : '0';
        $accent = $design['accent'];
        $html = preg_replace_callback('#<p>\s*<a href="([^"]*)"[^>]*>(.*?)</a>\s*</p>#s', fn(array $m) =>
            '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0"><tr><td style="border-radius:' . $radius . ';background:' . $accent . '">'
            // style before href: the links' own colour (below) must not land on a button too.
            . '<a style="display:inline-block;padding:12px 22px;font-weight:600;color:' . self::OnAccent($accent) . ';text-decoration:none;border-radius:' . $radius . '" href="' . $m[1] . '">' . $m[2] . '</a></td></tr></table>', $html);
        $size = $small ? '13px' : '16px';
        $styles = [
            'p' => "margin:0 0 16px;font-size:$size;line-height:1.6",
            'h1' => 'margin:0 0 16px;font-size:24px;line-height:1.3',
            'h2' => 'margin:24px 0 12px;font-size:20px;line-height:1.3',
            'h3' => 'margin:20px 0 10px;font-size:17px',
            'ul' => "margin:0 0 16px;padding-left:24px;font-size:$size;line-height:1.6",
            'ol' => "margin:0 0 16px;padding-left:24px;font-size:$size;line-height:1.6",
            'blockquote' => 'margin:0 0 16px;padding:8px 16px;border-left:3px solid ' . $accent . ';color:#4b5563',
            'hr' => 'border:0;border-top:1px solid #e5e7eb;margin:24px 0',
            'code' => 'font-family:Menlo,Consolas,monospace;font-size:90%',
            'img' => 'max-width:100%;height:auto',
        ];
        foreach ($styles as $tag => $style)
            $html = preg_replace('#<' . $tag . '(\s|>|/)#', '<' . $tag . ' style="' . $style . '"$1', $html);
        return preg_replace('#<a href=#', '<a style="color:' . $accent . '" href=', $html);
    }

    private static function Layout(string $body, array $design, string $title, string $footer, string $site): string
    {
        $font = self::FONTS[$design['font']][1];
        $radius = $design['rounded'] === '1' ? '10px' : '0';
        $logo = $design['logo'] !== ''
            ? '<img src="' . htmlspecialchars($design['logo'], ENT_QUOTES) . '" alt="' . htmlspecialchars($site, ENT_QUOTES) . '" style="max-height:48px;max-width:240px">'
            : '<span style="font-size:20px;font-weight:700;color:' . $design['text'] . '">' . htmlspecialchars($site, ENT_QUOTES) . '</span>';
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="color-scheme" content="light"><title>' . $e($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:' . $design['background'] . '">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:' . $design['background'] . '"><tr><td align="center" style="padding:32px 16px">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px">'
            . '<tr><td style="padding:0 8px 20px;font-family:' . $font . '">' . $logo . '</td></tr>'
            . '<tr><td style="background:' . $design['panel'] . ';border-radius:' . $radius . ';padding:32px;font-family:' . $font . ';color:' . $design['text'] . '">' . $body . '</td></tr>'
            . '<tr><td style="padding:20px 8px;font-family:' . $font . ';color:#6b7280">' . $footer . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /** Markdown, read as plain text: links as "text: url", emphasis marks gone. */
    private static function PlainText(string $markdown): string
    {
        $text = preg_replace('/\[([^\]]+)\]\(([^)\s]+)[^)]*\)/', '$1: $2', $markdown);
        $text = preg_replace('/(\*\*|__)(.+?)\1/', '$2', $text);
        return trim(str_replace("\r\n", "\n", $text));
    }

    /** Black or white, whichever reads on the accent colour. */
    private static function OnAccent(string $hex): string
    {
        [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#111111' : '#ffffff';
    }

    // endregion

    public static function CleanDesign(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $design = self::DESIGN;
        foreach (['accent', 'background', 'panel', 'text'] as $colour)
            if (is_string($raw[$colour] ?? null) && preg_match('/^#[0-9a-f]{6}$/i', $raw[$colour]))
                $design[$colour] = strtolower($raw[$colour]);
        if (is_string($raw['logo'] ?? null) && ($raw['logo'] === '' || preg_match('#^https?://[^\s"<>]+$#i', $raw['logo'])))
            $design['logo'] = $raw['logo'];
        if (isset(self::FONTS[$raw['font'] ?? '']))
            $design['font'] = $raw['font'];
        if (isset($raw['rounded']))
            $design['rounded'] = in_array($raw['rounded'], ['1', 1, true, 'on'], true) ? '1' : '0';
        if (is_string($raw['footer'] ?? null))
            $design['footer'] = mb_substr(str_replace("\r\n", "\n", $raw['footer']), 0, 1000);
        return $design;
    }
}
