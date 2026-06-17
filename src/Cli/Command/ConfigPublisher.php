<?php

namespace MonkeysLegion\Session\Cli\Command;

use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Traits\Cli;

#[CommandAttr('session:publish', 'Publish the session configuration file to the project config directory')]
class ConfigPublisher extends Command
{
    use Cli;

    /**
     * Execute the command.
     *
     * @return int
     */
    protected function handle(): int
    {
        $this->cliLine()->info('Publishing Session Configuration...')->print();

        $format = $this->choice('Which configuration format would you like to use?', ['mlc', 'php'], 0);
        $answers = [
            0 => 'mlc',
            1 => 'php'
        ];
        $src = __DIR__ . "/../../../config/session.{$answers[$format]}";
        $dest = "config/session.{$answers[$format]}";

        if ($this->publish($src, $dest)) {
            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
