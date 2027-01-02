<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\QualityCheckTable;
use Laminas\Db\Adapter\Adapter;
use Laminas\View\Renderer\PhpRenderer;
use Laminas\View\Resolver\TemplatePathStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The charts on the dashboards: filters that match nothing, and names that hold quotes or tags. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ChartTest extends TestCase
{
    private const string NAME = "O'Lot</script><script>x()</script>";

    #[DataProvider('empty')]
    public function testNoDataShowsAMessageAndNoChart(string $view, mixed $result): void
    {
        $html = $this->render($view, $result);
        self::assertStringContainsString('No data for these filters', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public static function empty(): array
    {
        $none = ['format' => 'percentage'];
        $noRows = $none + ['result' => ['total' => 0, 'negative' => null, 'invalid' => null, 'others' => null, 'lt' => null, 'r' => null]];
        $cases = [];
        foreach (self::views() as $view => $filled) {
            $cases[$view] = [$view, $none];
        }
        foreach (['get-quality-result-wise-term-outcome-chart', 'get-testing-quality-negative-chart', 'get-testing-quality-invalid-chart'] as $view) {
            $cases[$view] = ["quality-check/$view", $noRows];
        }
        $cases['recency/recent-infection-by-age-chart'][1] += ['ageGroup' => ['15-24', '25-34']];
        $cases['quality-check/get-sample-lot-chart'][1] += ['result' => [], 'total' => 0];
        $cases['quality-check/get-kit-lot-number-chart'][1] += ['result' => [], 'total' => 0];
        $cases['recency/get-lot-chart'][1] = [];
        $cases['quality-check/get-quality-check-volume-chart'][1] = [];
        return $cases;
    }

    #[DataProvider('filled')]
    public function testANameCannotLeaveItsText(string $view, array $result): void
    {
        $html = $this->render($view, $result);
        self::assertStringContainsString('Highcharts.chart(', $html);
        self::assertStringContainsString('Lot', $html);
        self::assertStringNotContainsString("O'Lot", $html);
        self::assertSame(1, substr_count($html, '</script>'));
    }

    public static function filled(): array
    {
        $cases = [];
        foreach (self::views() as $view => $result) {
            $cases[$view] = [$view, $result];
        }
        $cases['index/set-sample-first-chart'] = ['index/set-sample-first-chart', ['bind' => self::NAME, 'minimum' => 1, 'total' => 2]];
        return $cases;
    }

    /** The chart library misreads a limit that is a text. The first five bars show, the rest scroll. */
    #[DataProvider('limits')]
    public function testTheAxisLimitIsANumber(int $bars, int $max): void
    {
        $filled = 0;
        foreach (self::views() as $view => $result) {
            foreach (['modality', 'districtName', 'district_name', 'monthyear', 'date', 'testerName', 'facilityName'] as $key) {
                if (isset($result[$key]) && $view !== 'recency/get-recent-infection-by-sex') {
                    $result[$key] = array_fill(0, $bars, 'Name');
                    self::assertStringContainsString("max: $max,", $this->render($view, $result), $view);
                    $filled++;
                }
            }
        }
        self::assertSame(11, $filled);
    }

    public static function limits(): array
    {
        return [[3, 2], [5, 4], [8, 4]];
    }

    #[DataProvider('zeroes')]
    public function testAResultOfZeroStillDrawsTheChart(string $view): void
    {
        $counts = ['total' => 10, 'negative' => 0, 'negativeCount' => '0', 'invalid' => 0, 'invalidCount' => '0', 'others' => '100.0000', 'lt' => '0.0000', 'r' => '0.0000'];
        self::assertStringContainsString('Highcharts.chart(', $this->render("quality-check/$view", ['format' => 'percentage', 'result' => $counts]));
    }

    public static function zeroes(): array
    {
        return [['get-quality-result-wise-term-outcome-chart'], ['get-testing-quality-negative-chart'], ['get-testing-quality-invalid-chart']];
    }

    public function testTheSampleGaugeAcceptsATotalOfZero(): void
    {
        self::assertStringContainsString('data: [0]', $this->render('index/set-sample-first-chart', ['bind' => 'a', 'minimum' => 0, 'total' => 0]));
    }

    #[DataProvider('queries')]
    public function testAQueryWithoutRowsReturnsAnEmptyList(string $method, ?string $key): void
    {
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $db->query('CREATE TABLE quality_check_test (kit_lot_no, qc_sample_id, tester_name)', Adapter::QUERY_MODE_EXECUTE);

        $result = (new QualityCheckTable($db))->$method(['sampleTestedDates' => '']);
        self::assertSame([], $key === null ? $result : $result[$key]);
    }

    public static function queries(): array
    {
        return [['fetchKitLotNumberChart', 'result'], ['fetchSampleLotChart', 'result'], ['fetchQualityCheckVolumeChart', null]];
    }

    /** Each view with the smallest result that draws a chart. */
    private static function views(): array
    {
        $base = ['format' => 'percentage', 'total' => 3];
        $series = ['finalOutCome' => ['Recent' => [3]]];
        $names = [self::NAME];
        return [
            'recency/get-modality-wise-missing-viralload' => $base + $series + ['modality' => $names],
            'recency/get-modality-wise-final-outcome-chart' => $base + $series + ['modality' => $names],
            'recency/get-district-wise-missing-viralload' => $base + $series + ['districtName' => $names],
            'recency/recent-infection-by-district-chart' => $base + $series + ['district_name' => $names],
            'recency/recent-infection-by-month-sex-chart' => $base + $series + ['monthyear' => $names],
            'recency/get-final-outcome-chart' => $base + $series + ['date' => $names],
            'recency/get-tester-wise-final-outcome-chart' => $base + $series + ['testerName' => $names],
            'recency/get-tester-wise-invalid-chart' => $base + $series + ['testerName' => $names],
            'recency/get-facility-wise-invalid-chart' => $base + ['fInvalidReport' => ['Invalid' => [3]], 'facilityName' => $names],
            'recency/get-recency-lab-activity-chart' => $base + ['labActivity' => ['Done' => [3]], 'date' => $names],
            'recency/recent-infection-by-gender-chart' => $base + ['finalOutCome' => ['Recent' => [self::NAME => 3]], 'gender' => $names],
            'recency/recent-infection-by-age-chart' => $base + ['finalOutCome' => [self::NAME => ['15-24' => 3]], 'ageGroup' => ['15-24']],
            'recency/recent-hiv-viral-load-chart' => $base + ['finalOutCome' => [self::NAME => 3]],
            'recency/get-recent-infection-by-sex' => $base + ['date' => $names, 'finalOutComeTotal' => [3]],
            'recency/get-lot-chart' => [self::NAME => 3],
            'quality-check/get-quality-check-volume-chart' => [self::NAME => 3],
            'quality-check/get-sample-lot-chart' => $base + ['result' => [self::NAME => 3]],
            'quality-check/get-kit-lot-number-chart' => $base + ['result' => [self::NAME => 3]],
            'quality-check/get-month-wise-quality-control' => $base + ['date' => $names, 'pass' => [3], 'fail' => [0]],
        ];
    }

    private function render(string $view, mixed $result): string
    {
        $renderer = new PhpRenderer();
        $renderer->setResolver(new TemplatePathStack(['script_paths' => [__DIR__ . '/../view/application']]));
        $renderer->getHelperPluginManager()->setService('pageCode', new \Application\View\Helper\PageCode());
        return $renderer->render($view, ['result' => $result]);
    }
}
