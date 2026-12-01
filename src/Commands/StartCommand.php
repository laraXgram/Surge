<?php

namespace LaraGram\Surge\Commands;

use LaraGram\Console\Attribute\AsCommand;
use LaraGram\Console\Command\SignalableCommandInterface;
use LaraGram\Surge\Facades\Surge;
use LaraGram\Surge\PollProcess;
use LaraGram\Surge\WebsocketProcess;

#[AsCommand(name: 'surge:start')]
class StartCommand extends Command implements SignalableCommandInterface
{
    use Concerns\InteractsWithServers;

    /**
     * The command's signature.
     *
     * @var string
     */
    public $signature = 'surge:start
                    {--server= : The server that should be used to serve the application}
                    {--host= : The IP address the server should bind to}
                    {--port= : The port the server should be available on [default: "9000"]}
                    {--admin-port= : The port the admin server should be available on [FrankenPHP only]}
                    {--rpc-host= : The RPC IP address the server should bind to}
                    {--rpc-port= : The RPC port the server should be available on}
                    {--workers= : The number of workers that should be available to handle requests}
                    {--task-workers= : The number of task workers that should be available to handle tasks}
                    {--max-requests= : The number of requests to process before reloading the server}
                    {--rr-config= : The path to the RoadRunner .rr.yaml file}
                    {--caddyfile= : The path to the FrankenPHP Caddyfile file}
                    {--https : Enable HTTPS, HTTP/2, and HTTP/3, and automatically generate and renew certificates [FrankenPHP only]}
                    {--http-redirect : Enable HTTP to HTTPS redirection (only enabled if --https is passed) [FrankenPHP only]}
                    {--watch : Automatically reload the server when the application is modified}
                    {--poll : Use file system polling while watching in order to watch files over a network}
                    {--log-level= : Log messages at or above the specified log level}
                    {--polling : Receive bot updates with long polling instead of a webhook}
                    {--websocket : Receive bot updates over a WebSocket subscription of the LaraGram API Server}
                    {--ws : Same as --websocket}';

    /**
     * The command's description.
     *
     * @var string
     */
    public $description = 'Start the Surge server';

    /**
     * Handle the command.
     *
     * @return int
     */
    public function handle()
    {
        $server = $this->option('server') ?: config('surge.server');

        // The service provider registers the process API_MODE asks for; an option replaces it.
        if ($this->option('websocket') || $this->option('ws')) {
            $this->receiveUpdatesWith(WebsocketProcess::class, 'bot-websocket', true);
        } elseif ($this->option('polling')) {
            $this->receiveUpdatesWith(PollProcess::class, 'bot-poller', false);
        }

        return match ($server) {
            'swoole' => $this->startSwooleServer(),
            'roadrunner' => $this->startRoadRunnerServer(),
            'frankenphp' => $this->startFrankenPhpServer(),
            default => $this->invalidServer($server),
        };
    }

    /**
     * Receive bot updates with the given process instead of the one the configuration chose.
     *
     * @param  class-string  $handler
     * @param  string  $name
     * @param  bool  $coroutine
     * @return void
     */
    protected function receiveUpdatesWith(string $handler, string $name, bool $coroutine)
    {
        config(['surge.processes' => array_values(array_filter(
            (array) config('surge.processes', []),
            fn ($process) => ! in_array(is_array($process) ? ($process['handler'] ?? null) : $process, [PollProcess::class, WebsocketProcess::class], true),
        ))]);

        Surge::process($handler, $name, coroutine: $coroutine);
    }

    /**
     * Start the Swoole server for Surge.
     *
     * @return int
     */
    protected function startSwooleServer()
    {
        return $this->call('surge:swoole', [
            '--host' => $this->getHost(),
            '--port' => $this->getPort(),
            '--workers' => $this->option('workers') ?: config('surge.workers', 'auto'),
            '--task-workers' => $this->option('task-workers') ?: config('surge.task_workers', 'auto'),
            '--max-requests' => $this->option('max-requests') ?: config('surge.max_requests', 500),
            '--watch' => $this->option('watch'),
            '--poll' => $this->option('poll'),
        ]);
    }

    /**
     * Start the RoadRunner server for Surge.
     *
     * @return int
     */
    protected function startRoadRunnerServer()
    {
        return $this->call('surge:roadrunner', [
            '--host' => $this->getHost(),
            '--port' => $this->getPort(),
            '--rpc-host' => $this->option('rpc-host'),
            '--rpc-port' => $this->option('rpc-port'),
            '--workers' => $this->option('workers') ?: config('surge.workers', 'auto'),
            '--max-requests' => $this->option('max-requests') ?: config('surge.max_requests', 500),
            '--rr-config' => $this->option('rr-config'),
            '--watch' => $this->option('watch'),
            '--poll' => $this->option('poll'),
            '--log-level' => $this->option('log-level'),
        ]);
    }

    /**
     * Start the FrankenPHP server for Surge.
     *
     * @return int
     */
    protected function startFrankenPhpServer()
    {
        return $this->call('surge:frankenphp', [
            '--host' => $this->getHost(),
            '--port' => $this->getPort(),
            '--admin-port' => $this->option('admin-port'),
            '--workers' => $this->option('workers') ?: config('surge.workers', 'auto'),
            '--max-requests' => $this->option('max-requests') ?: config('surge.max_requests', 500),
            '--caddyfile' => $this->option('caddyfile'),
            '--https' => $this->option('https'),
            '--http-redirect' => $this->option('http-redirect'),
            '--watch' => $this->option('watch'),
            '--poll' => $this->option('poll'),
            '--log-level' => $this->option('log-level'),
        ]);
    }

    /**
     * Inform the user that the server type is invalid.
     *
     * @return int
     */
    protected function invalidServer(string $server)
    {
        $this->components->error("Invalid server: {$server}.");

        return 1;
    }

    /**
     * Stop the server.
     *
     * @return void
     */
    protected function stopServer()
    {
        $server = $this->option('server') ?: config('surge.server');

        $this->callSilent('surge:stop', [
            '--server' => $server,
        ]);
    }
}
