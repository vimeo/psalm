<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Psalm\Context;
use Psalm\Tests\TestCase;

final class PopulatorTest extends TestCase
{
    /**
     * CodebaseTest covers the sharing
     */
    public function testUnitTestsDoNotShareEqualTypes(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public function f(string $a): void {}
                    public function g(string $b): void {}
                }
            ',
        );

        $this->analyzeFile('somefile.php', new Context());

        $methods = $this->project_analyzer->getCodebase()->classlike_storage_provider->get('a')->methods;

        self::assertEquals($methods['f']->params[0]->type, $methods['g']->params[0]->type);
        self::assertNotSame($methods['f']->params[0]->type, $methods['g']->params[0]->type);
    }
}
