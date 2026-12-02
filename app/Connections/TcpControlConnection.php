<?php

namespace Expose\Server\Connections;

use Expose\Common\Http\QueryParameters;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\Frame;
use React\Socket\Server;

class TcpControlConnection extends ControlConnection
{
    public $proxy;
    public $proxyConnection;
    public $port;
    public $shared_port;
    public $shared_server;
    public $client_version;

    public function __construct(ConnectionInterface $socket, int $port, Server $sharedServer, string $clientId, string $authToken = '')
    {
        $this->socket = $socket;
        $this->client_id = $clientId;
        $this->shared_server = $sharedServer;
        $this->port = $port;
        $this->shared_at = now()->toDateTimeString();
        $this->shared_port = parse_url($sharedServer->getAddress(), PHP_URL_PORT);
        $this->authToken = $authToken;
        $this->client_version = QueryParameters::create($socket->httpRequest)->get('version');

        $this->configureServer($sharedServer);
    }

    public function setMaximumConnectionLength(int $maximumConnectionLength)
    {
        $this->socket->send(json_encode([
            'event' => 'setMaximumConnectionLength',
            'data' => [
                'length' => $maximumConnectionLength,
            ],
        ]));
    }

    public function registerProxy($requestId)
    {
        $this->socket->send(json_encode([
            'event' => 'createProxy',
            'data' => [
                'request_id' => $requestId,
                'client_id' => $this->client_id,
            ],
        ]));
    }

    public function registerTcpProxy($requestId)
    {
        $this->socket->send(json_encode([
            'event' => 'createTcpProxy',
            'data' => [
                'port' => $this->port,
                'tcp_request_id' => $requestId,
                'client_id' => $this->client_id,
            ],
        ]));
    }

    public function stop()
    {
        if (is_null($this->shared_server)) {
            return;
        }

        $this->shared_server->close();
        $this->shared_server = null;
    }

    public function close()
    {
        $this->socket->close();
    }

    public function toArray()
    {
        return [
            'type' => 'tcp',
            'port' => $this->port,
            'auth_token' => $this->authToken,
            'client_id' => $this->client_id,
            'client_version' => $this->client_version,
            'shared_port' => $this->shared_port,
            'shared_at' => $this->shared_at,
        ];
    }

    protected function configureServer(Server $sharedServer)
    {
        $requestId = uniqid();

        $sharedServer->on('connection', function (\React\Socket\ConnectionInterface $connection) use ($requestId) {
            if ($this->usesStreams()) {
                $this->forwardOverStream($connection);

                return;
            }

            $this->proxyConnection = $connection;

            $this->once('tcp_proxy_ready_'.$requestId, function (ConnectionInterface $proxy) use ($connection) {
                $this->proxy = $proxy;

                $connection->on('data', function ($data) use ($proxy) {
                    $binaryMsg = new Frame($data, true, Frame::OP_BINARY);
                    $proxy->send($binaryMsg);
                });

                $connection->resume();
            });

            $connection->pause();
            $this->registerTcpProxy($requestId);
        });
    }

    /**
     * Protocol 2: every connection to the shared port gets its own stream,
     * the client connects it to the local port named in the first line.
     */
    protected function forwardOverStream(\React\Socket\ConnectionInterface $connection)
    {
        try {
            $stream = $this->openStream();
        } catch (\RuntimeException $exception) {
            $connection->close();

            return;
        }

        $stream->on('data', function (string $data) use ($connection) {
            $connection->write($data);
        });
        $stream->on('end', function () use ($connection, $stream) {
            $stream->end();
            $connection->end();
        });
        $stream->on('close', function () use ($connection) {
            $connection->end();
        });

        $connection->on('data', function ($data) use ($stream) {
            $stream->write($data);
        });
        $connection->on('end', function () use ($stream) {
            $stream->end();
        });
        // Not a reset: that would make the client drop what it has not
        // passed on to the local port yet.
        $connection->on('close', function () use ($stream) {
            $stream->end();
        });

        $stream->write(json_encode(['type' => 'tcp', 'port' => $this->port])."\n");
    }
}
