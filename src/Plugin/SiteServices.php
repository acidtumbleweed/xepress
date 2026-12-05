<?php

namespace Xepress\Plugin;

/**
 * What App lends the plugins' Api for things that need the site itself: drawing a page in the theme, the 404 page,
 * the CSRF token, where uploads go. Kept in one object so Api's constructor doesn't keep growing.
 */
final class SiteServices
{
    public function __construct(
        /** fn(PluginInfo $plugin, string $title, string $view, array $variables, array $options): Response */
        public readonly \Closure $page,
        /** fn(): Response, the site's "not found" page */
        public readonly \Closure $notFound,
        public readonly \Xepress\Security\Csrf $csrf,
        /** the uploads folder (public/uploads) and whether files come from a real request (false in tests) */
        public readonly string $uploads,
        public readonly bool $realUploads,
        public readonly ?\Xepress\Storage\Quota $quota,
        /** fn(string $slug): bool, whether a page already has this address */
        public readonly \Closure $pageExists,
    ) {}
}
