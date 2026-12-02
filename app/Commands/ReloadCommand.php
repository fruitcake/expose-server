<?php

namespace Expose\Server\Commands;

use Illuminate\Foundation\Console\ReloadCommand as BaseReloadCommand;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'reload')]
class ReloadCommand extends BaseReloadCommand
{
    /**
     * Laravel's own list starts with the queue and the scheduler, which
     * this application does not have. What is left is what the service
     * providers registered, such as the restart of the expose server.
     */
    public function getReloadTasks()
    {
        return ServiceProvider::$reloadCommands;
    }
}
