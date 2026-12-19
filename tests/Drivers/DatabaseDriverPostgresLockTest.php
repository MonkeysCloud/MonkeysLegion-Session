<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests\Drivers;

use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Database\Contracts\ConnectionManagerInterface;
use MonkeysLegion\Database\Types\DatabaseDriver as DriverType;
use MonkeysLegion\Session\Drivers\DatabaseDriver;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class DatabaseDriverPostgresLockTest extends TestCase
{
    /**
     * @param list<int> $lockResults Values returned by fetchColumn(), in order.
     *                               The last value is reused once the list runs out.
     */
    private function driverWithLockResults(array $lockResults, int &$calls, string &$sql): DatabaseDriver
    {
        $statements = [];
        foreach ($lockResults as $result) {
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetchColumn')->willReturn($result);
            $statements[] = $statement;
        }
        $lastStatement = $statements[array_key_last($statements)];

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('getDriver')->willReturn(DriverType::PostgreSQL);
        $conn->method('query')->willReturnCallback(
            static function (string $query) use (&$calls, &$sql, &$statements, $lastStatement): PDOStatement {
                $calls++;
                $sql = $query;

                return array_shift($statements) ?? $lastStatement;
            },
        );

        $manager = $this->createStub(ConnectionManagerInterface::class);
        $manager->method('getDefaultConnectionName')->willReturn('test');
        $manager->method('connection')->willReturn($conn);

        return new DatabaseDriver($manager, ['table' => 'sessions']);
    }

    public function testPostgresLockRetriesUntilAcquired(): void
    {
        $calls = 0;
        $sql = '';
        $driver = $this->driverWithLockResults([0, 0, 1], $calls, $sql);

        self::assertTrue($driver->lock('sess_id', 5));
        self::assertSame(3, $calls);
        self::assertSame('SELECT pg_try_advisory_lock(hashtext(:name))', $sql);
    }

    public function testPostgresLockStopsAfterTimeout(): void
    {
        $calls = 0;
        $sql = '';
        $driver = $this->driverWithLockResults([0], $calls, $sql);

        self::assertFalse($driver->lock('sess_id', 1));
        self::assertGreaterThanOrEqual(2, $calls, 'A failed attempt must be retried while time remains.');
        self::assertSame('SELECT pg_try_advisory_lock(hashtext(:name))', $sql);
    }
}
