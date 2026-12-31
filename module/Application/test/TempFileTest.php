<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Command\DeleteOldExports;
use Application\Model\TempMailTable;
use Application\Service\TempFile;
use Laminas\Db\Adapter\Adapter;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TempFileTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/recency-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0777, true);
        define('WEB_ROOT', $this->root . '/public');
        $user = new Container('credo');
        $user->userId = '1';
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->root . '/data/temporary/*') ?: [], glob($this->root . '/*.pdf') ?: []) as $file) {
            unlink($file);
        }
        foreach (['/data/temporary', '/data', '/public', ''] as $dir) {
            if (is_dir($this->root . $dir)) {
                rmdir($this->root . $dir);
            }
        }
    }

    public function testTheSessionThatMadeAFileOpensIt(): void
    {
        $name = TempFile::create('Recency-Result', 'pdf');
        file_put_contents(TempFile::newPath($name), 'pdf');

        self::assertSame(TempFile::newPath($name), TempFile::path($name));
    }

    public function testFilesStayOutOfThePublicFolder(): void
    {
        self::assertStringStartsNotWith(WEB_ROOT, TempFile::newPath(TempFile::create('Recency-Data', 'xlsx')));
    }

    public function testAnotherSessionCannotOpenTheFile(): void
    {
        $name = TempFile::create('Recency-Result', 'pdf');
        file_put_contents(TempFile::newPath($name), 'pdf');
        (new Container('tempFiles'))->exchangeArray([]);

        self::assertNull(TempFile::path($name));
    }

    public function testTheNextUserInTheSameBrowserCannotOpenTheFile(): void
    {
        $name = TempFile::create('Recency-Result', 'pdf');
        file_put_contents(TempFile::newPath($name), 'pdf');
        $user = new Container('credo');
        $user->getManager()->getStorage()->clear('credo');
        self::assertNull(TempFile::path($name));

        $user->userId = '2';
        self::assertNull(TempFile::path($name));
    }

    public function testAPathFromTheBrowserIsRefused(): void
    {
        $other = $this->root . '/other.pdf';
        file_put_contents($other, 'pdf');
        TempFile::create('Recency-Result', 'pdf');

        self::assertNull(TempFile::path($other));
        self::assertNull(TempFile::path('../../other.pdf'));
        self::assertNull(TempFile::path(null));
    }

    public function testOldExportsAreDeletedExceptTheFileOfAQueuedEmail(): void
    {
        $paths = [];
        foreach (['new' => 6, 'old' => 8, 'queued' => 8, 'sent' => 8] as $label => $days) {
            $paths[$label] = TempFile::newPath(TempFile::create($label, $label === 'old' ? 'xlsx' : 'pdf'));
            file_put_contents($paths[$label], 'pdf');
            touch($paths[$label], time() - $days * 86400);
        }
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $db->query('CREATE TABLE temp_mail (temp_id INTEGER, attachment, status)', Adapter::QUERY_MODE_EXECUTE);
        $db->query('INSERT INTO temp_mail VALUES (1, ?, ?), (2, ?, ?), (3, NULL, ?)', [$paths['queued'], 'pending', $paths['sent'], 'not-sent', 'pending']);

        $command = new CommandTester(new DeleteOldExports(new TempMailTable($db)));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('deleted: 2', $command->getDisplay());
        self::assertSame(['new', 'queued'], array_keys(array_filter($paths, 'is_file')));
    }

    public function testTwoFilesMadeInTheSameSecondHaveDifferentNames(): void
    {
        self::assertNotSame(TempFile::create('Recency-Result', 'pdf'), TempFile::create('Recency-Result', 'pdf'));
    }
}
