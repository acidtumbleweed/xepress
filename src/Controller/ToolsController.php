<?php

namespace Xepress\Controller;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Security\Auth;
use Xepress\Security\CodeGate;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * Admin → Tools: xepress's commands (bin/xepress) from the browser. They run as the web server's user, in this
 * request, with a fixed list of commands: nothing typed here reaches a shell.
 */
final class ToolsController
{
    public function __construct(
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly CodeGate $gate,
    ) {}

    public function Index(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;

        $run = $this->session->Get('_tool_run');
        $this->session->Remove('_tool_run');

        $commands = [];
        foreach (Commands::All() as $name => $info)
        {
            // Updating and making sub-sites happen on the main site.
            if ($this->config->IsSub() && (str_starts_with($name, 'update ') || str_starts_with($name, 'site ')))
                continue;
            $commands[] = $info + [
                'name' => $name,
                'cli' => Commands::CommandLine($name, $this->config->SiteName()),
                'ran' => is_array($run) && $run['name'] === $name,
                'note' => $info['note'] ?? 'Changes files that belong in git: run it on your development copy.',
            ];
        }

        $checks = [];
        foreach ([$this->config->storage, $this->config->Uploads(), $this->config->Build(), $this->config->root . '/public/plugins', $this->config->storage . '/themes'] as $dir)
        {
            $label = (str_starts_with($dir, $this->config->root . '/') ? substr($dir, strlen($this->config->root) + 1) : $dir) . '/';
            $exists = is_dir($dir);
            $checks[] = [
                'label' => $label,
                'path' => $dir,
                'ok' => $exists ? is_writable($dir) : is_writable(dirname($dir)),
                'note' => $exists ? '' : '(created when needed)',
            ];
        }

        return $this->view->Render('admin/tools', [
            'commands' => $commands,
            'run' => is_array($run) ? $run : null,
            'action' => $request->Url('/admin/tools'),
            'contentUrl' => $request->Url('/admin/tools/content'),
            'updatesUrl' => $request->Url('/admin/tools/updates'),
            'storageUrl' => $request->Url('/admin/tools/storage'),
            'canStorage' => $this->auth->Can('storage'),
            'storageMeter' => $this->auth->Can('storage') ? (new \Xepress\Storage\Quota($this->config))->Meter() : null,
            'canUpdate' => $this->auth->Can('updates') && !$this->config->IsSub(),
            'version' => \Xepress\Config::VERSION,
            'updateAvailable' => $this->auth->Can('updates') && !$this->config->IsSub() && \Xepress\Update\Updater::For($this->config)->Available(),
            'checks' => $checks,
            'allWritable' => !in_array(false, array_column($checks, 'ok'), true),
            'runAs' => Commands::User(),
            'php' => PHP_VERSION,
            'root' => $this->config->root,
            'codeEnabled' => $this->gate->Enabled(),
            'log' => array_map(fn(array $row) => [
                'what' => \Xepress\Repository\AdminLog::LABELS[$row['action']] ?? $row['action'],
                'warn' => in_array($row['action'], ['confirm.failed', 'code.refused'], true),
                'subject' => $row['subject'],
                'detail' => $row['detail'],
                'who' => $row['user'] ?? '',
                'when' => \Xepress\Database\Clock::Human($row['created_at']) . ' ' . substr($row['created_at'], 11, 5) . ' UTC',
                'ip' => $row['ip'],
            ], $this->gate->Recent(30)),
        ]);
    }

    public function Run(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;

        $name = $request->Input('command');
        $info = Commands::All()[$name] ?? null;
        if ($info === null || !$info['web'])
        {
            $this->session->Flash('warning', 'That command can only be run on the command line.');
            return Response::Redirect($request->Url('/admin/tools'));
        }

        @set_time_limit(300);
        $lines = [];
        $start = hrtime(true);
        $code = (new Commands($this->config))->Run($name, [], function (string $line) use (&$lines) { $lines[] = $line; });
        $this->session->Set('_tool_run', [
            'name' => $name,
            'title' => $info['title'],
            'ok' => $code === 0,
            'class' => $code === 0 ? 'is-success' : 'is-danger',
            'output' => implode("\n", $lines),
            'ms' => (int)((hrtime(true) - $start) / 1e6),
            'at' => gmdate('H:i:s') . ' UTC',
        ]);
        return Response::Redirect($request->Url('/admin/tools') . '#output');
    }

    private function Guard(Request $request, bool $post = false): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/admin/login'));
        if ($post && !$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }
}
