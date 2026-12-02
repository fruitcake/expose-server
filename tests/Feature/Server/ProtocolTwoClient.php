<?php

namespace Tests\Feature\Server;

use Expose\Server\Yamux\Session;
use Expose\Server\Yamux\Stream;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;

/**
 * A minimal stand-in for the Expose 4 client: it speaks protocol 2 the way
 * that client was observed doing it against a real server.
 */
class ProtocolTwoClient
{
    /** @var string the response head of the handshake */
    public $handshake = '';

    /** @var Session */
    public $session;

    /** @var Stream */
    public $control;

    /** @var ConnectionInterface */
    public $connection;

    /** What arrived on streams the server opened: [first line, everything after it]. */
    public $received = [];

    /** @var Stream[] the streams the server opened, in the same order as $received */
    public $streams = [];

    /** What happened to each of those streams: "end" and "close". */
    public $events = [];

    /** @var callable|null gets the decoded first line and the rest, returns what to answer */
    public $responder;

    protected $messages = [];

    /** @var Deferred[] */
    protected $waiting = [];

    public static function connect(LoopInterface $loop, string $query = 'protocol=2', int $port = 8080): PromiseInterface
    {
        $client = new static();
        $deferred = new Deferred();

        (new Connector([], $loop))->connect('127.0.0.1:'.$port)->then(function (ConnectionInterface $connection) use ($client, $deferred, $query) {
            $client->connection = $connection;
            $buffer = '';

            $connection->on('data', function ($data) use (&$buffer, $client, $deferred) {
                if (! is_null($client->session)) {
                    $client->session->feed($data);

                    return;
                }

                $buffer .= $data;

                if (($position = strpos($buffer, "\r\n\r\n")) === false) {
                    return;
                }

                $client->handshake = substr($buffer, 0, $position);

                if (strpos($client->handshake, ' 101 ') === false || stripos($client->handshake, 'X-Expose-Protocol: 2') === false) {
                    $deferred->resolve($client);

                    return;
                }

                $client->start();
                $client->session->feed((string) substr($buffer, $position + 4));

                $deferred->resolve($client);
            });

            $connection->write(
                "GET /expose/control?{$query} HTTP/1.1\r\n".
                "Host: 127.0.0.1:8080\r\n".
                "Connection: Upgrade\r\n".
                "Upgrade: websocket\r\n".
                "Sec-WebSocket-Version: 13\r\n".
                "Sec-WebSocket-Key: ZkUrPUtzYytReW9FNi9SYQ==\r\n".
                "X-Expose-Control: enabled\r\n".
                "\r\n"
            );
        });

        return $deferred->promise();
    }

    public function send(string $event, array $data = []): void
    {
        $this->control->write(json_encode(['event' => $event, 'data' => $data])."\n");
    }

    /**
     * The next message of the server on the control channel.
     */
    public function message(): PromiseInterface
    {
        if (count($this->messages) > 0) {
            return \React\Promise\resolve(array_shift($this->messages));
        }

        return ($this->waiting[] = new Deferred())->promise();
    }

    public function share(string $host, ?string $subdomain = null, ?string $serverHost = null): PromiseInterface
    {
        $this->send('authenticate', [
            'type' => 'http',
            'host' => $host,
            'server_host' => $serverHost,
            'subdomain' => $subdomain,
        ]);

        return $this->message();
    }

    public function close(): void
    {
        $this->connection->close();
    }

    protected function start(): void
    {
        $this->session = new Session(function (string $data) {
            $this->connection->write($data);
        }, function () {
            $this->connection->close();
        }, true);

        $this->control = $this->session->open();

        $buffer = '';
        $this->control->on('data', function ($data) use (&$buffer) {
            $buffer .= $data;

            while (($position = strpos($buffer, "\n")) !== false) {
                $message = json_decode(substr($buffer, 0, $position));
                $buffer = (string) substr($buffer, $position + 1);

                if (count($this->waiting) > 0) {
                    array_shift($this->waiting)->resolve($message);
                } else {
                    $this->messages[] = $message;
                }
            }
        });

        $this->session->on('stream', function (Stream $stream) {
            $this->serve($stream);
        });
    }

    protected function serve(Stream $stream): void
    {
        $index = count($this->received);
        $this->received[$index] = [null, ''];
        $this->streams[$index] = $stream;
        $this->events[$index] = [];

        $stream->on('end', function () use ($index) {
            $this->events[$index][] = 'end';
        });
        $stream->on('close', function () use ($index) {
            $this->events[$index][] = 'close';
        });
        $buffer = '';
        $answered = false;

        $stream->on('data', function ($data) use (&$buffer, &$answered, $index, $stream) {
            if (is_null($this->received[$index][0])) {
                $buffer .= $data;

                if (($position = strpos($buffer, "\n")) === false) {
                    return;
                }

                $this->received[$index][0] = json_decode(substr($buffer, 0, $position));
                $data = (string) substr($buffer, $position + 1);
            }

            $this->received[$index][1] .= $data;

            if ($answered || is_null($this->responder)) {
                return;
            }

            $response = ($this->responder)($this->received[$index][0], $this->received[$index][1], $stream);

            if (is_string($response)) {
                $answered = true;
                $stream->end($response);
            }
        });
    }
}
