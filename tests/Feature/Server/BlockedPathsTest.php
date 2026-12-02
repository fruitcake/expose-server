<?php

namespace Tests\Feature\Server;

use Expose\Server\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use React\Promise\Deferred;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use Tests\Feature\TestCase;

class BlockedPathsTest extends TestCase
{
    /** @var Factory */
    protected $serverFactory;

    /** @var ProtocolTwoClient */
    protected $client;

    public function setUp(): void
    {
        parent::setUp();

        $this->app['config']['expose-server.subdomain'] = 'expose';
        $this->app['config']['expose-server.database'] = ':memory:';
        $this->app['config']['expose-server.validate_auth_tokens'] = false;
        $this->app['config']['expose-server.blocked_paths'] = ['/_debugbar', '/telescope/'];

        $this->serverFactory = new Factory();

        $this->serverFactory->setLoop($this->loop)
            ->setHost('127.0.0.1')
            ->setHostname('localhost')
            ->createServer();

        $this->client = $this->await(ProtocolTwoClient::connect($this->loop));
        $this->await($this->client->share('127.0.0.1:8085', 'tunnel'));

        $this->client->responder = function ($type, string $request) {
            return strpos($request, "\r\n\r\n") === false
                ? null
                : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
        };
    }

    public function tearDown(): void
    {
        $this->client->close();
        $this->await(\React\Promise\Timer\sleep(0.02, $this->loop));

        $this->serverFactory->getSocket()->close();

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('blockedPaths')]
    public function it_does_not_pass_on_requests_for_blocked_paths(string $path)
    {
        $this->assertSame('HTTP/1.1 403 Forbidden', $this->request($path));
        $this->assertCount(0, $this->client->received);
    }

    public static function blockedPaths(): array
    {
        return [
            'the path itself' => ['/_debugbar'],
            'with a trailing slash' => ['/_debugbar/'],
            'below it' => ['/_debugbar/open'],
            'deep below it' => ['/_debugbar/assets/javascript?v=1'],
            'with a query string' => ['/_debugbar?op=get'],
            'another case' => ['/_DebugBar/open'],
            'doubled slashes' => ['//_debugbar//open'],
            'an encoded character' => ['/%5Fdebugbar/open'],
            'an encoded slash' => ['/_debugbar%2Fopen'],
            'encoded twice' => ['/%255Fdebugbar/open'],
            'through a dot segment' => ['/foo/../_debugbar/open'],
            'through an encoded dot segment' => ['/foo/%2e%2e/_debugbar'],
            'a single dot segment' => ['/./_debugbar'],
            'behind the front controller' => ['/index.php/_debugbar/open'],
            'behind a front controller in a folder' => ['/public/index.php/_debugbar'],
            'a backslash' => ['/_debugbar\\open'],
            'a second blocked path' => ['/telescope/requests'],
            'a blocked path configured with a trailing slash' => ['/telescope'],
        ];
    }

    #[Test]
    #[DataProvider('allowedPaths')]
    public function it_passes_on_requests_for_other_paths(string $path)
    {
        $this->assertSame('HTTP/1.1 200 OK', $this->request($path));
        $this->assertCount(1, $this->client->received);
    }

    public static function allowedPaths(): array
    {
        return [
            'the root' => ['/'],
            'another path' => ['/dashboard'],
            'a path that only starts the same' => ['/_debugbarista'],
            'the name further down' => ['/docs/_debugbar'],
            'the name in the query string' => ['/search?q=/_debugbar'],
            'a dot segment that leaves the blocked path' => ['/_debugbar/../home'],
        ];
    }

    #[Test]
    #[DataProvider('pathsBlockedByDefault')]
    public function it_blocks_debugging_tools_and_private_files_by_default(string $path)
    {
        $this->app['config']['expose-server.blocked_paths'] = (require __DIR__.'/../../../config/expose-server.php')['blocked_paths'];

        $this->assertSame('HTTP/1.1 403 Forbidden', $this->request($path));
        $this->assertCount(0, $this->client->received);
    }

    public static function pathsBlockedByDefault(): array
    {
        return [
            ['/_debugbar/open'],
            ['/telescope'],
            ['/telescope/telescope-api/requests'],
            ['/clockwork/app'],
            ['/__clockwork/latest'],
            ['/horizon/api/stats'],
            ['/pulse'],
            ['/_ignition/execute-solution'],
            ['/log-viewer'],
            ['/_profiler/latest'],
            ['/_wdt/abc123'],
            ['/.env'],
            ['/.git/config'],
        ];
    }

    #[Test]
    public function it_does_not_block_paths_that_only_look_like_a_default_by_default()
    {
        $this->app['config']['expose-server.blocked_paths'] = (require __DIR__.'/../../../config/expose-server.php')['blocked_paths'];

        foreach (['/telescopes', '/.environment', '/.well-known/acme-challenge/x', '/pulse-check', '/'] as $path) {
            $this->assertSame('HTTP/1.1 200 OK', $this->request($path), $path);
        }
    }

    #[Test]
    public function it_blocks_nothing_when_no_paths_are_configured()
    {
        $this->app['config']['expose-server.blocked_paths'] = [];

        $this->assertSame('HTTP/1.1 200 OK', $this->request('/_debugbar/open'));
    }

    #[Test]
    public function it_ignores_a_blocked_path_that_would_block_everything()
    {
        $this->app['config']['expose-server.blocked_paths'] = ['/', ''];

        $this->assertSame('HTTP/1.1 200 OK', $this->request('/anything'));
    }

    #[Test]
    public function it_blocks_other_methods_as_well()
    {
        $this->assertSame('HTTP/1.1 403 Forbidden', $this->request('/_debugbar/open', 'POST'));
        $this->assertSame('HTTP/1.1 403 Forbidden', $this->request('/_debugbar/open', 'DELETE'));
        $this->assertCount(0, $this->client->received);
    }

    #[Test]
    public function it_does_not_block_the_admin_dashboard_of_the_server()
    {
        $this->app['config']['expose-server.blocked_paths'] = ['/users'];

        // Not a tunnel: the dashboard asks for a login as always.
        $this->assertSame('HTTP/1.1 401 Unauthorized', $this->request('/users', 'GET', 'expose.localhost'));
    }

    /**
     * Sends the request over a bare connection, because a HTTP client would
     * tidy up the path before sending it. Returns the status line.
     */
    protected function request(string $path, string $method = 'GET', string $host = 'tunnel.localhost'): string
    {
        $deferred = new Deferred();

        (new Connector([], $this->loop))->connect('127.0.0.1:8080')->then(function (ConnectionInterface $connection) use ($deferred, $path, $method, $host) {
            $response = '';

            $connection->on('data', function ($data) use (&$response) {
                $response .= $data;
            });
            $connection->on('close', function () use (&$response, $deferred) {
                $deferred->resolve(strtok($response, "\r\n"));
            });

            $connection->write("{$method} {$path} HTTP/1.1\r\nHost: {$host}\r\nContent-Length: 0\r\n\r\n");
        });

        return $this->await($deferred->promise());
    }
}
