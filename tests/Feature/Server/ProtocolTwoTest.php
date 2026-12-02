<?php

namespace Tests\Feature\Server;

use Expose\Server\Contracts\ConnectionManager;
use Expose\Server\Factory;
use PHPUnit\Framework\Attributes\Test;
use React\Http\Browser;
use React\Http\Message\ResponseException;
use React\Promise\Deferred;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use Tests\Feature\TestCase;

class ProtocolTwoTest extends TestCase
{
    /** @var Browser */
    protected $browser;

    /** @var Factory */
    protected $serverFactory;

    /** @var ProtocolTwoClient[] */
    protected $clients = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->browser = (new Browser($this->loop))->withFollowRedirects(false);

        $this->app['config']['expose-server.subdomain'] = 'expose';
        $this->app['config']['expose-server.database'] = ':memory:';
        $this->app['config']['expose-server.validate_auth_tokens'] = false;
        $this->app['config']['expose-server.users'] = [
            'username' => 'secret',
        ];

        $this->serverFactory = new Factory();

        $this->serverFactory->setLoop($this->loop)
            ->setHost('127.0.0.1')
            ->setHostname('localhost')
            ->createServer();
    }

    public function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }

        // Let the server notice, so it lets go of the tunnels (and of the
        // ports it opened for them) before the next test starts.
        for ($i = 0; $i < 20 && count(app(ConnectionManager::class)->getConnections()) > 0; $i++) {
            $this->await(\React\Promise\Timer\sleep(0.01, $this->loop));
        }

        $this->serverFactory->getSocket()->close();

        parent::tearDown();
    }

    #[Test]
    public function it_answers_the_handshake_with_the_protocol_version()
    {
        $client = $this->connect();

        $this->assertStringContainsString('HTTP/1.1 101', $client->handshake);
        $this->assertStringContainsString('X-Expose-Protocol: 2', $client->handshake);
    }

    #[Test]
    public function it_does_not_offer_the_protocol_to_clients_that_did_not_ask_for_it()
    {
        $client = $this->connect('version=3.0.0');

        $this->assertStringContainsString('HTTP/1.1 101', $client->handshake);
        $this->assertStringNotContainsStringIgnoringCase('X-Expose-Protocol', $client->handshake);
    }

    #[Test]
    public function it_authenticates_on_the_control_channel()
    {
        $client = $this->connect();

        $message = $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('authenticated', $message->event);
        $this->assertSame('tunnel', $message->data->subdomain);
        $this->assertSame('localhost', $message->data->server_host);
        $this->assertNotEmpty($message->data->client_id);
    }

    #[Test]
    public function it_keeps_track_of_the_client_version()
    {
        $client = $this->connect('version=4.6.0&protocol=2');
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $connections = app(ConnectionManager::class)->getConnections();

        $this->assertCount(1, $connections);
        $this->assertSame('4.6.0', $connections[0]->client_version);
        $this->assertTrue($connections[0]->usesStreams());
    }

    #[Test]
    public function it_sends_incoming_requests_over_a_stream_and_returns_the_response()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $client->responder = function ($type, string $request) {
            return strpos($request, "\r\n\r\n") === false
                ? null
                : "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 12\r\n\r\nHello World!";
        };

        $response = $this->await($this->browser->get('http://127.0.0.1:8080/some/path?foo=bar', [
            'Host' => 'tunnel.localhost',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello World!', $response->getBody()->getContents());

        [$type, $request] = $client->received[0];

        $this->assertSame('http', $type->type);
        $this->assertStringStartsWith("GET /some/path?foo=bar HTTP/1.1\r\n", $request);
        // The client connects to whatever the Host header names.
        $this->assertMatchesRegularExpression('/^Host: 127\.0\.0\.1:8085\r$/mi', $request);
        $this->assertMatchesRegularExpression('/^X-Forwarded-Host: tunnel\.localhost:8080\r$/mi', $request);
    }

    #[Test]
    public function it_tells_visitors_that_the_connection_closes_so_they_do_not_reuse_it()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $client->responder = function ($type, string $request) {
            return "HTTP/1.1 200 OK\r\nConnection: keep-alive\r\nContent-Length: 2\r\n\r\nok";
        };

        // One after the other with the same browser: it would reuse the
        // connection for the second request if it was not told otherwise.
        $first = $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'tunnel.localhost']));
        $second = $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'tunnel.localhost']));

        $this->assertSame('close', $first->getHeaderLine('Connection'));
        $this->assertSame('ok', $second->getBody()->getContents());
        $this->assertCount(2, $client->received);
    }

    #[Test]
    public function it_uses_a_stream_per_request()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $client->responder = function ($type, string $request) {
            if (strpos($request, "\r\n\r\n") === false) {
                return null;
            }

            $path = explode(' ', $request)[1];

            return "HTTP/1.1 200 OK\r\nContent-Length: ".strlen($path)."\r\n\r\n".$path;
        };

        $responses = $this->await(\React\Promise\all([
            $this->browser->get('http://127.0.0.1:8080/one', ['Host' => 'tunnel.localhost']),
            $this->browser->get('http://127.0.0.1:8080/two', ['Host' => 'tunnel.localhost']),
            $this->browser->get('http://127.0.0.1:8080/three', ['Host' => 'tunnel.localhost']),
        ]));

        $this->assertSame(['/one', '/two', '/three'], array_map(function ($response) {
            return $response->getBody()->getContents();
        }, $responses));
        $this->assertCount(3, $client->received);
        $this->assertSame(1, $client->session->streamCount());
    }

    #[Test]
    public function it_transfers_bodies_that_are_larger_than_the_stream_window()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $upload = random_bytes(700000);
        $download = random_bytes(900000);

        $client->responder = function ($type, string $request) use ($upload, $download) {
            $position = strpos($request, "\r\n\r\n");

            if ($position === false || strlen($request) - $position - 4 < strlen($upload)) {
                return null;
            }

            return "HTTP/1.1 200 OK\r\nContent-Length: ".strlen($download)."\r\n\r\n".$download;
        };

        $response = $this->await($this->browser->post('http://127.0.0.1:8080/upload', [
            'Host' => 'tunnel.localhost',
            'Content-Type' => 'application/octet-stream',
        ], $upload), null, 5);

        $this->assertTrue($download === $response->getBody()->getContents());
        $this->assertTrue($upload === substr($client->received[0][1], -strlen($upload)));
    }

    #[Test]
    public function it_ignores_events_it_does_not_know()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        // Events the server does not know must not break the connection.
        $client->send('pong');

        $client->responder = function ($type, string $request) {
            return "HTTP/1.1 204 No Content\r\n\r\n";
        };

        $response = $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'tunnel.localhost']));

        $this->assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function it_closes_the_visitor_connection_when_the_client_resets_the_stream()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $client->responder = function ($type, string $request, $stream) {
            $stream->close();
        };

        $this->expectException(\RuntimeException::class);

        $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'tunnel.localhost']));
    }

    #[Test]
    public function it_forgets_the_tunnel_when_the_client_disconnects()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertCount(1, app(ConnectionManager::class)->getConnections());

        $client->close();
        $this->await(\React\Promise\Timer\sleep(0.05, $this->loop));

        $this->assertCount(0, app(ConnectionManager::class)->getConnections());

        $this->expectException(ResponseException::class);
        $this->expectExceptionMessage(404);

        $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'tunnel.localhost']));
    }

    #[Test]
    public function it_rejects_a_subdomain_that_is_already_in_use()
    {
        $first = $this->connect();
        $this->await($first->share('127.0.0.1:8085', 'tunnel'));

        $second = $this->connect();
        $message = $this->await($second->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('subdomainTaken', $message->event);
    }

    #[Test]
    public function it_applies_the_user_suffix_to_protocol_two_clients()
    {
        $this->app['config']['expose-server.validate_auth_tokens'] = true;

        $response = $this->await($this->browser->post('http://127.0.0.1:8080/api/users', [
            'Host' => 'expose.localhost',
            'Authorization' => base64_encode('username:secret'),
            'Content-Type' => 'application/json',
        ], json_encode(['name' => 'Marcel', 'can_specify_subdomains' => 1])));

        $user = json_decode($response->getBody()->getContents())->user;

        $client = $this->connect('protocol=2&authToken='.$user->auth_token);
        $message = $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('authenticated', $message->event);
        $this->assertSame('tunnel-marcel', $message->data->subdomain);
    }

    #[Test]
    public function it_rejects_invalid_auth_tokens()
    {
        $this->app['config']['expose-server.validate_auth_tokens'] = true;

        $client = $this->connect('protocol=2&authToken=nope');
        $message = $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('authenticationFailed', $message->event);
    }

    #[Test]
    public function it_shares_tcp_ports_over_streams()
    {
        $this->app['config']['expose-server.allow_tcp_port_sharing'] = true;

        $client = $this->connect();
        $client->send('authenticate', ['type' => 'tcp', 'port' => 8085]);
        $message = $this->await($client->message());

        $this->assertSame('authenticated', $message->event);
        $this->assertNotEmpty($message->data->shared_port);

        $client->responder = function ($type, string $data, $stream) {
            $stream->write(strtoupper($data));
        };

        $received = new Deferred();

        (new Connector([], $this->loop))
            ->connect('127.0.0.1:'.$message->data->shared_port)
            ->then(function (ConnectionInterface $connection) use ($received) {
                $connection->on('data', function ($data) use ($received, $connection) {
                    $received->resolve($data);
                    $connection->close();
                });

                $connection->write('hello');
            });

        $this->assertSame('HELLO', $this->await($received->promise()));
        $this->assertSame('tcp', $client->received[0][0]->type);
        $this->assertSame(8085, $client->received[0][0]->port);
    }

    #[Test]
    public function it_keeps_upgraded_connections_open_in_both_directions()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $seen = 0;
        $client->responder = function ($type, string $data, $stream) use (&$seen) {
            if ($seen === 0) {
                if (strpos($data, "\r\n\r\n") === false) {
                    return null;
                }

                $stream->write("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n");
            } else {
                $stream->write('echo:'.substr($data, $seen));
            }

            $seen = strlen($data);
        };

        $visitor = $this->visit("GET /socket HTTP/1.1\r\nHost: tunnel.localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n");

        $this->assertStringStartsWith('HTTP/1.1 101', $this->await($visitor->next()));

        $visitor->connection->write('first');
        $this->assertSame('echo:first', $this->await($visitor->next()));

        $visitor->connection->write('second');
        $this->assertSame('echo:second', $this->await($visitor->next()));

        $this->assertSame([], $client->events[0]);
    }

    #[Test]
    public function it_resets_the_stream_when_the_visitor_goes_away()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $visitor = $this->visit("GET /slow HTTP/1.1\r\nHost: tunnel.localhost\r\n\r\n");
        $this->pause();

        $this->assertCount(1, $client->received);
        $this->assertSame([], $client->events[0]);

        $visitor->connection->close();
        $this->pause();

        $this->assertSame(['close'], $client->events[0]);
        $this->assertSame(1, $client->session->streamCount());
    }

    #[Test]
    public function it_closes_the_visitor_connection_when_the_client_disconnects_during_a_request()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $visitor = $this->visit("GET /slow HTTP/1.1\r\nHost: tunnel.localhost\r\n\r\n");
        $this->pause();

        $client->close();
        $this->pause();

        $this->assertTrue($visitor->closed);
    }

    #[Test]
    public function it_reads_control_messages_that_arrive_in_pieces_or_together()
    {
        $client = $this->connect();

        $message = json_encode(['event' => 'authenticate', 'data' => [
            'type' => 'http', 'host' => '127.0.0.1:8085', 'subdomain' => 'tunnel',
        ]]);

        $client->control->write(substr($message, 0, 20));
        $this->pause();
        $this->assertCount(0, app(ConnectionManager::class)->getConnections());

        // The rest of the first message, an empty line and a second message.
        $client->control->write(substr($message, 20)."\n\n".json_encode(['event' => 'pong'])."\n");

        $this->assertSame('authenticated', $this->await($client->message())->event);
        $this->assertCount(1, app(ConnectionManager::class)->getConnections());
    }

    #[Test]
    public function it_closes_the_connection_on_a_control_message_without_end()
    {
        $client = $this->connect();
        $closed = false;
        $client->connection->on('close', function () use (&$closed) {
            $closed = true;
        });

        $client->control->write(str_repeat('a', 1100000));
        $this->pause(0.2);

        $this->assertTrue($closed);
    }

    #[Test]
    public function it_closes_the_connection_when_the_client_does_not_speak_yamux()
    {
        $client = $this->connect();
        $closed = false;
        $client->connection->on('close', function () use (&$closed) {
            $closed = true;
        });

        $client->connection->write("this is not a yamux frame\r\n");
        $this->pause();

        $this->assertTrue($closed);
    }

    #[Test]
    public function it_forgets_the_tunnel_when_the_client_ends_the_control_channel()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $client->control->end();
        $this->pause();

        $this->assertCount(0, app(ConnectionManager::class)->getConnections());
    }

    #[Test]
    public function it_tells_the_client_about_the_maximum_connection_length()
    {
        $this->app['config']['expose-server.maximum_connection_length'] = 5;

        $client = $this->connect();
        $first = $this->await($client->share('127.0.0.1:8085', 'tunnel'));
        $second = $this->await($client->message());

        $this->assertSame('setMaximumConnectionLength', $first->event);
        $this->assertSame(5, $first->data->length);
        $this->assertSame('authenticated', $second->event);
    }

    #[Test]
    public function it_counts_protocol_two_clients_towards_the_connection_limit()
    {
        $this->app['config']['expose-server.maximum_open_connections_per_user'] = 1;

        $first = $this->connect();
        $this->assertSame('authenticated', $this->await($first->share('127.0.0.1:8085', 'one'))->event);

        $second = $this->connect();
        $this->assertSame('authenticationFailed', $this->await($second->share('127.0.0.1:8085', 'two'))->event);
    }

    #[Test]
    public function it_describes_the_connection_like_any_other()
    {
        $client = $this->connect('version=4.6.0&protocol=2&authToken=some-token');
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $connection = app(ConnectionManager::class)->getConnections()[0]->toArray();

        $this->assertSame('http', $connection['type']);
        $this->assertSame('127.0.0.1:8085', $connection['host']);
        $this->assertSame('127.0.0.1', $connection['remote_address']);
        $this->assertSame('tunnel', $connection['subdomain']);
        $this->assertSame('some-token', $connection['auth_token']);
        $this->assertSame('4.6.0', $connection['client_version']);
    }

    #[Test]
    public function it_keeps_serving_protocol_one_clients_next_to_protocol_two_clients()
    {
        $client = $this->connect();
        $this->await($client->share('127.0.0.1:8085', 'two'));

        $client->responder = function ($type, string $request) {
            return "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\ntwo";
        };

        $http = new \React\Http\HttpServer($this->loop, function () {
            return new \React\Http\Message\Response(200, [], 'one');
        });
        $socket = new \React\Socket\SocketServer('127.0.0.1:8085', [], $this->loop);
        $http->listen($socket);

        $this->app->singleton(\Expose\Client\Contracts\LogStorageContract::class, function () {
            return new \Expose\Client\Logger\DatabaseLogger();
        });

        (new \Expose\Client\Factory())->setLoop($this->loop)->setHost('127.0.0.1')->setPort(8080)->createClient()->createHttpServer();
        $legacy = app(\Expose\Client\Client::class);
        $legacy->shouldExit(false);
        $this->await($legacy->connectToServer('127.0.0.1:8085', 'one'));

        try {
            $one = $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'one.localhost']));
            $two = $this->await($this->browser->get('http://127.0.0.1:8080/', ['Host' => 'two.localhost']));
        } finally {
            $socket->close();
        }

        $this->assertSame('one', $one->getBody()->getContents());
        $this->assertSame('two', $two->getBody()->getContents());
    }

    #[Test]
    public function it_finishes_a_tcp_stream_without_resetting_it_when_the_visitor_is_done()
    {
        $this->app['config']['expose-server.allow_tcp_port_sharing'] = true;

        $client = $this->connect();
        $client->send('authenticate', ['type' => 'tcp', 'port' => 8085]);
        $message = $this->await($client->message());

        $connection = $this->await((new Connector([], $this->loop))->connect('127.0.0.1:'.$message->data->shared_port));
        $connection->end('all there is');
        $this->pause();

        // The data arrived and the stream was ended, not thrown away.
        $this->assertSame('all there is', $client->received[0][1]);
        $this->assertSame(['end'], $client->events[0]);

        $client->streams[0]->end('bye');
        $this->pause();

        $this->assertSame(['end', 'close'], $client->events[0]);
        $this->assertSame(1, $client->session->streamCount());
    }

    #[Test]
    public function it_closes_the_tcp_visitor_when_the_client_ends_the_stream()
    {
        $this->app['config']['expose-server.allow_tcp_port_sharing'] = true;

        $client = $this->connect();
        $client->send('authenticate', ['type' => 'tcp', 'port' => 8085]);
        $message = $this->await($client->message());

        $client->responder = function ($type, string $data, $stream) {
            return 'done';
        };

        $connection = $this->await((new Connector([], $this->loop))->connect('127.0.0.1:'.$message->data->shared_port));
        $received = '';
        $closed = false;
        $connection->on('data', function ($data) use (&$received) {
            $received .= $data;
        });
        $connection->on('close', function () use (&$closed) {
            $closed = true;
        });
        $connection->write('go');
        $this->pause();

        $this->assertSame('done', $received);
        $this->assertTrue($closed);
    }

    #[Test]
    public function it_refuses_tcp_sharing_when_it_is_not_allowed()
    {
        $client = $this->connect();
        $client->send('authenticate', ['type' => 'tcp', 'port' => 8085]);

        $this->assertSame('authenticationFailed', $this->await($client->message())->event);
    }

    /**
     * A visitor that talks to the server over a bare connection, for what a
     * HTTP client would not let through.
     */
    protected function visit(string $request): object
    {
        $visitor = new class {
            public $connection;
            public $closed = false;
            public $chunks = [];
            public $waiting = [];

            public function next()
            {
                if (count($this->chunks) > 0) {
                    return \React\Promise\resolve(array_shift($this->chunks));
                }

                return ($this->waiting[] = new Deferred())->promise();
            }
        };

        $visitor->connection = $this->await((new Connector([], $this->loop))->connect('127.0.0.1:8080'));
        $visitor->connection->on('data', function ($data) use ($visitor) {
            if (count($visitor->waiting) > 0) {
                array_shift($visitor->waiting)->resolve($data);
            } else {
                $visitor->chunks[] = $data;
            }
        });
        $visitor->connection->on('close', function () use ($visitor) {
            $visitor->closed = true;
        });
        $visitor->connection->write($request);

        return $visitor;
    }

    protected function pause(float $seconds = 0.05): void
    {
        $this->await(\React\Promise\Timer\sleep($seconds, $this->loop));
    }

    protected function connect(string $query = 'protocol=2'): ProtocolTwoClient
    {
        return $this->clients[] = $this->await(ProtocolTwoClient::connect($this->loop, $query));
    }
}
