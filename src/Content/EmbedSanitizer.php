<?php

namespace Xepress\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * iframes may only point at known video players.
 */
final class EmbedSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): ?array { return ['iframe']; }

    public function getSupportedAttributes(): ?array { return ['src']; }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        // Protocol-relative embeds (//www.youtube.com/...) are normal in pasted code.
        $url = str_starts_with($value, '//') ? "https:$value" : $value;
        foreach (Html::EMBED_PREFIXES as $prefix)
            if (str_starts_with($url, $prefix) && !preg_match('/[\s"<>]/', $url))
                return $url;
        return null;
    }
}
