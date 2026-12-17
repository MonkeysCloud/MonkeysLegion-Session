<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests;

use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Session\Cli\Command\ConfigPublisher;
use PHPUnit\Framework\TestCase;

final class ConfigPublisherTest extends TestCase
{
    public function testPublisherCanBeDiscoveredWithTheInstalledCli(): void
    {
        self::assertTrue(is_subclass_of(ConfigPublisher::class, Command::class));
    }
}
