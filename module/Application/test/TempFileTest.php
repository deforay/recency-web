<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Service\TempFile;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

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

    public function testTwoFilesMadeInTheSameSecondHaveDifferentNames(): void
    {
        self::assertNotSame(TempFile::create('Recency-Result', 'pdf'), TempFile::create('Recency-Result', 'pdf'));
    }
}
