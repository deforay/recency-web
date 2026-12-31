<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\AuditRecencyTable;
use Application\Model\RecencyTable;
use Application\Service\CommonService;
use Laminas\Db\Adapter\Adapter;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The browser sends these values. They must not change the SQL. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class QueryValuesTest extends TestCase
{
    private const ALL = "x' OR '1'='1";

    private Adapter $db;

    protected function setUp(): void
    {
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        foreach ([
            "ATTACH ':memory:' AS INFORMATION_SCHEMA",
            'CREATE TABLE INFORMATION_SCHEMA.COLUMNS (COLUMN_NAME, table_name, ordinal_position, table_schema)',
            'CREATE TABLE recency (recency_id INTEGER, sample_id, patient_id, manifest_id INTEGER, term_outcome, facility_id INTEGER, testing_facility_id INTEGER, tester_name)',
            'CREATE TABLE audit_recency (sample_id, patient_id)',
            'CREATE TABLE test_kit_information (kit_lot_no, kit_expiry_date, status)',
            "INSERT INTO recency VALUES (1, 'S-1', 'P-1', NULL, NULL, 1, 5, 'Pat O''Test'), (2, 'S-2', 'P-2', NULL, NULL, 1, 6, 'Other'), (3, 'S-3', 'P-3', 4, NULL, 1, 5, 'Other')",
            "INSERT INTO audit_recency VALUES ('S-1', 'P-1'), ('S-2', 'P-2')",
            "INSERT INTO test_kit_information VALUES ('old', '2026-01-01', 'active'), ('new', '2026-12-31', 'active')",
        ] as $statement) {
            $this->db->query($statement, Adapter::QUERY_MODE_EXECUTE);
        }
    }

    public function testTheAuditTrailReadsTheColumnsOfItsOwnDatabase(): void
    {
        $this->db->query("INSERT INTO INFORMATION_SCHEMA.COLUMNS VALUES ('sample_id', 'recency', 1, 'main'), ('old_column', 'recency', 2, 'copy'), ('revision', 'audit_recency', 1, 'main'), ('old_column', 'audit_recency', 2, 'copy')", Adapter::QUERY_MODE_EXECUTE);

        $details = (new AuditRecencyTable($this->db))->getAuditRecencyDetails(['sampleCode' => 'S-1']);

        $this->assertSame(['sample_id'], array_column($details['recencyColumns'], 'COLUMN_NAME'));
        $this->assertSame(['revision'], array_column($details['auditColumns'], 'COLUMN_NAME'));
    }

    private function samples(array $rows): array
    {
        return array_column($rows, 'sample_id');
    }

    public function testTheAuditTrailFindsOnlyTheTypedSample(): void
    {
        $audit = new AuditRecencyTable($this->db);
        foreach (['S-1', 'P-1'] as $typed) {
            $found = $audit->getAuditRecencyDetails(['sampleCode' => $typed]);
            self::assertSame(['S-1'], $this->samples($found['auditInfo']));
            self::assertSame('S-1', $found['currentRecord']['sample_id']);
        }
        $found = $audit->getAuditRecencyDetails(['sampleCode' => self::ALL]);
        self::assertSame([], $found['auditInfo']);
        self::assertEmpty($found['currentRecord']);
    }

    public function testTheManifestFormsFindOnlyTheirSamples(): void
    {
        $recency = new RecencyTable($this->db);
        self::assertSame(['S-1'], $this->samples($recency->getSamplesWithoutManifestCode('5')));
        self::assertSame(['S-1', 'S-2'], $this->samples($recency->getSamplesWithoutManifestCode('')));
        self::assertSame([], $this->samples($recency->getSamplesWithoutManifestCode('0 OR 1=1')));
        self::assertSame(['S-3'], $this->samples($recency->fetchSamplesByManifestId('4')));
        self::assertSame([], $this->samples($recency->fetchSamplesByManifestId(self::ALL)));
    }

    public function testTheManifestFormsKeepTheFacilityLimit(): void
    {
        $recency = new RecencyTable($this->db);
        $session = new Container('credo');
        $session->facilityMap = '2,3';
        self::assertSame([], $recency->getSamplesWithoutManifestCode('5'));
        self::assertSame([], $recency->fetchSamplesByManifestId('4'));
        $session->facilityMap = '1,2';
        self::assertSame(['S-1'], $this->samples($recency->getSamplesWithoutManifestCode('5')));
        self::assertSame(['S-3'], $this->samples($recency->fetchSamplesByManifestId('4')));
    }

    public function testTheTesterSearchFindsOnlyTheTypedName(): void
    {
        $recency = new RecencyTable($this->db);
        self::assertStringContainsString("Pat O'Test", json_encode($recency->getActiveTester("O'Te")));
        self::assertStringNotContainsString('Other', json_encode($recency->getActiveTester('x%" OR "1" LIKE "1')));
    }

    public function testTheKitListUsesTheDate(): void
    {
        $kits = (new RecencyTable($this->db))->fetchRecencyDateBasedTestKit(['recencyTestDate' => '01-Jun-2026']);
        self::assertSame(['new'], array_column($kits, 'kit_lot_no'));
        self::assertStringNotContainsString('$recencyTestDate\'', file_get_contents(__DIR__ . '/../src/Application/Model/RecencyTable.php'));
    }

    #[DataProvider('dates')]
    public function testADateHoldsNoSql(?string $date, string $expected): void
    {
        self::assertSame($expected, (new CommonService())->dbDateFormat($date));
    }

    public static function dates(): array
    {
        return [
            ['01-Dec-2026', '2026-12-01'],
            ['9-jan-2026', '2026-01-9'],
            [' 01-Dec-2026 ', '2026-12-01'],
            [null, '0000-00-00'],
            ['', '0000-00-00'],
            ["01-Dec-2026') OR SLEEP(5) #", '-12-01'],
            ["01' OR 1=1 #-Dec-2026", '2026-12-'],
            ['123-Dec-2026', '2026-12-123'], // Not 12 December
            ["01-Dec-x' OR 1=1 #", '-12-01'],
        ];
    }
}
