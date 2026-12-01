<?php

namespace LaraGram\Surge\Commands\Concerns;

use InvalidArgumentException;
use LaraGram\Surge\Exceptions\ServerShutdownException;
use LaraGram\Surge\ProcessSupervisor;
use LaraGram\Console\Process\ExecutableFinder;
use LaraGram\Console\Process\Process;

trait InteractsWithServers
{
    /** Microseconds between reading the server's output. */
    protected const OUTPUT_INTERVAL = 10 * 1000;

    /** The longest wait of an idle production server between reads. */
    protected const IDLE_OUTPUT_INTERVAL = 100 * 1000;

    /** Whether the last read found output. */
    protected bool $serverWroteOutput = false;

    /**
     * Run the given server process.
     *
     * @param  \LaraGram\Console\Process\Process  $server
     * @param  \LaraGram\Surge\Contracts\ServerProcessInspector  $inspector
     * @param  string  $type
     * @return int
     */
    protected function runServer($server, $inspector, $type)
    {
        while (! $server->isStarted()) {
            sleep(1);
        }

        $this->writeServerRunningMessage();

        $watcher = $this->startServerWatcher();

        // Swoole forks and restarts the background processes itself (bin/swoole-server).
        $processes = $type === 'swoole' ? null : ProcessSupervisor::fromConfig()->start();

        try {
            $usleepBetweenIterations = config('surge.usleep_between_writing_server_output') ??
                $_ENV['LARAGRAM_SURGE_USLEEP_BETWEEN_WRITING_SERVER_OUTPUT'] ??
                null;

            // In production nobody watches the output closely: an idle server is
            // checked ten times a second instead of a hundred, and a busy one
            // as often as before, so its output never backs up.
            $adaptive = $usleepBetweenIterations === null && app()->environment('production');
            $usleepBetweenIterations ??= self::OUTPUT_INTERVAL;

            while ($server->isRunning()) {
                $this->writeServerOutput($server);

                $processes?->supervise(fn ($line, $isError) => $isError
                    ? $this->components->error($line)
                    : $this->raw($line));

                if ($watcher->isRunning() &&
                    $watcher->getIncrementalOutput()) {
                    $this->components->info('Application change detected. Restarting workers…');

                    $inspector->reloadServer();
                } elseif ($watcher->isTerminated()) {
                    $this->components->error(
                        'Watcher process has terminated. Please ensure Node and chokidar are installed.'.PHP_EOL.
                        $watcher->getErrorOutput()
                    );

                    return 1;
                }

                if ($adaptive) {
                    $usleepBetweenIterations = $this->serverWroteOutput
                        ? self::OUTPUT_INTERVAL
                        : min($usleepBetweenIterations * 2, self::IDLE_OUTPUT_INTERVAL);
                }

                usleep($usleepBetweenIterations);
            }

            $this->writeServerOutput($server);
        } catch (ServerShutdownException) {
            return 1;
        } finally {
            $processes?->stop();

            $this->stopServer();
        }

        return $server->getExitCode();
    }

    /**
     * Start the watcher process for the server.
     *
     * @return \LaraGram\Console\Process\Process|object
     */
    protected function startServerWatcher()
    {
        if (! $this->option('watch')) {
            return new class
            {
                public function __call($method, $parameters)
                {
                    return null;
                }
            };
        }

        if (empty($paths = config('surge.watch'))) {
            throw new InvalidArgumentException(
                'List of directories/files to watch not found. Please update your "config/surge.php" configuration file.',
            );
        }

        return tap(new Process([
            (new ExecutableFinder)->find('node'),
            'file-watcher.cjs',
            json_encode(collect(config('surge.watch'))->map(fn ($path) => base_path($path))),
            $this->option('poll'),
        ], realpath(__DIR__.'/../../../bin'), null, null, null))->start();
    }

    /**
     * Write the server start "message" to the console.
     *
     * @return void
     */
    protected function writeServerRunningMessage()
    {
        $this->components->info('Server running…');

        $this->output->writeln([
            '',
            '  Local: <fg=white;options=bold>'.($this->hasOption('https') && $this->option('https') ? 'https://' : 'http://').$this->getHost().':'.$this->getPort().' </>',
            '',
            '  <fg=yellow>Press Ctrl+C to stop the server</>',
            '',
        ]);
    }

    /**
     * Retrieve the given server output and flush it.
     *
     * @return array
     */
    protected function getServerOutput($server)
    {
        $output = [
            $server->getIncrementalOutput(),
            $server->getIncrementalErrorOutput(),
        ];

        $server->clearOutput()->clearErrorOutput();

        $this->serverWroteOutput = $output[0] !== '' || $output[1] !== '';

        return $output;
    }

    /**
     * Get the Surge HTTP server host IP to bind on.
     *
     * @return string
     */
    protected function getHost()
    {
        return $this->option('host') ?? config('surge.host') ?? $_ENV['SURGE_HOST'] ?? '127.0.0.1';
    }

    /**
     * Get the Surge HTTP server port.
     *
     * @return string
     */
    protected function getPort()
    {
        return $this->option('port') ?? config('surge.port') ?? $_ENV['SURGE_PORT'] ?? '9000';
    }

    /**
     * Ensure the Surge HTTP server port is available.
     */
    protected function ensurePortIsAvailable(): void
    {
        $host = $this->getHost();

        $port = $this->getPort();

        $connection = @fsockopen($host, $port);

        if (is_resource($connection)) {
            @fclose($connection);

            throw new InvalidArgumentException("Unable to start server. Port {$port} is already in use.");
        }
    }

    /**
     * Returns the list of signals to subscribe.
     */
    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [SIGINT, SIGTERM, SIGHUP] : [];
    }

    /**
     * The method will be called when the application is signaled.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopServer();

        exit(0);
    }
}
