<?php

namespace Tests\Feature\Http;

use Expose\Server\Http\ControlServer;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;
use Ratchet\WebSocket\MessageComponentInterface;
use React\EventLoop\StreamSelectLoop;

class ControlServerTest extends TestCase
{
    /** @var ControlServer */
    protected $server;

    /** @var object the controller behind the server, it records what it is told */
    protected $controller;

    public function setUp(): void
    {
        parent::setUp();

        $this->controller = new class implements MessageComponentInterface {
            public $calls = [];

            public function onOpen(ConnectionInterface $conn)
            {
                $this->calls[] = ['open', $conn];
            }

            public function onClose(ConnectionInterface $conn)
            {
                $this->calls[] = ['close', $conn];
            }

            public function onError(ConnectionInterface $conn, \Exception $e)
            {
                $this->calls[] = ['error', $conn];
            }

            public function onMessage(ConnectionInterface $conn, $msg)
            {
                $this->calls[] = ['message', (string) $msg];
            }
        };

        $this->server = new ControlServer($this->controller);
    }

    #[Test]
    public function it_switches_to_streams_for_clients_that_ask_for_protocol_two()
    {
        $connection = $this->connection();

        $this->server->onOpen($connection, $this->request('protocol=2'));

        $this->assertStringContainsString('HTTP/1.1 101', $connection->sent[0]);
        $this->assertStringContainsString('X-Expose-Protocol: 2', $connection->sent[0]);
        $this->assertSame([], $this->controller->calls);
    }

    #[Test]
    public function it_leaves_other_clients_to_the_websocket_server()
    {
        foreach (['', 'protocol=1', 'protocol=3', 'protocol=two'] as $query) {
            $connection = $this->connection();

            $this->server->onOpen($connection, $this->request($query));

            $this->assertStringContainsString('HTTP/1.1 101', $connection->sent[0]);
            $this->assertStringNotContainsString('X-Expose-Protocol', $connection->sent[0]);
        }

        $this->assertSame(['open', 'open', 'open', 'open'], array_column($this->controller->calls, 0));
    }

    #[Test]
    public function it_refuses_a_protocol_two_request_that_is_not_a_websocket_handshake()
    {
        $connection = $this->connection();

        $this->server->onOpen($connection, new Request('GET', '/expose/control?protocol=2', ['Host' => 'localhost']));

        $this->assertStringNotContainsString(' 101 ', $connection->sent[0]);
        $this->assertTrue($connection->closed);

        // Nothing is listening on that connection anymore.
        $this->server->onClose($connection);
        $this->assertSame([], $this->controller->calls);
    }

    #[Test]
    public function it_hands_the_lines_of_the_first_stream_to_the_controller()
    {
        $connection = $this->connection();
        $this->server->onOpen($connection, $this->request('protocol=2'));

        $this->server->onMessage($connection, hex2bin('000100010000000100000000'));
        $this->server->onMessage($connection, $this->data(1, "{\"event\":\"one\"}\n{\"event\":"));
        $this->server->onMessage($connection, $this->data(1, "\"two\"}\n"));

        $this->assertSame('open', $this->controller->calls[0][0]);
        $this->assertSame(['message', '{"event":"one"}'], $this->controller->calls[1]);
        $this->assertSame(['message', '{"event":"two"}'], $this->controller->calls[2]);
    }

    #[Test]
    public function it_writes_what_the_controller_sends_as_a_line_on_the_first_stream()
    {
        $connection = $this->connection();
        $this->server->onOpen($connection, $this->request('protocol=2'));
        $this->server->onMessage($connection, hex2bin('000100010000000100000000'));

        $socket = $this->controller->calls[0][1];
        $socket->send('{"event":"authenticated"}');

        $this->assertSame($this->data(1, "{\"event\":\"authenticated\"}\n"), end($connection->sent));
        $this->assertSame('127.0.0.1', $socket->remoteAddress);
        $this->assertSame('protocol=2', $socket->httpRequest->getUri()->getQuery());
    }

    #[Test]
    public function it_tells_the_controller_once_when_the_connection_closes()
    {
        $connection = $this->connection();
        $this->server->onOpen($connection, $this->request('protocol=2'));
        $this->server->onMessage($connection, hex2bin('000100010000000100000000'));

        $this->server->onClose($connection);
        $this->server->onClose($connection);

        $this->assertSame(['open', 'close'], array_column($this->controller->calls, 0));
        $this->assertSame($this->controller->calls[0][1], $this->controller->calls[1][1]);
    }

    #[Test]
    public function it_does_not_bother_the_controller_with_connections_that_never_opened_a_stream()
    {
        $connection = $this->connection();
        $this->server->onOpen($connection, $this->request('protocol=2'));

        $this->server->onClose($connection);

        $this->assertSame([], $this->controller->calls);
    }

    #[Test]
    public function it_closes_the_connection_when_the_controller_closes_the_socket()
    {
        $connection = $this->connection();
        $this->server->onOpen($connection, $this->request('protocol=2'));
        $this->server->onMessage($connection, hex2bin('000100010000000100000000'));

        $this->controller->calls[0][1]->close();

        $this->assertTrue($connection->closed);
        $this->assertSame(['open', 'close'], array_column($this->controller->calls, 0));
    }

    #[Test]
    public function it_closes_connections_that_stop_answering_pings()
    {
        $loop = new StreamSelectLoop();

        $silent = $this->connection();
        $this->server->onOpen($silent, $this->request('protocol=2'));

        $alive = $this->connection();
        $this->server->onOpen($alive, $this->request('protocol=2'));

        // The second connection answers every ping it gets, like a client.
        $alive->onSend = function (string $data) use ($alive) {
            $frame = unpack('Cversion/Ctype/nflags/Nstream/Nlength', $data);

            if ($frame['type'] === 2 && $frame['flags'] === 1) {
                $this->server->onMessage($alive, pack('CCnNN', 0, 2, 2, 0, $frame['length']));
            }
        };

        $this->server->enableKeepAlive($loop, 1);

        $loop->addTimer(2.5, function () use ($loop) {
            $loop->stop();
        });
        $loop->run();

        $this->assertTrue($silent->closed);
        $this->assertFalse($alive->closed);
    }

    protected function request(string $query): Request
    {
        return new Request('GET', '/expose/control'.($query === '' ? '' : '?'.$query), [
            'Host' => 'localhost',
            'Connection' => 'Upgrade',
            'Upgrade' => 'websocket',
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Key' => 'ZkUrPUtzYytReW9FNi9SYQ==',
        ]);
    }

    protected function data(int $stream, string $payload): string
    {
        return pack('CCnNN', 0, 0, 0, $stream, strlen($payload)).$payload;
    }

    protected function connection(): ConnectionInterface
    {
        return new class implements ConnectionInterface {
            public $sent = [];
            public $closed = false;
            public $remoteAddress = '127.0.0.1';
            public $resourceId = 1;
            public $onSend;
            public $WebSocket;
            public $httpRequest;

            public function send($data)
            {
                $this->sent[] = (string) $data;

                if ($this->onSend) {
                    ($this->onSend)((string) $data);
                }

                return $this;
            }

            public function close()
            {
                $this->closed = true;
            }
        };
    }
}
