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
            'CREATE TABLE recency (recency_id INTEGER, facility_id, location_one, location_two, received_specimen_type, result_printed_on)',
            'CREATE TABLE facilities (facility_id, facility_name)',
            'CREATE TABLE province_details (province_id, province_name)',
            'CREATE TABLE district_details (district_id, district_name)',
            'CREATE TABLE r_sample_types (sample_id, sample_name)',
            "INSERT INTO recency VALUES (1, 1, 1, 1, 1, '2020-01-01'), (2, 1, 1, 1, 1, '2020-01-01'), (3, 1, 1, 1, 1, '2020-01-01')",
            "INSERT INTO facilities VALUES (1, 'Test facility')",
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
            'SQL from the browser' => ['0) OR (1=1', []],
        ];
    }

    public function testMarkingAsPrintedAcceptsAnUnknownSample(): void
    {
        self::assertSame('0', (new RecencyTable($this->db))->UpdateMultiplePdfUpdatedDateDetails(['selectedSampleId' => '0) AND (1=0']));
    }
}
