<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\ManifestsTable;
use Application\Service\ListRequest;
use Laminas\Db\Adapter\Adapter;
use Laminas\Permissions\Acl\Acl;
use Laminas\Session\Container;
use Laminas\Stdlib\Parameters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ListRequestTest extends TestCase
{
    /** User 7 has two manifests, and user 8 has one. M-2 has the most samples. */
    private function manifests(array $request): array
    {
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        foreach ([
            'CREATE TABLE manifests (manifest_id INTEGER, manifest_code TEXT, added_on TEXT, added_by INTEGER)',
            'CREATE TABLE users (user_id INTEGER, user_name TEXT)',
            'CREATE TABLE recency (recency_id INTEGER, manifest_id INTEGER, manifest_code TEXT, added_on TEXT, facility_id INTEGER)',
            "INSERT INTO users VALUES (7, 'Pat O''Test'), (8, 'Other')",
            "INSERT INTO manifests VALUES (1, 'M-1', '2026-01-03', 7), (2, 'M-2', '2026-01-02', 7), (3, 'M-3', '2026-01-01', 8)",
            "INSERT INTO recency VALUES (1, 1, 'M-1', '2026-01-01', 1), (2, 2, 'M-2', '2026-01-01', 1), (3, 2, 'M-2', '2026-01-01', 1)",
        ] as $statement) {
            $db->query($statement, Adapter::QUERY_MODE_EXECUTE);
        }
        $session = new Container('credo');
        $session->userId = 7;
        $session->roleCode = 'user';
        $acl = new Acl();
        $acl->addRole('user');
        $acl->addResource('Application\Controller\ManifestsController');

        $params = new Parameters($request + ['sEcho' => '1']);
        ListRequest::clean($params, $db->getPlatform());

        return array_column((new ManifestsTable($db))->fetchManifests($params, $acl)['aaData'], 0);
    }

    #[DataProvider('searches')]
    public function testTheManifestSearchFindsOnlyWhatWasTyped(string $search, array $expected): void
    {
        self::assertSame($expected, $this->manifests(['sSearch' => $search]));
        self::assertSame($expected, $this->manifests(['sSearch_0' => '', 'bSearchable_3' => 'true', 'sSearch_3' => $search]
            + array_fill_keys(['sSearch_1', 'sSearch_2'], '')), 'column search');
    }

    public static function searches(): array
    {
        return [
            'an apostrophe' => ["O'Test", ['M-1', 'M-2']],
            'SQL from the browser' => ["x')OR(1=1)OR('", []],
            'SQL from the browser, column search' => ["x'OR(1=1)OR'", []],
        ];
    }

    public function testTheManifestSearchFindsACode(): void
    {
        self::assertSame(['M-2'], $this->manifests(['sSearch' => 'M-2']));
    }

    #[DataProvider('sorting')]
    public function testTheManifestListSortsByTheChosenColumn(string $column, string $direction, array $expected): void
    {
        self::assertSame($expected, $this->manifests([
            'iSortingCols' => '1', 'iSortCol_0' => $column, 'sSortDir_0' => $direction, "bSortable_$column" => 'true',
        ]));
    }

    public static function sorting(): array
    {
        return [
            'samples' => ['1', 'desc', ['M-2', 'M-1']],
            'date' => ['2', 'desc', ['M-1', 'M-2']],
            'SQL from the browser' => ['2', 'desc, (SELECT 1 FROM no_such_table)', ['M-2', 'M-1']],
        ];
    }

    public function testOtherValuesStayAsTyped(): void
    {
        $platform = (new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']))->getPlatform();
        $params = new Parameters([
            'comments' => "It's fine", 'sSearch' => ['a'], 'iDisplayStart' => '20 UNION', 'iDisplayLength' => '-1',
        ]);
        ListRequest::clean($params, $platform);

        self::assertSame(
            ['comments' => "It's fine", 'sSearch' => '', 'iDisplayStart' => '20', 'iDisplayLength' => '-1'],
            $params->toArray()
        );
    }
}
