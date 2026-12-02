<?php

namespace Tests\Feature;

use Expose\Server\RestartSignal;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\TestCase;

class ReloadCommandTest extends TestCase
{
    protected $path;

    public function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/expose-reload-'.bin2hex(random_bytes(6)).'/signal';

        $this->app->instance(RestartSignal::class, new RestartSignal($this->path));
    }

    public function tearDown(): void
    {
        @unlink($this->path);
        @rmdir(dirname($this->path));

        parent::tearDown();
    }

    #[Test]
    public function the_restart_command_asks_the_server_to_restart()
    {
        $this->artisan('restart')->assertExitCode(0);

        $this->assertNotNull((new RestartSignal($this->path))->current());
    }

    #[Test]
    public function the_reload_command_restarts_the_server_too()
    {
        $this->artisan('reload')->assertExitCode(0);

        $this->assertNotNull((new RestartSignal($this->path))->current());
    }

    #[Test]
    public function the_reload_command_can_skip_the_server()
    {
        $this->artisan('reload', ['--except' => 'expose'])->assertExitCode(0);

        $this->assertNull((new RestartSignal($this->path))->current());
    }
}
