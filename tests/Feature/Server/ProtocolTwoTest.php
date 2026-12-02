<?php

namespace Tests\Feature\Server;

use Expose\Server\Contracts\ConnectionManager;
use Expose\Server\Factory;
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

    /** @test */
    public function it_answers_the_handshake_with_the_protocol_version()
    {
        $client = $this->connect();

        $this->assertStringContainsString('HTTP/1.1 101', $client->handshake);
        $this->assertStringContainsString('X-Expose-Protocol: 2', $client->handshake);
    }

    /** @test */
    public function it_does_not_offer_the_protocol_to_clients_that_did_not_ask_for_it()
    {
        $client = $this->connect('version=3.0.0');

        $this->assertStringContainsString('HTTP/1.1 101', $client->handshake);
        $this->assertStringNotContainsStringIgnoringCase('X-Expose-Protocol', $client->handshake);
    }

    /** @test */
    public function it_authenticates_on_the_control_channel()
    {
        $client = $this->connect();

        $message = $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('authenticated', $message->event);
        $this->assertSame('tunnel', $message->data->subdomain);
        $this->assertSame('localhost', $message->data->server_host);
        $this->assertNotEmpty($message->data->client_id);
    }

    /** @test */
    public function it_keeps_track_of_the_client_version()
    {
        $client = $this->connect('version=4.6.0&protocol=2');
        $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $connections = app(ConnectionManager::class)->getConnections();

        $this->assertCount(1, $connections);
        $this->assertSame('4.6.0', $connections[0]->client_version);
        $this->assertTrue($connections[0]->usesStreams());
    }

    /** @test */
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

    /** @test */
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

    /** @test */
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

    /** @test */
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

    /** @test */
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

    /** @test */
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

    /** @test */
    public function it_rejects_a_subdomain_that_is_already_in_use()
    {
        $first = $this->connect();
        $this->await($first->share('127.0.0.1:8085', 'tunnel'));

        $second = $this->connect();
        $message = $this->await($second->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('subdomainTaken', $message->event);
    }

    /** @test */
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

    /** @test */
    public function it_rejects_invalid_auth_tokens()
    {
        $this->app['config']['expose-server.validate_auth_tokens'] = true;

        $client = $this->connect('protocol=2&authToken=nope');
        $message = $this->await($client->share('127.0.0.1:8085', 'tunnel'));

        $this->assertSame('authenticationFailed', $message->event);
    }

    /** @test */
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

    protected function connect(string $query = 'protocol=2'): ProtocolTwoClient
    {
        return $this->clients[] = $this->await(ProtocolTwoClient::connect($this->loop, $query));
    }
}
