<?php

namespace ApplicationTest;

use Laminas\View\Renderer\PhpRenderer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AuditTrailPageTest extends TestCase
{
    public function testEachValueOfTheCurrentRecordIsUnderItsOwnHeading(): void
    {
        $record = ['recency_id' => '7', 'unique_id' => 'U-7', 'mail_sent_status' => 'sent', 'sample_id' => 'S-7', 'patient_id' => 'P-7'];
        $columns = array_map(fn($name) => ['COLUMN_NAME' => $name], array_keys($record));
        $view = new PhpRenderer();
        $view->resolver()->setPaths([__DIR__ . '/../view']);
        $view->getHelperPluginManager()->setAllowOverride(true);
        $view->getHelperPluginManager()->setService('pageCode', new \Application\View\Helper\PageCode());
        $view->getHelperPluginManager()->setService('url', fn() => '/monitoring/audit-trail');
        $view->getHelperPluginManager()->setService('asset', fn(string $path) => $path);
        $view->plugin('basePath')->setBasePath('');

        $page = $view->render('application/monitoring/audit-trail', [
            'params' => ['sampleCode' => 'S-7'],
            'result' => ['auditColumns' => [['COLUMN_NAME' => 'revision'], ...$columns], 'recencyColumns' => $columns, 'auditInfo' => [['revision' => '1'] + $record], 'currentRecord' => $record],
        ]);

        $dom = new \DOMDocument();
        @$dom->loadHTML($page);
        $texts = fn($cell) => array_map(fn($node) => trim($node->textContent), iterator_to_array((new \DOMXPath($dom))->query("//table[@id='current']//$cell")));
        $this->assertSame(array_keys($record), $texts('th'));
        $this->assertSame(array_values($record), $texts('td'));
    }
}
