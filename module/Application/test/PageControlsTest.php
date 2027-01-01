<?php

declare(strict_types=1);

namespace ApplicationTest;

use PHPUnit\Framework\TestCase;

/** page-controls.js handles only the markup that the pages use. */
final class PageControlsTest extends TestCase
{
    public function testEveryControlOfThePagesHasAHandler(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents("$root/public/assets/js/page-controls.js");
        // The charts of the dashboard appear without a script
        $known = ['toggle="appear"'];
        $missing = [];
        $count = 0;
        foreach (self::pages() as $name => $page) {
            preg_match_all('/data-((?:toggle|dismiss)="[^"]*")/', $page, $controls);
            foreach ($controls[1] as $control) {
                $count++;
                if (!in_array($control, $known, true) && !str_contains($script, "[data-$control]")) {
                    $missing[] = "$name: $control";
                }
            }
        }
        self::assertGreaterThan(15, $count);
        self::assertSame([], $missing);
    }

    /** A second copy takes the place of the first, and the plugins of the first are gone. */
    public function testThePagesLoadJqueryOnce(): void
    {
        $root = dirname(__DIR__, 3);
        $copies = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/public/assets", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'js' && preg_match('/jQuery requires a window with a document/', (string) file_get_contents((string) $file))) {
                $copies[] = $file->getFilename();
            }
        }
        self::assertSame(['jquery.min.js'], $copies);
        foreach (self::pages() as $name => $page) {
            // Only these two are complete pages. The layout holds all the others.
            $expected = str_contains($page, '</body>') && $name !== 'layout/error.phtml' ? 1 : 0;
            self::assertSame($expected, substr_count($page, 'jquery.min.js'), $name);
        }
    }

    /** DataTables 3 has only the new names, and a list with an old name stays empty. */
    public function testNoListUsesTheOldNamesOfDataTables(): void
    {
        $old = '/\.dataTable\s*\(|\.fn(?:Settings|Draw|SetColumnVis|Destroy|Filter|AddData|ClearTable|GetData|GetNodes)\b'
            . '|\b(?:sAjaxSource|fnServerData|aoColumns|aoColumnDefs|aaSorting|sClass|bSortable|bVisible|bServerSide|bProcessing|bDestroy|bAutoWidth)\b'
            . '|dataTables_/';
        $lists = 0;
        foreach (self::pages() as $name => $page) {
            $lists += substr_count($page, 'listRequest(');
            self::assertSame(0, preg_match($old, $page, $found), $name . ': ' . ($found[0] ?? ''));
        }
        self::assertSame(27, $lists);
    }

    /** jQuery 4 has no $.trim() and the other small helpers. JavaScript has its own. */
    public function testNoPageCallsAHelperThatJquery4Removed(): void
    {
        $pages = [...self::pages()];
        foreach (glob(dirname(__DIR__, 3) . '/public/assets/{js,js/plugins/*,js/plugins/*/js,plugins/*}/*.js', GLOB_BRACE) as $file) {
            $pages[basename($file)] = (string) file_get_contents($file);
        }
        foreach (['recency/add.phtml', 'bootstrap-datepicker.min.js', 'dataTables.min.js'] as $name) {
            self::assertArrayHasKey($name, $pages);
        }
        // A minified file gives jQuery a name of one letter
        $removed = '/(?<![\w$.])(?:(?:\$|jQuery)\.(?:trim|type|now)|(?:\$|jQuery|[a-z])\.(?:parseJSON|isFunction|isArray|isNumeric|isWindow|camelCase))\s*\(/';
        foreach ($pages as $name => $page) {
            self::assertSame(0, preg_match($removed, $page, $found), $name . ': ' . ($found[0] ?? ''));
        }
    }

    /** @return iterable<string, string> */
    private static function pages(): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/view', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'phtml') {
                yield basename($file->getPath()) . '/' . $file->getFilename() => (string) file_get_contents((string) $file);
            }
        }
    }
}
