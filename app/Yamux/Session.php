<?php

namespace Expose\Server\Yamux;

use Evenement\EventEmitter;

/**
 * A yamux session on top of a single connection, as used by version 2 of the
 * Expose protocol. It only knows about bytes: whoever owns the connection
 * feeds it what was received and gives it a callback to write with.
 *
 * Emits "stream" for every stream the other side opens and "close" once.
 *
 * @see https://github.com/hashicorp/yamux/blob/master/spec.md
 */
class Session extends EventEmitter
{
    public const TYPE_DATA = 0;
    public const TYPE_WINDOW_UPDATE = 1;
    public const TYPE_PING = 2;
    public const TYPE_GO_AWAY = 3;

    public const FLAG_SYN = 1;
    public const FLAG_ACK = 2;
    public const FLAG_FIN = 4;
    public const FLAG_RST = 8;

    public const INITIAL_WINDOW = 262144;

    protected const HEADER_SIZE = 12;

    /** A data frame can never be larger than the window, anything above is not yamux. */
    protected const MAX_FRAME_SIZE = self::INITIAL_WINDOW;

    /** @var callable */
    protected $writer;

    /** @var callable */
    protected $closer;

    /** @var Stream[] */
    protected $streams = [];

    protected $buffer = '';

    protected $feeding = false;

    protected $nextStreamId;

    protected $remoteParity;

    protected $closed = false;

    protected $pingId = 0;

    protected $awaitingPong = false;

    /**
     * @param  callable  $writer  receives the bytes to put on the connection
     * @param  callable  $closer  closes the connection
     * @param  bool  $client  whether this side dialed the connection: clients use odd stream ids, servers even ones
     */
    public function __construct(callable $writer, callable $closer, bool $client = false)
    {
        $this->writer = $writer;
        $this->closer = $closer;
        $this->nextStreamId = $client ? 1 : 2;
        $this->remoteParity = $client ? 0 : 1;
    }

    public function feed(string $data): void
    {
        if ($this->closed) {
            return;
        }

        $this->buffer .= $data;

        // Handling a frame can make the other side answer before this returns
        // (when both ends live in one process). That answer is picked up by
        // the loop that is already running instead of by a second one.
        if ($this->feeding) {
            return;
        }

        $this->feeding = true;
        $offset = 0;

        while (! $this->closed && strlen($this->buffer) - $offset >= self::HEADER_SIZE) {
            $header = unpack('Cversion/Ctype/nflags/Nstream/Nlength', $this->buffer, $offset);

            if ($header['version'] !== 0 || $header['type'] > self::TYPE_GO_AWAY) {
                $this->close();

                break;
            }

            $payload = '';

            if ($header['type'] === self::TYPE_DATA) {
                if ($header['length'] > self::MAX_FRAME_SIZE) {
                    $this->close();

                    break;
                }

                if (strlen($this->buffer) - $offset < self::HEADER_SIZE + $header['length']) {
                    break;
                }

                $payload = substr($this->buffer, $offset + self::HEADER_SIZE, $header['length']);
            }

            $offset += self::HEADER_SIZE + strlen($payload);

            $this->handleFrame($header['type'], $header['flags'], $header['stream'], $header['length'], $payload);
        }

        $this->feeding = false;
        $this->buffer = $this->closed ? '' : (string) substr($this->buffer, $offset);
    }

    public function open(): Stream
    {
        if ($this->closed) {
            throw new \RuntimeException('The yamux session is closed.');
        }

        $id = $this->nextStreamId;
        $this->nextStreamId += 2;

        $stream = $this->streams[$id] = new Stream($this, $id);

        $this->sendFrame(self::TYPE_WINDOW_UPDATE, self::FLAG_SYN, $id, 0);

        return $stream;
    }

    /**
     * Sends a ping, or closes the session when the previous one was never
     * answered. Meant to be called on an interval.
     */
    public function keepAlive(): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->awaitingPong) {
            $this->close();

            return;
        }

        $this->awaitingPong = true;
        $this->pingId = ($this->pingId + 1) & 0xFFFFFFFF;

        $this->sendFrame(self::TYPE_PING, self::FLAG_SYN, 0, $this->pingId);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function streamCount(): int
    {
        return count($this->streams);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->buffer = '';

        $streams = $this->streams;
        $this->streams = [];

        foreach ($streams as $stream) {
            $stream->sessionClosed();
        }

        ($this->closer)();

        $this->emit('close');
        $this->removeAllListeners();
    }

    /** @internal */
    public function sendFrame(int $type, int $flags, int $streamId, int $length, string $payload = ''): void
    {
        if ($this->closed) {
            return;
        }

        ($this->writer)(pack('CCnNN', 0, $type, $flags, $streamId, $length).$payload);
    }

    /** @internal */
    public function forget(Stream $stream): void
    {
        unset($this->streams[$stream->id()]);
    }

    protected function handleFrame(int $type, int $flags, int $streamId, int $length, string $payload): void
    {
        if ($type === self::TYPE_PING) {
            if ($flags & self::FLAG_SYN) {
                $this->sendFrame(self::TYPE_PING, self::FLAG_ACK, 0, $length);
            } elseif ($flags & self::FLAG_ACK) {
                $this->awaitingPong = false;
            }

            return;
        }

        if ($type === self::TYPE_GO_AWAY || $streamId === 0) {
            $this->close();

            return;
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($flags & self::FLAG_SYN) {
            if (! is_null($stream) || $streamId % 2 !== $this->remoteParity) {
                $this->close();

                return;
            }

            $stream = $this->streams[$streamId] = new Stream($this, $streamId);

            $this->sendFrame(self::TYPE_WINDOW_UPDATE, self::FLAG_ACK, $streamId, 0);

            $this->emit('stream', [$stream]);
        }

        // Frames for a stream that was already closed on our side may still be
        // in flight, the payload has been consumed so they can be dropped.
        if (is_null($stream)) {
            return;
        }

        if ($flags & self::FLAG_RST) {
            $stream->handleReset();

            return;
        }

        if ($type === self::TYPE_WINDOW_UPDATE) {
            $stream->handleWindowUpdate($length);
        } elseif ($payload !== '' && ! $stream->handleData($payload)) {
            $this->close();

            return;
        }

        if ($flags & self::FLAG_FIN) {
            $stream->handleEnd();
        }
    }
}
