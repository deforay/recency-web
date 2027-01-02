<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\RecencyTable;
use Application\Service\ExportFile;
use Application\Service\RecencyService;
use Application\Service\VlResult;
use Application\Service\VlResultFile;
use Laminas\Db\Adapter\Adapter;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Session\Container;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Viral load results: what they mean, how a file of results is saved, and how exports write text. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VlResultTest extends TestCase
{
    private Adapter $db;
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'vl');
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->execute('CREATE TABLE recency (recency_id INTEGER, sample_id, facility_id INTEGER, testing_facility_id INTEGER, term_outcome,
            final_outcome, vl_result, vl_test_date, vl_result_entry_date, upload_result_datetime, final_outcome_updated_by, final_outcome_updated_on)');
        $this->execute("INSERT INTO recency (recency_id, sample_id, facility_id, testing_facility_id, term_outcome, final_outcome, vl_result, vl_test_date) VALUES
            (1, 'S-1', 1, 2, 'assay recent', 'RITA Recent', '5000', '2026-12-01'),
            (2, 'S-2', 2, 1, 'Long Term', 'Long Term', NULL, NULL),
            (3, 'S-3', 2, 2, 'Assay Recent', NULL, NULL, NULL)");
        $session = new Container('credo');
        $session->facilityMap = '1';
        $session->roleCode = 'user';
        $session->userId = 10;
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function execute(string $sql): array
    {
        $result = $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
        return $result instanceof \Laminas\Db\ResultSet\ResultSet ? $result->toArray() : [];
    }

    private function samples(): array
    {
        return array_map(
            static fn (array $row): string => implode('|', $row),
            $this->execute('SELECT vl_result, vl_test_date, final_outcome FROM recency ORDER BY recency_id')
        );
    }

    /** Saves the rows and returns the message for the user. */
    private function upload(array $rows): ?string
    {
        $log = new class {
            public function addEventLog(): void
            {
            }
        };
        (new RecencyService(new ServiceManager(['services' => [
            'RecencyTable' => new RecencyTable($this->db),
            'EventLogTable' => $log,
        ]])))->saveUploadedResults($rows);
        return (new Container('alert'))->alertMsg;
    }

    private static function row(string $sampleId, string $result, ?string $testDate = '2026-12-20'): array
    {
        return ['sampleId' => $sampleId, 'result' => $result, 'testDate' => $testDate];
    }

    #[DataProvider('results')]
    public function testTheFinalOutcomeFollowsTheResult(?string $result, ?string $outcome): void
    {
        self::assertSame($outcome, VlResult::finalOutcome($result));
    }

    public static function results(): array
    {
        return [
            ['1000', 'Long Term'], ['1000.5', 'RITA Recent'], ['1001', 'RITA Recent'], ['0', 'Long Term'],
            ['< 20', 'Long Term'], ['&lt; 20', 'Long Term'], ['<839', 'Long Term'], ['< 1000', 'Long Term'], ['< 5000', null],
            ['> 10000000', 'RITA Recent'], ['&gt; 1000', 'RITA Recent'], ['> 20', null],
            ['1e4', 'RITA Recent'], ['1e2', 'Long Term'],
            ['TND', 'Long Term'], ['BDL', 'Long Term'], ['Target Not Detected', 'Long Term'],
            ['failed', 'Inconclusive'], ['Fail', 'Inconclusive'],
            ['', null], [null, null], ['pending', null], ['1,200', null], ["20\n30", null],
        ];
    }

    public function testThePageAndTheCronJobDoNotCallALowResultRecent(): void
    {
        $table = new RecencyTable($this->db);
        $table->updateVlSampleResult(['results' => json_encode([['recencyId' => '1', 'vlResult' => '< 839', 'vlTestDate' => '20-Dec-2026']])]);
        self::assertSame('< 839|2026-12-20|Long Term', $this->samples()[0]);

        $table->updateVlSampleResult(['results' => json_encode([['recencyId' => '1', 'vlResult' => '< 5000', 'vlTestDate' => '20-Dec-2026']])]);
        $row = $this->execute('SELECT final_outcome, final_outcome_updated_by FROM recency WHERE recency_id = 1')[0];
        self::assertNull($row['final_outcome']);
        self::assertEquals(10, $row['final_outcome_updated_by']);

        $this->execute("UPDATE recency SET final_outcome = NULL, vl_result = CASE recency_id WHEN 1 THEN '<839' ELSE 'pending' END");
        $table->updateFinalOutcome(['recency_id' => 1, 'term_outcome' => 'Assay Recent', 'vl_result' => '<839']);
        $table->updateFinalOutcome(['recency_id' => 3, 'term_outcome' => 'Assay Recent', 'vl_result' => 'pending']);
        self::assertSame(['Long Term', null, null], array_column($this->execute('SELECT final_outcome FROM recency ORDER BY recency_id'), 'final_outcome'));
    }

    public function testAnUploadedResultAlsoCorrectsTheFinalOutcome(): void
    {
        self::assertNull($this->upload([2 => self::row('S-1', '50'), 3 => self::row('S-2', '4000')]));
        // Only a sample with the assay outcome "Assay Recent" gets its final outcome from the viral load
        $changes = array_column($this->execute('SELECT total_changes() AS n'), 'n');
        self::assertEquals([3 + 2], $changes, 'Each sample changes in one step.');
        self::assertSame(['50|2026-12-20|Long Term', '4000|2026-12-20|Long Term', '||'], $this->samples());
    }

    public function testAnUnclearRowChangesNothingAndIsNamed(): void
    {
        $before = $this->samples();
        $message = $this->upload([2 => self::row('S-1', ''), 3 => self::row('S-1', '50', null), 5 => self::row('S-3', '50')]);
        self::assertSame($before, $this->samples());
        self::assertSame('Rows that were not uploaded because the result or the test date is missing or not clear: 2, 3. '
            . 'Enter the result in column B and the date in column C, such as 05-Jan-2027. '
            . 'Rows that were not uploaded because the sample is not in your facilities: 5.', $message);
    }

    public function testAFileWithoutSampleIdsGivesAMessage(): void
    {
        self::assertSame('No results were uploaded because the file has no sample IDs. Enter them in column A, starting in row 2.', $this->upload([]));
    }

    public function testAFileIsReadRowByRow(): void
    {
        $excel = new Spreadsheet();
        $sheet = $excel->getActiveSheet();
        $sheet->fromArray([
            ['Sample ID', 'Result', 'Date'],
            ['S-1', 50, Date::stringToExcel('2026-12-20')],
            [' S-2 ', '< 20', '5-Jan-2027'],
            [null, 70, '05-Jan-2027'],
            ['S-4', 'TND', '01/02/2027'],
            ['S-5', 'TND', '31-Feb-2027'],
            ['S-6', null, null],
            ['S-7', '1', '05-jan-27'],
            [123, 1, 50000],
            ['S-9', 1, '01-02-2027'],
            ['S-10', true, 0.5],
            ['S-11', 5000, null],
            ['S-12', 1200, null],
            ['S-13', 46376, null],
        ]);
        $sheet->getStyle('B14')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $sheet->getStyle('C11')->getNumberFormat()->setFormatCode('hh:mm');
        $sheet->getStyle('B12')->getNumberFormat()->setFormatCode('"< "0');
        $sheet->getStyle('B13')->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('A9')->getNumberFormat()->setFormatCode('00000');
        $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        foreach (['Xlsx', 'Xls'] as $type) {
            IOFactory::createWriter($excel, $type)->save($this->file);
            self::assertSame([
                2 => self::row('S-1', '50'),
                3 => self::row('S-2', '< 20', '2027-01-05'),
                5 => self::row('S-4', 'TND', null),
                6 => self::row('S-5', 'TND', null),
                7 => self::row('S-6', '', null),
                8 => self::row('S-7', '1', '2027-01-05'),
                9 => self::row('00123', '1', null),
                10 => self::row('S-9', '1', null),
                11 => self::row('S-10', '', null),
                12 => self::row('S-11', '< 5000', null),
                13 => self::row('S-12', '1200', null),
                14 => self::row('S-13', '', null),
            ], VlResultFile::rows($this->file), $type);
        }
        file_put_contents($this->file, "Sample ID,Result,Date\n00123,50,20-Dec-2026\n");
        self::assertSame([2 => self::row('00123', '50')], VlResultFile::rows($this->file));
    }

    public function testAnExportWritesStoredTextAsText(): void
    {
        $excel = ExportFile::create();
        $excel->getActiveSheet()->setCellValue('A1', '=HYPERLINK("http://example.org","P-1")')->setCellValue('A2', '=1+1');
        $excel->getActiveSheet()->getCell('A3')->setValue('50');
        IOFactory::createWriter($excel, 'Xlsx')->save($this->file);

        $sheet = IOFactory::load($this->file)->getActiveSheet();
        self::assertSame(['s', 's', 'n'], array_map(static fn (string $cell) => $sheet->getCell($cell)->getDataType(), ['A1', 'A2', 'A3']));
        self::assertSame('=1+1', $sheet->getCell('A2')->getValue());
        foreach (glob(dirname(__DIR__) . '/src/Application/*/*.php') as $path) {
            if (basename($path) !== 'ExportFile.php') {
                self::assertStringNotContainsString('new Spreadsheet(', file_get_contents($path), $path);
            }
        }
    }
}
