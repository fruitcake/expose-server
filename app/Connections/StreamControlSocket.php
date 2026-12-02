<?php

namespace Expose\Server\Connections;

use Expose\Server\Yamux\Session;
use Expose\Server\Yamux\Stream;
use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;

/**
 * The control channel of a protocol 2 client: the first yamux stream, on
 * which both sides send one JSON message per line. To the rest of the server
 * it looks like the websocket connection of a protocol 1 client.
 */
#[\AllowDynamicProperties]
class StreamControlSocket implements ConnectionInterface
{
    /** @var RequestInterface */
    public $httpRequest;

    public $remoteAddress;

    /** @var Session */
    protected $session;

    /** @var Stream */
    protected $control;

    public function __construct(Session $session, Stream $control, RequestInterface $httpRequest, ?string $remoteAddress)
    {
        $this->session = $session;
        $this->control = $control;
        $this->httpRequest = $httpRequest;
        $this->remoteAddress = $remoteAddress;
    }

    public function send($data)
    {
        $this->control->write($data."\n");

        return $this;
    }

    public function close()
    {
        $this->session->close();
    }

    public function openStream(): Stream
    {
        return $this->session->open();
    }
}
