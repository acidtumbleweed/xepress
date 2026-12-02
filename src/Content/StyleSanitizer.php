<?php

namespace Xepress\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Keeps only allow-listed CSS properties with plain values: no url(), expression(), escapes or imports.
 */
final class StyleSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): ?array { return null; }

    public function getSupportedAttributes(): ?array { return ['style']; }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        $kept = [];
        foreach (explode(';', $value) as $declaration)
        {
            [$property, $css] = array_map('trim', explode(':', $declaration, 2)) + [1 => ''];
            $property = strtolower($property);
            if (!in_array($property, Html::STYLE_PROPERTIES, true) || $css === '')
                continue;
            if (!preg_match('/^[#\w\s.,%()\-+\/"\']+$/u', $css) || preg_match('/url\s*\(|expression|javascript|@import|\\\\/i', $css))
                continue;
            $kept[] = "$property: $css";
        }
        return $kept === [] ? null : implode('; ', $kept);
    }
}
