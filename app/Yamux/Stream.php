<?php

namespace Expose\Server\Yamux;

use Evenement\EventEmitter;

/**
 * One multiplexed stream of a yamux session.
 *
 * Emits "data" with the received bytes, "end" when the other side finished
 * sending and "close" once the stream is gone in both directions.
 */
class Stream extends EventEmitter
{
    protected const MAX_CHUNK_SIZE = 32768;

    /** @var Session */
    protected $session;

    protected $id;

    protected $sendWindow = Session::INITIAL_WINDOW;

    protected $receiveWindow = Session::INITIAL_WINDOW;

    protected $queue = '';

    protected $ending = false;

    protected $localClosed = false;

    protected $remoteClosed = false;

    protected $closed = false;

    public function __construct(Session $session, int $id)
    {
        $this->session = $session;
        $this->id = $id;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function isWritable(): bool
    {
        return ! $this->closed && ! $this->localClosed && ! $this->ending;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function write(string $data): void
    {
        if (! $this->isWritable() || $data === '') {
            return;
        }

        $this->queue .= $data;

        $this->flush();
    }

    /**
     * Finish sending: what is queued still goes out, the other side can keep
     * sending until it finishes as well.
     */
    public function end(string $data = ''): void
    {
        if (! $this->isWritable()) {
            return;
        }

        $this->queue .= $data;
        $this->ending = true;

        $this->flush();
    }

    /**
     * Give up on the stream in both directions.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        if (! $this->localClosed || ! $this->remoteClosed) {
            $this->session->sendFrame(Session::TYPE_WINDOW_UPDATE, Session::FLAG_RST, $this->id, 0);
        }

        $this->finish();
    }

    /** @internal */
    public function handleData(string $data): bool
    {
        $length = strlen($data);

        if ($length > $this->receiveWindow) {
            return false;
        }

        $this->receiveWindow -= $length;

        $this->emit('data', [$data]);

        // Data is handed on as soon as it arrives, so the window can be given
        // back right away. Like the reference implementation this waits until
        // half of it is used, to not answer every frame with an update.
        $delta = Session::INITIAL_WINDOW - $this->receiveWindow;

        if (! $this->closed && ! $this->remoteClosed && $delta >= Session::INITIAL_WINDOW / 2) {
            $this->receiveWindow += $delta;
            $this->session->sendFrame(Session::TYPE_WINDOW_UPDATE, 0, $this->id, $delta);
        }

        return true;
    }

    /** @internal */
    public function handleWindowUpdate(int $delta): void
    {
        $this->sendWindow += $delta;

        $this->flush();
    }

    /** @internal */
    public function handleEnd(): void
    {
        if ($this->closed || $this->remoteClosed) {
            return;
        }

        $this->remoteClosed = true;

        $this->emit('end');

        if ($this->localClosed) {
            $this->finish();
        }
    }

    /** @internal */
    public function handleReset(): void
    {
        $this->localClosed = $this->remoteClosed = true;

        $this->finish();
    }

    /** @internal */
    public function sessionClosed(): void
    {
        $this->localClosed = $this->remoteClosed = true;

        $this->finish();
    }

    protected function flush(): void
    {
        while ($this->queue !== '' && $this->sendWindow > 0 && ! $this->closed) {
            $chunk = substr($this->queue, 0, min($this->sendWindow, self::MAX_CHUNK_SIZE));
            $this->queue = (string) substr($this->queue, strlen($chunk));
            $this->sendWindow -= strlen($chunk);

            $this->session->sendFrame(Session::TYPE_DATA, 0, $this->id, strlen($chunk), $chunk);
        }

        if ($this->ending && $this->queue === '' && ! $this->localClosed && ! $this->closed) {
            $this->localClosed = true;

            $this->session->sendFrame(Session::TYPE_WINDOW_UPDATE, Session::FLAG_FIN, $this->id, 0);

            if ($this->remoteClosed) {
                $this->finish();
            }
        }
    }

    protected function finish(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->queue = '';

        $this->session->forget($this);

        $this->emit('close');
        $this->removeAllListeners();
    }
}
