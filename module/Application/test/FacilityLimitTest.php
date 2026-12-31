<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\AuditRecencyTable;
use Application\Model\ManifestsTable;
use Application\Model\QualityCheckTable;
use Application\Model\RecencyTable;
use Application\Model\SystemAlertsTable;
use Laminas\Db\Adapter\Adapter;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The user works at facility 1. Sample 1 is collected there and sample 2 is tested
 * there. Sample 3 belongs to facility 2 and must stay out of reach.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FacilityLimitTest extends TestCase
{
    private Adapter $db;

    protected function setUp(): void
    {
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        foreach ([
            "ATTACH ':memory:' AS INFORMATION_SCHEMA",
            'CREATE TABLE INFORMATION_SCHEMA.COLUMNS (COLUMN_NAME, table_name, ordinal_position, table_schema)',
            'CREATE TABLE recency (recency_id INTEGER, sample_id, patient_id, facility_id INTEGER, testing_facility_id INTEGER, risk_population, tester_name, term_outcome, final_outcome, vl_result, vl_test_date, vl_result_entry_date, final_outcome_updated_by, final_outcome_updated_on, manifest_id INTEGER, manifest_code)',
            'CREATE TABLE audit_recency (sample_id, patient_id, facility_id INTEGER, testing_facility_id INTEGER)',
            'CREATE TABLE facilities (facility_id INTEGER, facility_name, province, district, city)',
            'CREATE TABLE risk_populations (rp_id, name)',
            'CREATE TABLE province_details (province_id, province_name)',
            'CREATE TABLE district_details (district_id, district_name)',
            'CREATE TABLE city_details (city_id, city_name)',
            'CREATE TABLE quality_check_test (qc_test_id INTEGER, testing_facility_id INTEGER, tester_name, comment)',
            'CREATE TABLE manifests (manifest_id INTEGER, manifest_code, testing_site, added_by INTEGER)',
            'CREATE TABLE system_alerts (alert_id INTEGER, facility_id INTEGER, lab_id INTEGER, alert_status, updated_datetime)',
            "INSERT INTO facilities (facility_id, facility_name) VALUES (1, 'Own'), (2, 'Other')",
            "INSERT INTO recency (recency_id, sample_id, patient_id, facility_id, testing_facility_id, tester_name, manifest_id) VALUES (1, 'S-1', 'P', 1, 2, 'Tester one', 7), (2, 'S-2', 'P', 2, 1, 'Tester two', NULL), (3, 'S-3', 'P', 2, 2, 'Tester three', 7)",
            'INSERT INTO audit_recency SELECT sample_id, patient_id, facility_id, testing_facility_id FROM recency',
            "INSERT INTO quality_check_test VALUES (1, 1, 'Tester one', ''), (2, 2, 'Tester three', '')",
            "INSERT INTO manifests VALUES (7, 'M-7', 1, 10), (8, 'M-8', 1, 11)",
            "INSERT INTO system_alerts VALUES (1, 1, 2, 'new', NULL), (2, 2, 1, 'new', NULL), (3, 2, 2, 'new', NULL)",
        ] as $statement) {
            $this->db->query($statement, Adapter::QUERY_MODE_EXECUTE);
        }
        $this->signIn('1');
    }

    private function signIn(?string $facilities, string $role = 'user', int $user = 10): void
    {
        $session = new Container('credo');
        $session->facilityMap = $facilities;
        $session->roleCode = $role;
        $session->userId = $user;
    }

    private function column(string $sql): array
    {
        return array_map(static fn ($row) => current((array) $row), $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE)->toArray());
    }

    #[DataProvider('lookups')]
    public function testASampleOfAnotherFacilityIsNotFound(string $query): void
    {
        $table = new RecencyTable($this->db);
        self::assertSame('S-1', $table->$query(1)['sample_id']);
        self::assertSame('S-2', $table->$query(2)['sample_id']);
        self::assertEmpty($table->$query(3));

        $this->signIn(null);
        self::assertSame('S-3', $table->$query(3)['sample_id']);
    }

    public static function lookups(): array
    {
        return [['fetchRecencyDetailsById'], ['fetchRecencyOrderDetails']];
    }

    public function testTheAuditTrailShowsOnlyOwnSamples(): void
    {
        $audit = new AuditRecencyTable($this->db);
        $found = $audit->getAuditRecencyDetails(['sampleCode' => 'P']);
        self::assertSame(['S-1', 'S-2'], array_column($found['auditInfo'], 'sample_id'));

        $found = $audit->getAuditRecencyDetails(['sampleCode' => 'S-3']);
        self::assertSame([], $found['auditInfo']);
        self::assertEmpty($found['currentRecord']);
    }

    public function testTheTesterSearchShowsOnlyOwnTesters(): void
    {
        self::assertSame(['Tester One', 'Tester Two'], (new RecencyTable($this->db))->getActiveTester('Tester'));
    }

    public function testOnlyOwnSamplesCanChange(): void
    {
        $table = new RecencyTable($this->db);
        self::assertSame(0, $table->updateRecencyDetails(['recencyId' => '3']));
        $skipped = $table->updateVlSampleResult(['results' => json_encode([
            ['recencyId' => '1', 'vlResult' => '10', 'vlTestDate' => '01-Dec-2026'],
            ['recencyId' => '2', 'vlResult' => '20', 'vlTestDate' => ''],
            ['recencyId' => '3', 'vlResult' => '30', 'vlTestDate' => '03-Dec-2026'],
        ])]);
        self::assertSame(1, $skipped);
        self::assertSame(['10', '20', null], $this->column('SELECT vl_result FROM recency ORDER BY recency_id'));
        self::assertSame(['2026-12-01', null, null], $this->column('SELECT vl_test_date FROM recency ORDER BY recency_id'));
    }

    public function testANewTestDateDoesNotChangeTheResult(): void
    {
        $this->db->query("UPDATE recency SET vl_result = '&lt; 20', final_outcome = 'Long Term', vl_result_entry_date = 'old'", Adapter::QUERY_MODE_EXECUTE);
        (new RecencyTable($this->db))->updateVlSampleResult(['results' => json_encode([
            ['recencyId' => '1', 'vlResult' => '', 'vlTestDate' => '05-Dec-2026'],
            ['recencyId' => '2', 'vlResult' => '', 'vlTestDate' => '06-Dec-2026'],
        ])]);
        self::assertSame(['2026-12-05', '2026-12-06', null], $this->column('SELECT vl_test_date FROM recency ORDER BY recency_id'));
        self::assertSame(['&lt; 20|Long Term|old'], $this->column("SELECT DISTINCT vl_result || '|' || final_outcome || '|' || vl_result_entry_date FROM recency"));
    }

    public function testAnOldPageDoesNotReportItsResultsAsSaved(): void
    {
        $this->expectException(\JsonException::class);
        (new RecencyTable($this->db))->updateVlSampleResult(new \Laminas\Stdlib\Parameters(['vlResult' => '10', 'vlResultRowId' => '1']));
    }

    public function testOnlyOwnQualityChecksAreInReach(): void
    {
        $table = new QualityCheckTable($this->db);
        foreach (['fetchQualityCheckTestDetailsById', 'fetchQcDetails'] as $query) {
            self::assertNotEmpty($table->$query(1), $query);
            self::assertEmpty($table->$query(2), $query);
        }
        self::assertEquals(['Tester one' => 1], $table->fetchQualityCheckVolumeChart(['sampleTestedDates' => '']));
    }

    public function testAManifestBelongsToTheUserWhoAddedIt(): void
    {
        $table = new ManifestsTable($this->db);
        self::assertNotEmpty($table->fetchManifestById(7));
        self::assertEmpty($table->fetchManifestById(8));
        self::assertFalse($table->updateManifest(['manifestId' => 8, 'manifestCode' => 'M-8', 'selectedRecencyId' => '1']));
        self::assertEquals([7, null, 7], $this->column('SELECT manifest_id FROM recency ORDER BY recency_id'));

        $this->signIn(null, 'admin', 1);
        self::assertNotEmpty($table->fetchManifestById(8));
    }

    public function testAManifestChangesOnlyOwnSamples(): void
    {
        (new ManifestsTable($this->db))->updateManifest(['manifestId' => 7, 'manifestCode' => 'M-7', 'selectedRecencyId' => '']);
        self::assertEquals([null, null, 7], $this->column('SELECT manifest_id FROM recency ORDER BY recency_id'));
        (new ManifestsTable($this->db))->addManifest(['manifestCode' => 'M-9', 'testingSite' => 1, 'selectedRecencyId' => '1,3']);
        self::assertEquals(['M-9', null, null], $this->column('SELECT manifest_code FROM recency ORDER BY recency_id'));
    }

    public function testAManifestDoesNotTakeASampleOfAnotherManifest(): void
    {
        $this->db->query('UPDATE recency SET manifest_id = 8 WHERE recency_id = 1', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('UPDATE recency SET manifest_id = 7, facility_id = 1 WHERE recency_id = 2', Adapter::QUERY_MODE_EXECUTE);
        $table = new ManifestsTable($this->db);
        $table->addManifest(['manifestCode' => 'M-9', 'testingSite' => 1, 'selectedRecencyId' => '1']);
        $table->updateManifest(['manifestId' => 7, 'manifestCode' => 'M-7', 'selectedRecencyId' => '1,2']);
        self::assertEquals([8, 7, 7], $this->column('SELECT manifest_id FROM recency ORDER BY recency_id'));

        // Two manifests at once: only the user's own one changes
        $table->updateManifest(['manifestId' => [7, 8], 'manifestCode' => 'M-7', 'selectedRecencyId' => '']);
        self::assertEquals([8, null, 7], $this->column('SELECT manifest_id FROM recency ORDER BY recency_id'));
    }

    public function testAManifestWithoutAnOwnSampleIsNotFound(): void
    {
        $this->db->query('UPDATE recency SET manifest_id = NULL WHERE recency_id = 1', Adapter::QUERY_MODE_EXECUTE);
        self::assertEmpty((new ManifestsTable($this->db))->fetchManifestById(7));
    }

    #[DataProvider('totals')]
    public function testTheTotalOfAChartCountsOnlyOwnSamples(string $chart): void
    {
        $chart = (new QualityCheckTable($this->db))->$chart(['format' => 'number', 'sampleTestedDates' => '']);
        self::assertEquals(2, $chart['result']['total']);
    }

    public static function totals(): array
    {
        return [['fetchTestingQualityNegativeChart'], ['fetchTestingQualityInvalidChart']];
    }

    public function testOnlyOwnAlertsCanChange(): void
    {
        foreach ([1, 2, 3] as $id) {
            (new SystemAlertsTable($this->db))->UpdateAlertStatus(['id' => $id, 'status' => 'read']);
        }
        self::assertSame(['read', 'read', 'new'], $this->column('SELECT alert_status FROM system_alerts ORDER BY alert_id'));
    }

    /** A new query on samples needs the limit, or a reason in this list. */
    public function testEachQueryOnSamplesHasTheLimit(): void
    {
        $withoutLimit = [
            // New records
            'addRecencyDetails', 'fetchSampleId', 'addQualityCheckTestResultDetails',
            // The check is in another function of the same class
            'updateRecencyDetails', 'fetchManifestById',
            // The phone app signs in with a token
            'fetchAllRecencyListApi', 'fetchAllRecencyResultWithVlListApi', 'fetchAllPendingVlResultListApi', 'fetchTatReportAPI',
            'addRecencyDetailsApi', 'fetchTesterNameAllDetailsApi', 'getTotalSyncCount', 'addQualityCheckDetailsApi', 'getQCSyncData',
            // Background jobs, for all facilities
            'updateOutcome', 'updateFinalOutcome', 'updateTermOutcome', 'getPendingVLResultAndInsertAlert', 'getPendingRecencyTestAndInsertAlert',
            // Only the names of the alert types
            'getAlertType',
        ];
        $missing = [];
        foreach (['Recency', 'AuditRecency', 'QualityCheck', 'Manifests', 'SystemAlerts'] as $name) {
            $code = file_get_contents(__DIR__ . "/../src/Application/Model/{$name}Table.php");
            self::assertStringNotContainsString('->facilityMap', $code, 'Use FacilityLimit::of()');
            foreach (preg_split('/\n\s+(?=(?:public|private) function )/', $code) as $function) {
                preg_match('/^(?:public|private) function (\w+)/', $function, $match);
                if (
                    isset($match[1]) && !in_array($match[1], $withoutLimit, true)
                    && preg_match('/[\'"](audit_recency|recency|quality_check_test|manifests|system_alerts)[\'"]|this->(select|update|delete)\(/', $function)
                    && !preg_match('/FacilityLimit::of\(|ownSamples\(/', $function)
                ) {
                    $missing[] = $name . '::' . $match[1];
                }
            }
        }
        self::assertSame([], $missing);
    }
}
