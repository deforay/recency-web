<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Service\ProvinceService;
use Laminas\Db\Adapter\Adapter;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** A save that works shows no message. A save that fails must say so. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SaveProblemTest extends TestCase
{
    #[DataProvider('results')]
    public function testOnlyAFailedSaveShowsAMessage(?int $result, ?string $earlier, ?string $message): void
    {
        ini_set('error_log', '/dev/null');
        $table = new class ($result) {
            public function __construct(private ?int $result)
            {
            }

            public function addProvinceDetails(): int
            {
                return $this->result ?? throw new \RuntimeException('no database');
            }
        };
        $log = new class {
            public function addEventLog(): void
            {
            }
        };
        $alert = new Container('alert');
        $alert->alertMsg = $earlier;

        (new ProvinceService(new ServiceManager(['services' => [
            'Laminas\Db\Adapter\Adapter' => new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']),
            'ProvinceTable' => $table,
            'EventLogTable' => $log,
        ]])))->addProvinceDetails([]);

        self::assertSame($message, $alert->alertMsg);
        self::assertSame($message === null || $earlier !== null ? null : 'err', $alert->alertType);
    }

    public static function results(): array
    {
        $problem = 'Your changes were not saved. Try again, and contact the administrator if it happens again.';
        return [
            'saved' => [5, null, null],
            'nothing saved' => [0, null, $problem],
            'database error' => [null, null, $problem],
            'the table gave a more exact message' => [0, 'Enter a password.', 'Enter a password.'],
        ];
    }
}
