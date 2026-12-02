<?php

namespace Expose\Server\Commands;

use Expose\Server\Factory;
use Expose\Server\RestartSignal;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use React\EventLoop\LoopInterface;

class ServeCommand extends Command
{
    protected $signature = 'serve {hostname=localhost} {host=0.0.0.0}  {--validateAuthTokens} {--port=8080} {--config=}';

    protected $description = 'Start the expose server';

    protected function loadConfiguration(string $configFile)
    {
        $configFile = realpath($configFile);

        throw_if(! file_exists($configFile), new InvalidArgumentException("Invalid config file {$configFile}"));

        $localConfig = require $configFile;
        config()->set('expose-server', $localConfig);
    }

    public function handle()
    {
        /** @var LoopInterface $loop */
        $loop = app(LoopInterface::class);

        if ($this->option('config')) {
            $this->loadConfiguration($this->option('config'));
        }

        $loop->futureTick(function () {
            $this->info('Expose server running on port '.$this->option('port').'.');
        });

        $validateAuthTokens = config('expose-server.validate_auth_tokens');

        if ($this->option('validateAuthTokens') === true) {
            $validateAuthTokens = true;
        }

        // Code and config are read once, so picking up a change means
        // starting again: "restart" asks for that, and the process manager
        // (Supervisor) brings the server back up after it stopped here.
        app(RestartSignal::class)->watch($loop, function () use ($loop) {
            $this->info('Restart requested, stopping the expose server.');

            $loop->stop();
        });

        (new Factory())
            ->setLoop($loop)
            ->setHost($this->argument('host'))
            ->setPort($this->option('port'))
            ->setHostname($this->argument('hostname'))
            ->validateAuthTokens($validateAuthTokens)
            ->createServer()
            ->run();
    }
}
