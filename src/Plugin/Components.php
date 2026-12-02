<?php

namespace Xepress\Plugin;

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Xepress\Http\Request;
use Xepress\Theme\Fields;

/**
 * Draws plugin components with a theme's build (where the enabled plugins' components are compiled): the values an
 * owner chose are checked against the component's fields, the plugin's data callback adds its own, and anything that
 * goes wrong draws nothing rather than stopping the page.
 */
final class Components
{
    private ?AssemblyLoader $loader = null;
    private int $count = 0;

    public function __construct(
        private readonly Registry $registry,
        private readonly string $buildDirectory,
        private readonly Request $request,
    ) {}

    /** @param array<string, mixed> $values what the owner chose (unchecked) */
    public function Render(string $key, array $values): string
    {
        $component = $this->registry->Component($key);
        if ($component === null)
            return '';
        try
        {
            $variables = [];
            foreach ($component['fields'] as $field)
                $variables[$field['key']] = Fields::Clean($field, $values[$field['key']] ?? null);
            if ($component['data'] !== null)
                $variables = (array)($component['data'])($variables) + $variables;
            $plugin = $this->registry->plugins[$component['slug']] ?? null;
            $variables['id'] = $component['template'] . '-' . (++$this->count);
            $variables['plugin'] = [
                'slug' => $component['slug'],
                'assets' => $plugin === null ? '' : $this->request->Url("/plugin/{$component['slug']}/" . Plugins::AssetVersion($plugin)),
            ];
            $this->loader ??= new AssemblyLoader($this->buildDirectory);
            $context = $this->loader->Context('com/' . $component['template']);
            foreach ($variables as $name => $value)
                $context->Set($name, $value);
            return $context->Render();
        }
        catch (\Throwable $e)
        {
            error_log("xepress: the component $key failed: " . $e->getMessage());
            return "<!-- $key could not be shown -->";
        }
    }
}
