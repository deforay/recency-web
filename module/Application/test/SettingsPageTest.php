<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\GlobalConfigTable;
use Application\Service\LogoImage;
use Laminas\Db\Adapter\Adapter;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SettingsPageTest extends TestCase
{
    private const GIF = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";

    private string $folder;
    private Adapter $db;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/settings-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/logo_image', 0775, true);
        define('UPLOAD_PATH', $this->folder);
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->db->query('CREATE TABLE global_config (config_id INTEGER PRIMARY KEY, display_name, global_name COLLATE NOCASE, global_value)', Adapter::QUERY_MODE_EXECUTE);
        foreach (['header' => 'old', 'email_password' => 'old-secret', 'db_version' => '1.0.5', 'logo_image' => 'old.png', 'mandatory_fields' => '', 'display_fields' => ''] as $name => $value) {
            $this->db->query('INSERT INTO global_config (display_name, global_name, global_value) VALUES (?, ?, ?)', [$name, $name, $value]);
        }
        file_put_contents($this->folder . '/logo_image/old.png', 'x');
        file_put_contents($this->folder . '/keep.txt', 'x');
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...glob($this->folder . '/logo_image/*'), $this->folder . '/keep.txt']);
        rmdir($this->folder . '/logo_image');
        rmdir($this->folder);
    }

    private function save(array $params): array
    {
        $fields = ['selectedRecencyDataAttr' => '0', 'allFields' => '["Age"]', 'selectedRecencyDataAttr2' => '0', 'allFields2' => '["Age"]'];
        $table = new GlobalConfigTable($this->db);
        $table->updateGlobalConfigDetails($params + $fields);
        return $table->fetchGlobalConfig();
    }

    public function testASaveChangesOnlyTheSettingsOfTheForm(): void
    {
        $saved = $this->save(['header' => 'new', 'email_password' => 'x', 'EMAIL_PASSWORD' => 'x', 'DB_Version' => '9.9.9', 'db_version' => '9.9.9', 'logo_image' => '../keep.txt']);

        self::assertSame(['new', 'old-secret', '1.0.5', 'old.png'], [$saved['header'], $saved['email_password'], $saved['db_version'], $saved['logo_image']]);
        self::assertFileExists($this->folder . '/logo_image/old.png');
    }

    public function testRemovingTheLogoDeletesNoOtherFile(): void
    {
        $saved = $this->save(['removeLogoImage' => '../keep.txt']);

        self::assertSame('', $saved['logo_image']);
        self::assertFileExists($this->folder . '/keep.txt');
        self::assertFileDoesNotExist($this->folder . '/logo_image/old.png');
        LogoImage::delete('../keep.txt', LogoImage::folder());
        self::assertFileExists($this->folder . '/keep.txt');
    }

    public function testAFileThatIsNotAnImageKeepsTheOldLogo(): void
    {
        $upload = $this->folder . '/logo_image/upload';
        file_put_contents($upload, '<?php echo 1;');
        $_FILES = ['logo_image' => ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $upload, 'error' => UPLOAD_ERR_OK]];

        self::assertSame('old.png', $this->save([])['logo_image']);
        self::assertStringContainsString('The logo was not saved', (new Container('alert'))->alertMsg);
        self::assertFileExists($this->folder . '/logo_image/old.png');
    }

    #[DataProvider('files')]
    public function testTheContentDecidesTheExtension(string $name, string $content, ?string $extension): void
    {
        $upload = $this->folder . '/logo_image/upload';
        file_put_contents($upload, $content);

        $saved = LogoImage::save(['name' => $name, 'type' => 'image/png', 'tmp_name' => $upload], LogoImage::folder(), rename(...));

        self::assertSame($extension, $saved === null ? null : preg_replace('/^logo-[0-9a-f]{16}\./', '', $saved));
        self::assertSame($saved !== null, $saved !== null && is_file($this->folder . '/logo_image/' . $saved));
    }

    public static function files(): array
    {
        return [
            'image' => ['logo.gif', self::GIF, 'gif'],
            'image with a program in it' => ['logo.php', self::GIF . '<?php echo 1;', 'gif'],
            'program' => ['logo.png', '<?php echo 1;', null],
            'page' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', null],
            'only the start of an image' => ['logo.gif', substr(self::GIF, 0, 13), null],
            'too large' => ['logo.gif', substr_replace(self::GIF, "\xff\xff", 6, 2), null],
            'empty' => ['logo.png', '', null],
        ];
    }

    public function testTheListDoesNotShowTheEmailPassword(): void
    {
        $list = (new GlobalConfigTable($this->db))->fetchGlobalConfigDetails(['sEcho' => '1', 'sSearch' => 'e']);

        self::assertStringNotContainsString('old-secret', json_encode($list));
        self::assertStringContainsString('1.0.5', json_encode((new GlobalConfigTable($this->db))->fetchGlobalConfigDetails(['sEcho' => '1'])));
    }
}
