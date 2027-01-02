<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Service\PageCode;
use Application\Service\SecurityHeaders;
use PHPUnit\Framework\TestCase;

/** A script from another site can read the patient data on the page. */
final class PageFilesTest extends TestCase
{
    public function testNoPageLoadsScriptsOrStylesFromAnotherSite(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (["$root/module/Application/view", "$root/public/assets"] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $isPage = $file->getExtension() === 'phtml';
                if (!$isPage && $file->getExtension() !== 'css') {
                    continue;
                }
                $rule = '(?:@import\s*|url\()\s*["\']?(?:https?:)?//[^"\')]*' . ($isPage ? '|<(?:script|link)\b[^>]*\b(?:src|href)\s*=\s*["\']?\s*(?:https?:)?//[^"\'\s>]*' : '');
                if (preg_match_all("~$rule~i", (string) file_get_contents((string) $file), $tags)) {
                    $found[] = $file->getFilename() . ': ' . implode(', ', $tags[0]);
                }
            }
        }
        self::assertSame([], $found);
    }

    public function testEachScriptAndStyleHasAVersionInItsAddress(): void
    {
        $root = dirname(__DIR__, 3);
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/module/Application/view", \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all("~(\\S*)\\(?'?(/assets/[\\w./-]+\\.(?:js|css))\\b~", (string) file_get_contents((string) $file), $tags, PREG_SET_ORDER);
            foreach ($tags as [, $before, $path]) {
                self::assertStringEndsWith('$this->asset', rtrim($before, "('"), $file->getFilename() . ': ' . $path);
                self::assertFileExists("$root/public$path");
                $count++;
            }
        }
        self::assertGreaterThan(40, $count);

        $view = new \Laminas\View\Renderer\PhpRenderer();
        $view->plugin('basePath')->setBasePath('');
        $asset = new \Application\View\Helper\Asset();
        $asset->setView($view);
        self::assertSame('/assets/js/lists.js?v=' . filemtime("$root/public/assets/js/lists.js"), $asset('/assets/js/lists.js'));
    }

    public function testTheBrowserBlocksScriptsAndFramesOfOtherSites(): void
    {
        $lines = implode("\n", SecurityHeaders::lines('https://intelis.example.org:8443/app/?x=1; script-src *', true));
        self::assertStringContainsString("script-src-elem 'self' 'nonce-" . PageCode::value() . "';", $lines);
        self::assertStringContainsString("frame-ancestors 'self' https://intelis.example.org:8443;", $lines);
        self::assertStringNotContainsString('*', $lines);
        self::assertStringContainsString('Strict-Transport-Security', $lines);

        $local = implode("\n", SecurityHeaders::lines('', false));
        self::assertStringContainsString("frame-ancestors 'self';", $local);
        self::assertStringNotContainsString('Strict-Transport-Security', $local);
    }

    public function testEachPageLoadHasItsOwnCode(): void
    {
        $code = PageCode::ofRequest(null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $code);
        self::assertNotSame($code, PageCode::ofRequest(null));
        self::assertSame($code, PageCode::ofRequest($code), 'A page part carries the code of the open page.');
        foreach (["$code\n", "$code' *", '', 'abc', [$code]] as $sent) {
            self::assertNotSame($sent, PageCode::ofRequest($sent));
        }
    }

    public function testEachScriptBlockCarriesTheCode(): void
    {
        $missing = [];
        foreach (glob(dirname(__DIR__) . '/view/{layout,application/*}/*.phtml', GLOB_BRACE) as $file) {
            $page = (string) file_get_contents($file);
            preg_match_all('/<script\b(?:<\?.*?\?>|[^>])*>/s', $page, $tags);
            foreach ($tags[0] as $tag) {
                if (!str_contains($tag, 'nonce="<?php echo $this->pageCode(); ?>"') && !str_contains($tag, 'src=')) {
                    $missing[] = basename(dirname($file)) . '/' . basename($file) . ": $tag";
                }
            }
            // The browser blocks a link that runs code. javascript:void(0) does nothing, so it may stay.
            if (preg_match('/(?:href|src|action)=["\']javascript:(?!void)/i', $page)) {
                $missing[] = basename(dirname($file)) . '/' . basename($file) . ': javascript: link';
            }
        }
        self::assertSame([], $missing);
    }

    public function testEachRequiredFieldHasItsOwnMessage(): void
    {
        $missing = [];
        $count = 0;
        foreach (glob(dirname(__DIR__) . '/view/application/*/*.phtml') as $file) {
            // The PHP parts can hold a > that does not end the field
            $page = preg_replace('/<\?(php|=).*?\?>/s', 'php', (string) file_get_contents($file));
            // A setting decides which fields of the recency form are required
            $class = basename(dirname($file)) === 'recency' && preg_match('/^(add|edit)\./', basename($file)) ? 'form-(?:control|check-input php)' : 'isRequired';
            preg_match_all("/<(?:input|select|textarea)\b[^>]*\b$class\b[^>]*>/", $page, $fields);
            $count += count($fields[0]);
            foreach (preg_grep('/\btitle="[^"]+"/', $fields[0], PREG_GREP_INVERT) as $field) {
                $missing[] = basename(dirname($file)) . '/' . basename($file) . ': ' . $field;
            }
        }
        self::assertGreaterThan(70, $count);
        self::assertSame([], $missing);
    }

    public function testTheFontAndTheLibrariesAreOnOurServer(): void
    {
        $public = dirname(__DIR__, 3) . '/public';
        preg_match_all('/url\(([^)]+)\)/', (string) file_get_contents("$public/assets/fonts/nunito-sans/nunito-sans.css"), $urls);
        self::assertCount(4, $urls[1]);
        foreach ([...array_map(static fn ($url) => "fonts/nunito-sans/$url", $urls[1]), 'js/jquery.min.js', 'js/dualbox.min.js', 'js/two-lists.js', 'js/litmus.legacy.min.js', 'js/form-checks.js', 'js/mentat.min.js', 'css/mentat.css', 'js/blockblock.min.js'] as $file) {
            self::assertFileExists("$public/assets/$file");
        }
    }
}
