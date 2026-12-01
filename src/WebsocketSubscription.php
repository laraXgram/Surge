<?php

namespace LaraGram\Surge;

use LaraGram\Laraquest\Websocket\Connection;
use LaraGram\Laraquest\Websocket\Frames;
use LaraGram\Laraquest\Websocket\Hub;
use LaraGram\Laraquest\Websocket\RequestMessage;
use LaraGram\Laraquest\Websocket\WebsocketException;
use LaraGram\Request\ConnectionResolver;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Server;

/**
 * The WebSocket subscription of a bot connection, held by a Surge process.
 *
 * Each update goes to the task workers exactly like a webhook update. The
 * calls of every process of the application come through the local hub
 * (see {@see \LaraGram\Laraquest\Websocket\Hub}) and go out over the
 * subscription, their responses back the same way.
 */
class WebsocketSubscription
{
    private const MAX_RECONNECT_DELAY = 30;

    /** How the server starts an update and a response: read without decoding the JSON. */
    private const UPDATE_PREFIX = '{"type":"update","data":';
    private const RESPONSE_PREFIX = '{"type":"response","data":';

    /** Seconds without any frame after which the connection is taken for dead (the server pings every 30). */
    private const DEAD_AFTER = 90.0;

    private ?Connection $connection = null;

    /** A lock on the connection: the frames of one message are never mixed with another's. */
    private Channel $writeLock;

    /** @var array<string, \Swoole\Coroutine\Channel> the calls waiting for their responses, by id; they get its raw "data" */
    private array $pending = [];

    /** @var array<int, true> recent update identifiers, to skip one sent again after a reconnect */
    private array $seen = [];

    private int $nextId = 0;

    /** Ids of calls with files, built here, apart from the callers' own. */
    private string $idPrefix;

    private bool $stopped = false;

    /**
     * @param  \Closure(string): void  $log
     */
    public function __construct(
        private readonly Server $server,
        private readonly string $connectionName,
        private readonly string $endpoint,
        private readonly string $token,
        private readonly array $query,
        private readonly string $socketPath,
        private readonly \Closure $log,
    ) {
        $this->writeLock = new Channel(1);
        $this->writeLock->push(true);
        $this->idPrefix = 'h'.getmypid().'-';
    }

    /**
     * Run the subscription until it can't go on.
     */
    public function run(): void
    {
        Coroutine::create(fn () => $this->serveHub());

        $query = $this->query;
        $failures = 0;

        while (! $this->stopped) {
            try {
                $this->connection = new Connection($this->endpoint, $this->token, $query);
            } catch (WebsocketException $e) {
                if ($e->isFinal()) {
                    $this->fail($e);

                    return;
                }
                ($this->log)("[{$this->connectionName}] {$e->getMessage()}");
                Coroutine::sleep(min(self::MAX_RECONNECT_DELAY, 2 ** min($failures++, 5)));

                continue;
            }

            // what to drop was dropped with the first subscription
            unset($query['drop_pending_updates']);
            $failures = 0;
            ($this->log)("[{$this->connectionName}] Receiving updates over WebSocket.");

            try {
                $this->read();
            } catch (WebsocketException $e) {
                $this->disconnected();
                if ($e->isFinal()) {
                    $this->fail($e);

                    return;
                }
                ($this->log)("[{$this->connectionName}] {$e->getMessage()} Reconnecting.");
            }
        }
    }

    /**
     * Read the subscription: hand out updates, answer pings, settle calls.
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    private function read(): void
    {
        $lastFrameAt = microtime(true);

        while (! $this->stopped) {
            $frame = $this->connection->read(5.0);

            if ($frame === null) {
                if (microtime(true) - $lastFrameAt > self::DEAD_AFTER) {
                    $this->connection->close(1001);

                    throw new WebsocketException('The Bot API server stopped answering.', closeCode: 1006);
                }

                continue;
            }
            $lastFrameAt = microtime(true);

            [$opcode, $payload] = $frame;

            if ($opcode === Frames::PING) {
                // the updates before it are with the task workers: confirmed, as a webhook answers at once
                $this->write(Frames::encode(Frames::PONG, $payload));

                continue;
            }

            if ($opcode !== Frames::TEXT) {
                continue;
            }

            if (str_starts_with($payload, self::UPDATE_PREFIX)) {
                $this->dispatch(substr($payload, strlen(self::UPDATE_PREFIX), -1));
            } elseif (str_starts_with($payload, self::RESPONSE_PREFIX)) {
                $data = substr($payload, strlen(self::RESPONSE_PREFIX), -1);
                $id = self::responseId($data);
                if ($id !== null) {
                    ($this->pending[$id] ?? null)?->push($data);
                }
            }
        }
    }

    /**
     * The id of a response, from its raw data: {"id":"<id>",...}.
     */
    private static function responseId(string $data): ?string
    {
        if (str_starts_with($data, '{"id":"')) {
            $end = strpos($data, '"', 7);

            return $end === false ? null : substr($data, 7, $end - 7);
        }

        // ids are strings, so this is not expected; decode to be sure
        $decoded = json_decode($data, true);

        return isset($decoded['id']) ? (string) $decoded['id'] : null;
    }

    /**
     * Hand an update to the task workers, as Surge hands a webhook update.
     * The update is passed on as the server sent it, without decoding it.
     */
    private function dispatch(string $update): void
    {
        // {"update_id":123,...
        $updateId = (int) substr($update, 13, 20);
        if (isset($this->seen[$updateId])) {
            return;
        }
        $this->seen[$updateId] = true;
        if (count($this->seen) > 10000) {
            $this->seen = array_slice($this->seen, -5000, null, true);
        }

        $this->server->task(['surge-bot-update', ['', $update, $this->serverVariables()]]);
    }

