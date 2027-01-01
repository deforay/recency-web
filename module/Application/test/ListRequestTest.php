<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\ManifestsTable;
use Application\Service\ListRequest;
use Laminas\Db\Adapter\Adapter;
use Laminas\Permissions\Acl\Acl;
use Laminas\Session\Container;
use Laminas\Stdlib\Parameters;
use Laminas\View\Renderer\PhpRenderer;
use Laminas\View\Resolver\TemplatePathStack;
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

    public function testThePagesSendEachListFieldThatTheServerReads(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/lists.js');
        $read = [];
        foreach (glob(dirname(__DIR__) . '/src/Application/Model/*.php') as $file) {
            preg_match_all("/\\\$parameters\['([sib][A-Z]\w*)'/", (string) file_get_contents($file), $names);
            $read = [...$read, ...$names[1]];
        }
        $read = array_unique($read);
        self::assertContains('sSearch', $read);
        // iSortCol_0 is the first of iSortCol_ + number
        foreach ($read as $name) {
            self::assertStringContainsString("'" . rtrim($name, '0') . "'", $script);
        }
    }

    /** MySQL formats a date with a function. Its comma breaks the order of the query. */
    public function testNoListSortsByTheTextOfADate(): void
    {
        $lists = 0;
        foreach (glob(dirname(__DIR__) . '/src/Application/Model/*.php') as $file) {
            foreach (preg_split('/\bfunction \w+\(/', (string) file_get_contents($file)) as $function) {
                if (preg_match('/\$sOrder \.= \$(\w+)\[/', $function, $columns)) {
                    $lists++;
                    self::assertSame(1, preg_match('/\$' . $columns[1] . '\s*=\s*(?:array\(|\[)(.*?)(?:\)|\]);/s', $function, $names), $file);
                    self::assertStringNotContainsString('(', $names[1], basename($file));
                }
            }
        }
        self::assertGreaterThan(20, $lists);

        // In the order of the headings. These lists sorted by another column, or failed.
        foreach ([
            'SettingsTable' => 'reference_result, kit_lot_no, kit_expiry_date, t.status, t.added_on, user_name',
            'SettingsQcSampleTable' => 'qc_sample_no, qcs.added_on, user_name, qc_sample_status',
            'QualityCheckTable' => 'qc.qc_sample_id, qc.qc_test_date, qc.reference_result, qc.kit_lot_no, qc.kit_expiry_date, qc.control_line, '
                . 'qc.positive_verification_line, qc.long_term_verification_line, qc.term_outcome, qc.tester_name, qc.hiv_recency_test_date, ft.facility_name',
            'EventLogTable' => 'u.user_name, e_l.event_type, e_l.action, e_l.added_on',
        ] as $table => $expected) {
            preg_match('/\$orderColumns = array\((.*?)\);/s', (string) file_get_contents(dirname(__DIR__) . "/src/Application/Model/$table.php"), $names);
            self::assertSame($expected, str_replace("'", '', $names[1]), $table);
        }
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

    public function testANameInAListIsShownAsText(): void
    {
        $row = new \ArrayObject(['name' => "O'Test <img src=x onerror=x()>", 'vl_result' => '&lt; 20', 'count' => 3, 'empty' => null]);
        self::assertSame(
            ['name' => 'O&#039;Test &lt;img src=x onerror=x()&gt;', 'vl_result' => '&lt; 20', 'count' => 3, 'empty' => null],
            ListRequest::escape($row)
        );
    }

    /** A new list that forgets the escaping fails here. */
    public function testEachListEscapesItsRows(): void
    {
        $lists = 0;
        foreach (glob(__DIR__ . '/../src/Application/Model/*.php') as $file) {
            $parts = preg_split('/foreach \(\$\w+ as \$aRow\) \{/', file_get_contents($file));
            foreach (array_slice($parts, 1) as $part) {
                if (str_contains($part, "\$output['aaData'][] = \$row;")) {
                    self::assertStringStartsWith('$aRow = ListRequest::escape($aRow);', ltrim($part), basename($file));
                    $lists++;
                }
            }
        }
        $cells = array_sum(array_map(static fn (string $file): int => substr_count(file_get_contents($file), "\$output['aaData'][] = \$row;"), glob(__DIR__ . '/../src/Application/Model/*.php')));
        self::assertGreaterThan(0, $lists);
        self::assertSame($cells, $lists);
    }

    /** The filters above the lists and the fields of the forms. */
    public function testEachDropdownEscapesItsNames(): void
    {
        $names = 0;
        foreach (glob(__DIR__ . '/../view/application/*/*.phtml') as $file) {
            preg_match_all('/<option\b(?:<\?php.*?\?>|[^>])*?>(.*?)<\/option>/s', file_get_contents($file), $options);
            preg_match_all('/<\?(?:php echo|=)\s*(.*?)\?>/s', implode("\n", $options[1]), $echoes);
            foreach ($echoes[1] as $echo) {
                if (str_contains($echo, 'selected=')) {
                    continue;
                }
                self::assertStringStartsWith('$this->escapeHtml(', $echo, $file);
                $names++;
            }
        }
        self::assertGreaterThan(50, $names);
    }

    /** The dropdowns that load after the user selects a location. */
    #[DataProvider('locations')]
    public function testALoadedDropdownShowsANameAsText(string $view, array $result, int $names): void
    {
        $renderer = new PhpRenderer();
        $renderer->setResolver(new TemplatePathStack(['script_paths' => [__DIR__ . '/../view/application']]));
        $html = $renderer->render($view, ['result' => $result]);
        self::assertStringNotContainsString('<img', $html);
        self::assertSame($names, substr_count($html, '&lt;img src=x&gt;'));
    }

    public static function locations(): array
    {
        $name = '<img src=x>';
        $facility = [['facility_id' => 1, 'facility_name' => $name, 'facility_type_id' => 1]];
        return [
            ['common/get-province', [['province_id' => 1, 'province_name' => $name]], 1],
            ['common/get-district', ['district' => [['district_id' => 1, 'district_name' => $name]], 'facility' => $facility], 2],
            ['common/get-city', ['city' => [['city_id' => 1, 'city_name' => $name]], 'facility' => $facility], 2],
            ['common/get-facility', ['facility' => $facility], 1],
            ['facilities/get-facility-by-location', $facility, 1],
            ['manifests/get-samples-by-testing-site', [['recency_id' => 1, 'sample_id' => $name]], 1],
        ];
    }

    /** The dropdowns that PHP builds as one text. */
    public function testEachDropdownBuiltAsTextEscapesItsNames(): void
    {
        $names = 0;
        foreach (glob(__DIR__ . '/../view/application/*/*.phtml') as $file) {
            preg_match_all('/<option value="\'\s*\.\s*(.*?)\s*\.\s*\'">\'\s*\.\s*(.*?)<\/option>/', file_get_contents($file), $options, PREG_SET_ORDER);
            foreach ($options as [, $value, $label]) {
                self::assertMatchesRegularExpression('/^(\$this->escapeHtml\(|base64_encode\(|\$\w+\[\'\w+_id\'\]$)/', $value, $file);
                self::assertStringStartsWith('$this->escapeHtml(', $label, $file);
                $names++;
            }
        }
        self::assertGreaterThan(6, $names);
    }

    /** The forms and the view pages. Counts and IDs are numbers, but users type the sample ID and the patient ID. */
    public function testEachPageEscapesTheValuesOfARecord(): void
    {
        $numbers = '/(?<!\'sample|\'patient)_id\'\]|_id$|\[["\'](total|negativeCount|invalidCount|negative|lt|r|others)["\']\]|^\$result\[0\]\[|^\$configResult|^\$color\[/';
        $values = 0;
        $open = [];
        foreach (glob(__DIR__ . '/../view/{application/*,layout}/*.phtml', GLOB_BRACE) as $file) {
            $code = php_strip_whitespace($file); // Without the comments
            $values += preg_match_all('/escape(Html|Js|Text)\(/', $code);
            preg_match_all('/(?:<\?=|\becho)\s*\(?((?:(?:ucwords|ucfirst|lcfirst|trim|str_replace)\((?:\'[^\']*\',\s*)*)*\$(?!this\b|common\b)\w+(?:\[|->)[^;?]*)/', $code, $echoes);
            foreach ($echoes[1] as $echo) {
                if (!preg_match($numbers, trim($echo)) && !preg_match('/[=!]=/', $echo)) {
                    $open[] = basename(dirname($file)) . '/' . basename($file) . ': ' . trim($echo);
                }
            }
        }
        self::assertSame([], $open);
        self::assertGreaterThan(300, $values);
    }

    public function testTheApiHistoryShowsARequestAsText(): void
    {
        $code = file_get_contents(__DIR__ . '/../view/application/monitoring/api-history.phtml');
        self::assertStringContainsString("$('<pre>').text(JSON.stringify(apiData.userRequest", $code);
        self::assertStringContainsString("$('<pre>').text(JSON.stringify(apiData.userResponse", $code);
    }
}
