<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests;

use MonkeysLegion\Session\Contracts\SessionDriverInterface;
use MonkeysLegion\Session\SessionManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SessionManagerTest extends TestCase
{
    /** @var SessionDriverInterface&MockObject */
    private $driver;
    private SessionManager $manager;

    protected function setUp(): void
    {
        $this->driver = $this->createMock(SessionDriverInterface::class);
        $this->manager = new SessionManager($this->driver);
    }

    public function testStartNewSession(): void
    {
        $this->driver->expects($this->once())
            ->method('lock')
            ->willReturn(true);

        $this->driver->expects($this->never())->method('read');

        $this->manager->start();
        $this->assertTrue($this->manager->isStarted());
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{40}\z/', $this->manager->getId());
        $this->assertNotSame('', $this->manager->token());
    }

    public function testStartExistingSession(): void
    {
        $id = str_repeat('a', 40);
        // v2 format: payload is just the attributes array
        $payload = serialize(['key' => 'val']);

        $this->driver->expects($this->once())
            ->method('lock')
            ->with($id)
            ->willReturn(true);

        $this->driver->expects($this->once())
            ->method('read')
            ->with($id)
            ->willReturn(['payload' => $payload, 'flash_data' => '[]']);

        $this->manager->id = $id;
        $this->manager->start();

        $this->assertSame($id, $this->manager->getId());
        $this->assertSame('val', $this->manager->get('key'));
    }

    #[DataProvider('invalidIds')]
    public function testInvalidCandidateNeverReachesStorage(string $id): void
    {
        $this->driver->expects($this->once())->method('lock')
            ->with($this->matchesRegularExpression('/\A[a-f0-9]{40}\z/'))
            ->willReturn(true);
        $this->driver->expects($this->never())->method('read');

        $this->manager->start($id);
        $this->assertNotSame($id, $this->manager->getId());
    }

    public static function invalidIds(): iterable
    {
        yield 'uppercase' => [str_repeat('A', 40)];
        yield 'non-hex' => [str_repeat('g', 40)];
        yield 'too short' => [str_repeat('a', 39)];
        yield 'trailing newline' => [str_repeat('a', 40) . "\n"];
        yield 'overlong' => [str_repeat('a', 10_000)];
    }

    public function testUnknownIdIsReleasedAndOnlyTheGeneratedIdIsSaved(): void
    {
        $candidate = str_repeat('b', 40);
        $operations = [];
        $this->driver->expects($this->exactly(2))->method('lock')
            ->willReturnCallback(static function (string $id) use (&$operations): bool {
                $operations[] = ['lock', $id];
                return true;
            });
        $this->driver->expects($this->once())->method('read')
            ->willReturnCallback(static function (string $id) use (&$operations): ?array {
                $operations[] = ['read', $id];
                return null;
            });
        $this->driver->expects($this->exactly(2))->method('unlock')
            ->willReturnCallback(static function (string $id) use (&$operations): bool {
                $operations[] = ['unlock', $id];
                return true;
            });

        $this->manager->start($candidate);
        $generated = $this->manager->getId();
        $this->assertNotSame($candidate, $generated);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{40}\z/', $generated);
        $this->assertSame([
            ['lock', $candidate], ['read', $candidate], ['unlock', $candidate], ['lock', $generated],
        ], $operations);

        $this->driver->expects($this->once())->method('write')->with($generated)->willReturn(true);
        $this->manager->save();
        $this->assertSame(['unlock', $generated], $operations[4]);
    }

    public function testExplicitFreshStartDoesNotReuseThePreviousSession(): void
    {
        $this->driver->method('lock')->willReturn(true);
        $this->driver->method('unlock')->willReturn(true);
        $this->driver->expects($this->never())->method('read');

        $this->manager->start();
        $previousId = $this->manager->getId();
        $this->manager->set('theme', 'dark');
        $this->manager->setUserId(42);
        $this->manager->save();

        $this->manager->start('');
        $this->assertNotSame($previousId, $this->manager->getId());
        $this->assertFalse($this->manager->has('theme'));
        $this->driver->expects($this->once())->method('write')->with(
            $this->manager->getId(),
            $this->anything(),
            ['ip_address' => null, 'user_agent' => null, 'user_id' => null, 'flash_data' => '[]'],
        )->willReturn(true);
        $this->manager->save();
    }

    public function testResetDiscardsUnsavedSessionAndReleasesLockOnce(): void
    {
        $this->driver->method('lock')->willReturn(true);
        $this->driver->expects(self::never())->method('write');
        $this->manager->start();
        $this->manager->set('theme', 'dark');
        $this->driver->expects(self::once())->method('unlock')->with($this->manager->getId())->willReturn(true);

        $this->manager->reset();
        $this->manager->reset();

        self::assertSame('', $this->manager->getId());
        self::assertFalse($this->manager->isStarted());
    }

    public function testSave(): void
    {
        $this->driver->method('lock')->willReturn(true);

        $this->manager->start();
        $this->manager->set('foo', 'bar');

        $this->driver->expects($this->once())
            ->method('write')
            ->with(
                $this->anything(),
                $this->callback(function ($p) {
                    $unserialized = unserialize($p);
                    // v2 format: NO _attributes wrapper
                    return isset($unserialized['foo']) && $unserialized['foo'] === 'bar';
                }),
                $this->anything()
            )
            ->willReturn(true);

        $this->driver->expects($this->once())
            ->method('unlock')
            ->willReturn(true);

        $this->manager->save();
        $this->assertFalse($this->manager->isStarted());
    }
}