    /**
     * The server variables of an update: the connection it belongs to.
     */
    private function serverVariables(): string
    {
        $time = microtime(true);

        return '{"'.ConnectionResolver::SERVER_VARIABLE.'":'.json_encode($this->connectionName).',"REQUEST_TIME":'.(int) $time.',"REQUEST_TIME_FLOAT":'.$time.'}';
    }

    /**
     * Accept the calls of the application's processes.
     */
    private function serveHub(): void
    {
        @unlink($this->socketPath);
        $listener = @stream_socket_server('unix://'.$this->socketPath, $errno, $error);
        if ($listener === false) {
            ($this->log)("[{$this->connectionName}] Calls go over HTTP: can't listen on {$this->socketPath}: {$error}");

            return;
        }
        @chmod($this->socketPath, 0600);

        try {
            while (! $this->stopped) {
                $client = @stream_socket_accept($listener, 60);
                if ($client !== false) {
                    Coroutine::create(fn () => $this->serveCall($client));
                }
            }
        } finally {
            fclose($listener);
            @unlink($this->socketPath);
        }
    }

    /**
     * Send the calls of a process over the subscription, one after another,
     * and give it their responses, until it closes the connection.
     *
     * @param  resource  $client
     */
    private function serveCall($client): void
    {
        $buffer = '';

        try {
            while (($request = Hub::readMessage($client, $buffer)) !== null) {
                if (! Hub::writeAll($client, self::frame($this->call($request)))) {
                    return;
                }
            }
        } finally {
            fclose($client);
        }
    }

    /**
     * @param  string  $request  "T" and a text message of the subscription, or "F" and a JSON request with files
     * @return string the raw data of the response, or Hub::FALLBACK when the call was not sent
     */
    private function call(string $request): string
    {
        if ($this->connection === null || $this->connection->isClosed()) {
            return Hub::FALLBACK;
        }

        if ($request !== '' && $request[0] === 'T') {
            $text = substr($request, 1);
            // the caller numbered it: {"id":"<id>",...}, or no id when it wants no response
            $id = str_starts_with($text, '{"id":"') ? substr($text, 7, (int) strpos($text, '"', 7) - 7) : null;
            $message = Frames::encode(Frames::TEXT, $text);
        } elseif ($request !== '' && $request[0] === 'F') {
            $decoded = json_decode(substr($request, 1), true);
            if (! is_array($decoded) || ! isset($decoded['method'])) {
                return json_encode(['error_code' => 400, 'description' => 'Bad Request: malformed request']);
            }
            $id = isset($decoded['id']) ? $this->idPrefix.++$this->nextId : null;
            try {
                $message = RequestMessage::make($id, (string) $decoded['method'], Hub::decodeParams((array) ($decoded['params'] ?? [])));
            } catch (WebsocketException $e) {
                return json_encode(['error_code' => 400, 'description' => 'Bad Request: '.$e->getMessage()]);
            }
        } else {
            return json_encode(['error_code' => 400, 'description' => 'Bad Request: malformed request']);
        }

        $waiter = $id === null ? null : ($this->pending[$id] = new Channel(1));

        try {
            if (! $this->writeMessage($message)) {
                // the server did not get it whole: HTTP may send it
                return Hub::FALLBACK;
            }

            if ($waiter === null) {
                return '{"result":true}';
            }

            $response = $waiter->pop(Hub::CALL_TIMEOUT);

            return is_string($response) ? $response : json_encode([
                'error_code' => 0, 'network' => true,
                'description' => $response === false ? 'The Bot API server did not answer in time.' : 'The connection to the Bot API server was lost.',
            ]);
        } finally {
            if ($id !== null) {
                unset($this->pending[$id]);
            }
        }
    }

    /**
     * @param  \LaraGram\Laraquest\Websocket\RequestMessage|string  $message  a message, or its frame
     */
    private function writeMessage(RequestMessage|string $message): bool
    {
        $this->writeLock->pop();

        try {
            is_string($message) ? $this->connection?->write($message) : $this->connection?->send($message);

            return $this->connection !== null;
        } catch (WebsocketException) {
            return false;
        } finally {
            $this->writeLock->push(true);
        }
    }

    private function write(string $bytes): void
    {
        $this->writeLock->pop();

        try {
            $this->connection?->write($bytes);
        } finally {
            $this->writeLock->push(true);
        }
    }

    /**
     * The connection is gone: the calls waiting on it learn it.
     */
    private function disconnected(): void
    {
        $this->connection = null;
        foreach ($this->pending as $waiter) {
            $waiter->push(null);
        }
    }

    private function fail(WebsocketException $e): void
    {
        $this->stopped = true;

        $reason = match (true) {
            $e->isUnsupported() => "The Bot API server at {$this->endpoint} does not support WebSocket subscriptions. Use the LaraGram API Server, or set API_MODE to webhook or polling.",
            $e->closeCode === 4409 => 'Another WebSocket subscription of this bot took over.',
            default => $e->getMessage(),
        };

        ($this->log)("[{$this->connectionName}] {$reason}");

        // a wrong setup, not a passing failure: stop, as starting would have
        if ($e->isUnsupported() || in_array($e->status, [401, 403, 409], true)) {
            $this->server->shutdown();
        }
    }

    private static function frame(string $json): string
    {
        return pack('N', strlen($json)).$json;
    }
}
