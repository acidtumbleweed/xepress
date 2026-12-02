<?php

namespace Xepress\Plugin;

/**
 * What a plugin's main class implements (plugin.json "main"). Register() runs on every request while the plugin is
 * enabled: it tells xepress what the plugin adds, through $api. Keep it quick: do real work in the callbacks.
 */
interface Plugin
{
    public function Register(Api $api): void;
}
