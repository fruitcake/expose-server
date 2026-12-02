<?php

namespace Expose\Server;

use React\EventLoop\LoopInterface;

/**
 * Lets one process ask a running server to stop, the way queue:restart does
 * for queue workers: the request is a timestamp in a file and the server
 * stops when that changes. The process manager starts it again.
 */
class RestartSignal
{
    /** @var string */
    protected $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? storage_path('framework/restart');
    }

    public function request(): void
    {
        if (! is_dir(dirname($this->path))) {
            mkdir(dirname($this->path), 0755, true);
        }

        file_put_contents($this->path, (string) hrtime(true), LOCK_EX);
    }

    public function current(): ?string
    {
        $value = @file_get_contents($this->path);

        return $value === false ? null : $value;
    }

    /**
     * Calls back once when a restart is requested after this was called. A
     * request from before the server started does not count.
     */
    public function watch(LoopInterface $loop, callable $callback, float $interval = 3): void
    {
        $seen = $this->current();

        $timer = $loop->addPeriodicTimer($interval, function () use (&$timer, $seen, $loop, $callback) {
            if ($this->current() === $seen) {
                return;
            }

            $loop->cancelTimer($timer);

            $callback();
        });
    }
}
