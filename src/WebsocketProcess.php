<?php

namespace LaraGram\Surge;

use LaraGram\Console\Output\ConsoleOutput;
use LaraGram\Contracts\Console\Kernel;
use LaraGram\Laraquest\Websocket\Hub;
use LaraGram\Laraquest\Websocket\Transport;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Server;

class WebsocketProcess
{
    /**
     * Receive bot updates over WebSocket subscriptions of the LaraGram API Server.
     *
     * Under Swoole the subscriptions live in this process: updates go to the
     * task workers like webhook updates, and every process of the application
     * sends its calls over them. Under the other servers the updates are
     * handled by the websocket command in this process.
     */
    public function __invoke($app, $process = null, $server = null)
    {
        if (! $server instanceof Server || ($server->setting['task_worker_num'] ?? 0) < 1 || Coroutine::getCid() < 0) {
            $app->make(Kernel::class)->call('websocket', [], new ConsoleOutput);

            return;
        }

        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        // this process holds the subscriptions: its own calls go over them directly
        Transport::disableHub();

        $output = new ConsoleOutput;
        $log = fn (string $line) => $output->writeln("  <fg=gray>[websocket]</> {$line}");
        $config = $app['config'];
        $endpoint = (string) $config->get('bot.api_server.endpoint', 'https://api.telegram.org');

        $group = new WaitGroup;

        foreach ($this->connections($config) as $name) {
            $allowed = $config->get("bot.connections.{$name}.allowed_updates");

            $subscription = new WebsocketSubscription(
                $server,
                $name,
                $endpoint,
                (string) $config->get("bot.connections.{$name}.token"),
                is_array($allowed) && $allowed !== ['*'] ? ['allowed_updates' => json_encode(array_values($allowed))] : [],
                Hub::socketPath($app->basePath(), $name),
                $log,
            );

            $group->add();
            Coroutine::create(function () use ($subscription, $group) {
                try {
                    $subscription->run();
                } finally {
                    $group->done();
                }
            });
        }

        $group->wait();

        // every subscription stopped for good (another took over, say): Surge would
        // restart a process that exits, so this one stays, idle, until Surge stops
        while (true) {
            Coroutine::sleep(3600);
        }
    }

    /**
     * The bot connections to subscribe: the default one, or every one with a token when it is "auto".
     *
     * @return list<string>
     */
    protected function connections($config)
    {
        $default = $config->get('bot.default');

        if (! blank($default) && $default !== 'auto') {
            return [(string) $default];
        }

        return array_keys(array_filter((array) $config->get('bot.connections', []), fn ($connection) => ! blank($connection['token'] ?? null)));
    }
}
