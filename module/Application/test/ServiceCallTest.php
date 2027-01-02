<?php

declare(strict_types=1);

namespace ApplicationTest;

use PHPUnit\Framework\TestCase;

final class ServiceCallTest extends TestCase
{
    public function testEveryServiceMethodThatAPageCallsExists(): void
    {
        $missing = [];
        $calls = 0;
        foreach (glob(__DIR__ . '/../../*/src/*/Controller/*.php') as $file) {
            preg_match_all('/\$this->(\w+Service)->(\w+)\(/', file_get_contents($file), $found, PREG_SET_ORDER);
            foreach ($found as [, $property, $method]) {
                $calls++;
                // PHP ignores capital letters in the name of a method, and so does method_exists
                if (!method_exists('Application\Service\\' . ucfirst($property), $method)) {
                    $missing[] = basename($file) . ': ' . $property . '->' . $method;
                }
            }
        }
        self::assertGreaterThan(100, $calls);
        self::assertSame([], array_values(array_unique($missing)));
    }
}
