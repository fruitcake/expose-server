<?php

namespace Expose\Server\Commands;

use Expose\Server\RestartSignal;
use LaravelZero\Framework\Commands\Command;

class RestartCommand extends Command
{
    protected $signature = 'restart';

    protected $description = 'Stop the running expose server, so that the process manager starts it again';

    public function handle(RestartSignal $signal)
    {
        $signal->request();

        $this->info('Asked the expose server to restart.');
    }
}
