<?php

declare(strict_types=1);

namespace DataDog\AuditBundle\Tests\Command;

use DataDog\AuditBundle\Command\AuditLogDeleteOldLogsCommand;
use DataDog\AuditBundle\Tests\OrmTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Needs real servers: given SQLite, the command runs the MySQL statements, which SQLite cannot run.
 * A platform is skipped unless the URL of its database is in the environment. Use a disposable
 * database: the tables of the bundle and of the test entities are dropped and created again.
 */
class AuditLogDeleteOldLogsCommandTest extends OrmTestCase
{
    /** The command echoes the duration of every batch */
    private const BATCH_DURATIONS = '/^(\d+(\.\d+)?s )+$/';

    public static function databaseUrlVariableProvider(): array
    {
        return [
            'MySQL' => ['AUDIT_TEST_MYSQL_URL'],
            'PostgreSQL' => ['AUDIT_TEST_POSTGRESQL_URL'],
        ];
    }

    /**
     * @dataProvider databaseUrlVariableProvider
     */
    public function testDeletesTheOldLogsAndTheAssociationsUpToTheirHighestOne(string $databaseUrlVariable): void
    {
        $this->bootDatabase($databaseUrlVariable);
        // association 4 belongs to no log
        $this->insertAssociations(range(1, 7));
        $this->insertLog(1, '-2 years', 1, 2, 3);
        $this->insertLog(2, '-1 year', 5);
        $this->insertLog(3, '-1 day', 6, null, 7);

        $this->expectOutputRegex(self::BATCH_DURATIONS);
        $display = $this->deleteLogsOlderThanSixMonths();

        self::assertStringContainsString(' 2 records from audit_logs deleted!', $display);
        self::assertStringContainsString(' 5 records from audit_associations deleted!', $display);
        self::assertSame([3], $this->ids('audit_logs'));
        self::assertSame([6, 7], $this->ids('audit_associations'));
    }

    /**
     * @dataProvider databaseUrlVariableProvider
     */
    public function testDeletesNothingWhenNoLogIsOldEnough(string $databaseUrlVariable): void
    {
        $this->bootDatabase($databaseUrlVariable);
        $this->insertAssociations([1]);
        $this->insertLog(1, '-1 day', 1);

        $display = $this->deleteLogsOlderThanSixMonths();

        self::assertStringContainsString('No records to delete', $display);
        self::assertSame([1], $this->ids('audit_logs'));
        self::assertSame([1], $this->ids('audit_associations'));
    }

    /**
     * @dataProvider databaseUrlVariableProvider
     */
    public function testGoesOnBatchAfterBatchUntilNothingOldIsLeft(string $databaseUrlVariable): void
    {
        $this->bootDatabase($databaseUrlVariable);
        // one more than a batch holds
        $this->insertAssociations(range(1, 10002));
        // the command starts from the newest old log, so no two logs may share a time
        $yearAgo = new \DateTimeImmutable('-1 year', new \DateTimeZone('UTC'));
        $insert = <<<'SQL'
            INSERT INTO audit_logs (id, source_id, action, tbl, logged_at)
            VALUES
            SQL;
        foreach (array_chunk(range(1, 10001), 1000) as $ids) {
            $rows = array_map(static fn (int $id): string => sprintf(
                "(%d, %d, 'update', 'post', '%s')",
                $id,
                $id,
                $yearAgo->modify(sprintf('+%d seconds', $id))->format('Y-m-d H:i:s')
            ), $ids);
            $this->getConnection()->executeStatement($insert.' '.implode(', ', $rows));
        }
        $this->insertLog(10002, '-1 day', 10002);

        $this->expectOutputRegex(self::BATCH_DURATIONS);
        $display = $this->deleteLogsOlderThanSixMonths();

        self::assertStringContainsString(' 10001 records from audit_logs deleted!', $display);
        self::assertStringContainsString(' 10001 records from audit_associations deleted!', $display);
        self::assertSame([10002], $this->ids('audit_logs'));
        self::assertSame([10002], $this->ids('audit_associations'));
    }

    /**
     * Flushes that run at the same time can give a newer log lower association ids than an older log has.
     * PostgreSQL keeps checking the foreign keys, so the associations of the remaining logs have to stay.
     */
    public function testKeepsAssociationsThatRemainingLogsReferToOnPostgreSql(): void
    {
        $this->bootDatabase('AUDIT_TEST_POSTGRESQL_URL');
        $this->insertAssociations(range(1, 6));
        $this->insertLog(1, '-1 year', 2, 4, 6);
        $this->insertLog(2, '-1 day', 1, 3, 5);

        $this->expectOutputRegex(self::BATCH_DURATIONS);
        $display = $this->deleteLogsOlderThanSixMonths();

        self::assertStringContainsString(' 1 records from audit_logs deleted!', $display);
        self::assertStringContainsString(' 3 records from audit_associations deleted!', $display);
        self::assertSame([2], $this->ids('audit_logs'));
        self::assertSame([1, 3, 5], $this->ids('audit_associations'));
    }

    private function bootDatabase(string $databaseUrlVariable): void
    {
        $databaseUrl = (string) getenv($databaseUrlVariable);
        if ($databaseUrl === '') {
            self::markTestSkipped(sprintf('Set %s to run this test', $databaseUrlVariable));
        }

        $this->bootKernel([], ['url' => $databaseUrl]);
        $this->resetDatabase();
    }

    private function deleteLogsOlderThanSixMonths(): string
    {
        $commandTester = new CommandTester(new AuditLogDeleteOldLogsCommand($this->getConnection()));
        self::assertSame(0, $commandTester->execute(['--retention-period' => 'P6M']));

        return $commandTester->getDisplay();
    }

    private function insertAssociations(array $ids): void
    {
        $insert = <<<'SQL'
            INSERT INTO audit_associations (id, typ, fk, class)
            VALUES
            SQL;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = array_map(static fn (int $id): string => sprintf("(%d, 'post', 1, 'Post')", $id), $chunk);
            $this->getConnection()->executeStatement($insert.' '.implode(', ', $rows));
        }
    }

    private function insertLog(int $id, string $loggedAt, int $sourceId, ?int $targetId = null, ?int $blameId = null): void
    {
        $this->getConnection()->insert('audit_logs', [
            'id' => $id,
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'blame_id' => $blameId,
            'action' => 'update',
            'tbl' => 'post',
            'logged_at' => (new \DateTime($loggedAt))->format('Y-m-d H:i:s'),
        ]);
    }

    private function ids(string $table): array
    {
        $select = <<<'SQL'
            SELECT id
            FROM %s
            ORDER BY id
            SQL;

        return array_map('intval', $this->getConnection()->fetchFirstColumn(sprintf($select, $table)));
    }

    private function getConnection(): Connection
    {
        return $this->getDoctrine()->getConnection();
    }
}
