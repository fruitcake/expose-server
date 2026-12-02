<?php

namespace Expose\Server\Connections;

use Evenement\EventEmitterTrait;
use Ratchet\ConnectionInterface;

class HttpConnection
{
    use EventEmitterTrait;

    /** A response head that is not complete by then is passed on as it is. */
    protected const MAX_HEAD_SIZE = 65536;

    /** @var ConnectionInterface */
    public $socket;

    /** What was received of a response head that is not complete yet. */
    protected $head = '';

    protected $headHandled = false;

    public function __construct(ConnectionInterface $socket)
    {
        $this->socket = $socket;
    }

    public function send($data)
    {
        $data = $this->headHandled ? (string) $data : $this->announceClose((string) $data);

        if ($data === '') {
            return;
        }

        $this->emit('data', [$data]);

        $this->socket->send($data);
    }

    public function close()
    {
        if (! $this->headHandled && $this->head !== '') {
            $this->headHandled = true;

            $this->socket->send($this->head);
        }

        $this->emit('close');

        $this->socket->close();
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->socket;
    }

    /**
     * The connection to the visitor is closed after the response, so the
     * response has to say so: a visitor that believes it can reuse the
     * connection sends its next request into a connection that is going away.
     * Responses that switch protocols (websockets) are left alone.
     */
    protected function announceClose(string $data): string
    {
        $this->head .= $data;
        $passed = '';

        while (true) {
            if (strncmp($this->head, 'HTTP/', min(5, strlen($this->head))) !== 0) {
                break;
            }

            $end = strpos($this->head, "\r\n\r\n");

            if ($end === false) {
                if (strlen($this->head) > self::MAX_HEAD_SIZE) {
                    break;
                }

                return $passed;
            }

            $lines = explode("\r\n", substr($this->head, 0, $end));

            if (! preg_match('#^HTTP/\d\.\d (\d{3})#', $lines[0], $status) || $status[1] === '101') {
                break;
            }

            // Interim responses (100 Continue, 103 Early Hints) are followed
            // by the head of the actual response.
            if ($status[1][0] === '1') {
                $passed .= substr($this->head, 0, $end + 4);
                $this->head = (string) substr($this->head, $end + 4);

                continue;
            }

            $kept = [];

            foreach ($lines as $line) {
                if (preg_match('/^connection\s*:(.*)$/i', $line, $connection)) {
                    if (stripos($connection[1], 'upgrade') !== false) {
                        break 2;
                    }

                    continue;
                }

                if (preg_match('/^keep-alive\s*:/i', $line)) {
                    continue;
                }

                $kept[] = $line;
            }

            $kept[] = 'Connection: close';

            $this->head = implode("\r\n", $kept).substr($this->head, $end);

            break;
        }

        $this->headHandled = true;

        $passed .= $this->head;
        $this->head = '';

        return $passed;
    }
}
