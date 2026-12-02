<?php

namespace Tests\Feature;

use Expose\Server\RestartSignal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;

class RestartSignalTest extends TestCase
{
    protected $path;

    public function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/expose-restart-'.bin2hex(random_bytes(6)).'/signal';
    }

    public function tearDown(): void
    {
        @unlink($this->path);
        @rmdir(dirname($this->path));

        parent::tearDown();
    }

    #[Test]
    public function it_has_no_value_before_a_restart_was_ever_requested()
    {
        $this->assertNull((new RestartSignal($this->path))->current());
    }

    #[Test]
    public function it_changes_with_every_request()
    {
        $signal = new RestartSignal($this->path);

        $signal->request();
        $first = $signal->current();

        $signal->request();

        $this->assertNotNull($first);
        $this->assertNotSame($first, $signal->current());
    }

    #[Test]
    public function it_tells_a_watching_server_once_when_a_restart_is_requested()
    {
        $loop = new StreamSelectLoop();
        $calls = 0;

        (new RestartSignal($this->path))->watch($loop, function () use (&$calls) {
            $calls++;
        }, 0.01);

        // Another process asks for the restart, twice.
        $loop->addTimer(0.03, function () {
            (new RestartSignal($this->path))->request();
        });
        $loop->addTimer(0.06, function () {
            (new RestartSignal($this->path))->request();
        });
        $loop->addTimer(0.12, function () use ($loop) {
            $loop->stop();
        });
        $loop->run();

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function it_does_not_act_on_a_request_from_before_the_server_started()
    {
        (new RestartSignal($this->path))->request();

        $loop = new StreamSelectLoop();
        $calls = 0;

        (new RestartSignal($this->path))->watch($loop, function () use (&$calls) {
            $calls++;
        }, 0.01);

        $loop->addTimer(0.06, function () use ($loop) {
            $loop->stop();
        });
        $loop->run();

        $this->assertSame(0, $calls);
    }
}
