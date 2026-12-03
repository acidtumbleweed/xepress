<?php

namespace Xepress\View;

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Variable\Variables\HtmlVariable;
use Xepress\Http\Response;

/**
 * Renders compiled phpxe pages (build/<page>.php) with the site-wide globals plus each page's own variables.
 */
final class View
{
    private ?AssemblyLoader $loader = null;

    /**
     * @param array<string, mixed> $globals Available to every page and component: {site[title]}, {base}, {user?}...
     */
    public function __construct(
        private readonly string $buildDirectory,
        private array $globals = []
    ) {}

    /** The same view (and globals) rendering pages from another build folder: a theme's build/themes/<slug>. */
    public function ForBuild(string $buildDirectory): self
    {
        return new self($buildDirectory, $this->globals);
    }

    public function Share(string $name, mixed $value): self
    {
        $this->globals[$name] = $value;
        return $this;
    }

    public function Render(string $page, array $variables = [], int $status = 200): Response
    {
        $start = hrtime(true);
        // A screen added by newer code than the last build (pulled or copied without `php bin/xepress build`).
        if (!is_file("$this->buildDirectory/$page.php"))
            throw new NotBuilt($page);
        $this->loader ??= new AssemblyLoader($this->buildDirectory);

        $ctx = $this->loader->Context($page);
        foreach ($variables + $this->globals as $name => $value)   // page variables win over globals
            $ctx->Set($name, $value);

        $html = $ctx->Render();
        $ms = (hrtime(true) - $start) / 1e6;

        return Response::Html($html . sprintf("\n<!-- rendered by phpxe in %.2f ms -->\n", $ms), $status);
    }

    /** Trusted HTML (cleaned article content) that templates print without escaping. */
    public static function Html(string $html): HtmlVariable
    {
        return new HtmlVariable($html);
    }
}
