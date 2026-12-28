<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\RecencyTable;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SelectedSamplesTest extends TestCase
{
    private Adapter $db;

    protected function setUp(): void
    {
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        foreach ([
            'CREATE TABLE recency (recency_id INTEGER, facility_id INTEGER, testing_facility_id INTEGER, location_one, location_two, location_three, received_specimen_type, result_printed_on)',
            'CREATE TABLE city_details (city_id, city_name)',
            'CREATE TABLE facilities (facility_id, facility_name)',
            'CREATE TABLE province_details (province_id, province_name)',
            'CREATE TABLE district_details (district_id, district_name)',
            'CREATE TABLE r_sample_types (sample_id, sample_name)',
            "INSERT INTO recency VALUES (1, 1, 1, 1, 1, 1, 1, '2020-01-01'), (2, 1, 2, 1, 1, 1, 1, '2020-01-01'), (3, 1, 1, 1, 1, 1, 1, '2020-01-01')",
            "INSERT INTO facilities VALUES (1, 'Test facility'), (2, 'Test lab')",
            "INSERT INTO province_details VALUES (1, 'Test province')",
            "INSERT INTO district_details VALUES (1, 'Test district')",
            "INSERT INTO r_sample_types VALUES (1, 'Test type')",
        ] as $statement) {
            $this->db->query($statement, Adapter::QUERY_MODE_EXECUTE);
        }
    }

    #[DataProvider('selections')]
    public function testOnlyTheSelectedSamplesComeBack(string $selection, array $expected): void
    {
        $rows = (new RecencyTable($this->db))->fetchEmailSendResult(['selectedSampleId' => $selection]);

        self::assertEquals($expected, array_column($rows, 'recency_id'));
    }

    public static function selections(): array
    {
        return [
            'one sample' => ['2', [2]],
            'two samples' => ['1,3', [1, 3]],
            'no sample' => ['', []],
            'SQL from the browser' => ['0) OR (1=1', []],
        ];
    }

    /** Sample 2 is tested at facility 2. Samples 1 and 3 have no link to it. */
    public function testAUserGetsOnlySamplesOfTheirFacilities(): void
    {
        $table = new RecencyTable($this->db);
        $table->sessionLogin->facilityMap = '2';

        self::assertEquals([2], array_column($table->fetchEmailSendResult(['selectedSampleId' => '1,2,3']), 'recency_id'));
        foreach (['fetchRecentDetailsForPDF', 'fetchLTermDetailsForPDF'] as $query) {
            self::assertEmpty($table->$query('1'), $query);
            self::assertEquals(2, $table->$query('2')['recency_id'], $query);
        }
    }

    public function testMarkingAsPrintedAcceptsAnUnknownSample(): void
    {
        self::assertSame('0', (new RecencyTable($this->db))->UpdateMultiplePdfUpdatedDateDetails(['selectedSampleId' => '0) AND (1=0']));
    }
}
