<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\RecencyTable;
use Application\Service\CommonService;
use Laminas\Db\Adapter\Adapter;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The two lookups that forms call while the user types. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LookupTest extends TestCase
{
    private Adapter $db;

    protected function setUp(): void
    {
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        foreach ([
            'CREATE TABLE facilities (facility_id INTEGER, facility_name)',
            "INSERT INTO facilities VALUES (1, 'North'), (2, 'South')",
            'CREATE TABLE recency (patient_id, sample_collection_date, facility_id INTEGER, testing_facility_id INTEGER)',
            "INSERT INTO recency VALUES ('P1', '2026-01-01', 1, 1), ('P1', '2026-02-01', 2, 2), ('P2', '2026-03-01', 2, 1), ('P3', '2026-04-01', 2, 2)",
        ] as $sql) {
            $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
        }
    }

    #[DataProvider('names')]
    public function testOnlyTheFieldsOfTheFormsAreChecked(array $params, int $count): void
    {
        $service = new CommonService(new ServiceManager(['services' => ['Laminas\Db\Adapter\Adapter' => $this->db]]));
        self::assertSame($count, $service->checkFieldValidations($params));
    }

    public static function names(): array
    {
        $name = ['tableName' => 'facility', 'fieldName' => 'facility_name', 'value' => 'North'];
        return [
            'exists' => [$name, 1],
            'exists, add form' => [$name + ['fnct' => 'NULL'], 1],
            'free' => [['value' => 'West'] + $name, 0],
            'the edited row itself' => [$name + ['fnct' => 'facility_id##1'], 0],
            'another row' => [$name + ['fnct' => 'facility_id##2'], 1],
            'other column in fnct' => [$name + ['fnct' => '1=1 OR facility_id##1'], 1],
            'quote in the value' => [['value' => "x' OR '1'='1"] + $name + ['fnct' => 'facility_id##9'], 0],
            'table that no form checks' => [['tableName' => 'recency', 'fieldName' => 'patient_id', 'value' => 'P1'], 0],
        ];
    }

    #[DataProvider('patients')]
    public function testAPatientIsFoundOnlyInTheFacilitiesOfTheUser(?string $facilities, array $params, ?string $date): void
    {
        $session = new Container('credo');
        $session->facilityMap = $facilities;

        $found = (new RecencyTable($this->db))->checkPatientIdValidation($params);
        self::assertSame($date, $found['sample_collection_date'] ?? null);
    }

    public static function patients(): array
    {
        return [
            'user without a limit' => [null, ['value' => 'P1'], '2026-02-01'],
            'own facility only' => ['1', ['value' => 'P1'], '2026-01-01'],
            'tested in the own facility' => ['1', ['value' => 'P2'], '2026-03-01'],
            'other facility' => ['1', ['value' => 'P3'], null],
            'the edited patient' => [null, ['value' => 'P1', 'editPatientId' => 'P1'], null],
            'another patient' => [null, ['value' => 'P1', 'editPatientId' => 'P2'], '2026-02-01'],
            'quote in the value' => ['1', ['value' => "x' OR '1'='1", 'editPatientId' => 'P9'], null],
        ];
    }
}
