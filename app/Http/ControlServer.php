<?php

namespace Expose\Server\Http;

use Expose\Common\Http\QueryParameters;
use Expose\Server\Connections\StreamControlSocket;
use Expose\Server\Yamux\Session;
use Expose\Server\Yamux\Stream;
use GuzzleHttp\Psr7\Message;
use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServerInterface;
use Ratchet\WebSocket\MessageComponentInterface;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\LoopInterface;

/**
 * Entry point for client connections. Protocol 1 clients talk websocket and
 * are handed to Ratchet. Protocol 2 clients (Expose 4) ask for it with
 * "protocol=2": they get the websocket handshake with an X-Expose-Protocol
 * header and from then on speak yamux on the bare connection, with the first
 * stream as the control channel.
 */
class ControlServer implements HttpServerInterface
{
    public const PROTOCOL_VERSION = 2;

    protected const MAX_MESSAGE_SIZE = 1048576;

    /** @var MessageComponentInterface */
    protected $controller;

    /** @var WsServer */
    protected $webSocketServer;

    /** @var ServerNegotiator */
    protected $negotiator;

    /** @var \SplObjectStorage<ConnectionInterface, Session> */
    protected $sessions;

    public function __construct(MessageComponentInterface $controller)
    {
        $this->controller = $controller;
        $this->webSocketServer = new WsServer($controller);
        $this->negotiator = new ServerNegotiator(new RequestVerifier);
        $this->sessions = new \SplObjectStorage;
    }

    public function onOpen(ConnectionInterface $connection, ?RequestInterface $request = null)
    {
        if (! $this->wantsStreams($request)) {
            return $this->webSocketServer->onOpen($connection, $request);
        }

        $response = $this->negotiator->handshake($request)
            ->withHeader('X-Expose-Protocol', (string) self::PROTOCOL_VERSION);

        $connection->send(Message::toString($response));

        if ($response->getStatusCode() !== 101) {
            return $connection->close();
        }

        $session = new Session(
            function (string $data) use ($connection) {
                $connection->send($data);
            },
            function () use ($connection) {
                $connection->close();
            }
        );

        $this->sessions->offsetSet($connection, $session);

        $session->once('stream', function (Stream $control) use ($session, $connection, $request) {
            $this->openControlChannel($session, $control, $connection, $request);
        });
    }

    public function onMessage(ConnectionInterface $from, $msg)
    {
        if ($this->sessions->offsetExists($from)) {
            $this->sessions[$from]->feed($msg);

            return;
        }

        $this->webSocketServer->onMessage($from, $msg);
    }

    public function onClose(ConnectionInterface $connection)
    {
        if ($this->sessions->offsetExists($connection)) {
            $session = $this->sessions[$connection];
            $this->sessions->offsetUnset($connection);

            $session->close();

            return;
        }

        $this->webSocketServer->onClose($connection);
    }

    public function onError(ConnectionInterface $connection, \Exception $e)
    {
        if ($this->sessions->offsetExists($connection)) {
            $connection->close();

            return;
        }

        $this->webSocketServer->onError($connection, $e);
    }

    public function enableKeepAlive(LoopInterface $loop, int $interval = 30)
    {
        $this->webSocketServer->enableKeepAlive($loop, $interval);

        $loop->addPeriodicTimer($interval, function () {
            foreach ($this->sessions as $connection) {
                $this->sessions[$connection]->keepAlive();
            }
        });
    }

    protected function wantsStreams(?RequestInterface $request): bool
    {
        return ! is_null($request)
            && (int) QueryParameters::create($request)->get('protocol') === self::PROTOCOL_VERSION;
    }

    protected function openControlChannel(Session $session, Stream $control, ConnectionInterface $connection, RequestInterface $request)
    {
        $socket = new StreamControlSocket($session, $control, $request, $connection->remoteAddress ?? null);

        $this->controller->onOpen($socket);

        $buffer = '';

        $control->on('data', function (string $data) use (&$buffer, $socket, $session) {
            $buffer .= $data;

            while (($position = strpos($buffer, "\n")) !== false) {
                $message = substr($buffer, 0, $position);
                $buffer = (string) substr($buffer, $position + 1);

                if (trim($message) !== '') {
                    $this->controller->onMessage($socket, $message);
                }
            }

            if (strlen($buffer) > self::MAX_MESSAGE_SIZE) {
                $session->close();
            }
        });

        // Without its control channel a session is of no use to either side.
        $control->on('close', function () use ($session) {
            $session->close();
        });

        $control->on('end', function () use ($session) {
            $session->close();
        });

        $session->on('close', function () use ($socket) {
            $this->controller->onClose($socket);
        });
    }
}
