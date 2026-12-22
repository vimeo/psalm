<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\NullCancellation;
use Amp\Sync\Channel;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Fork\InitScannerTask;
use Psalm\Internal\Fork\ShutdownScannerTask;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Storage\FunctionStorage;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Type;

use function Amp\Sync\createChannelPair;
use function array_keys;
use function dirname;

use const DIRECTORY_SEPARATOR;

final class ScannerTasksTest extends TestCase
{
    /**
     * A forked scanner worker starts with the stubs the parent has, which the parent does not need back, so it
     * reports only the functions and constants it added itself.
     */
    public function testWorkerReportsOnlyTheGlobalsItAdded(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $codebase->functions->addGlobalFunction('inherited_function', new FunctionStorage());
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', Type::getInt());
        $codebase->addUnresolvedGlobalConstant('INHERITED_UNRESOLVED_CONSTANT', new ScalarValue(1));

        (new InitScannerTask())->run($channel, new NullCancellation());

        $codebase->functions->addGlobalFunction('Added_Function', new FunctionStorage());
        $codebase->addGlobalConstantType('ADDED_CONSTANT', Type::getString());
        $codebase->addUnresolvedGlobalConstant('ADDED_UNRESOLVED_CONSTANT', new ScalarValue(2));

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        $this->assertSame(['added_function'], array_keys($result['global_functions']));
        $this->assertSame(['ADDED_CONSTANT'], array_keys($result['global_constants']));
        $this->assertSame(['ADDED_UNRESOLVED_CONSTANT'], array_keys($result['unresolved_global_constants']));
    }

    public function testAWorkerReportsTheIssueHandlersItsScanUsed(): void
    {
        $config = Config::loadFromXML(
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR,
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="tests" />
                </projectFiles>
                <issueHandlers>
                    <ParseError>
                        <errorLevel type="suppress">
                            <directory name="tests" />
                        </errorLevel>
                    </ParseError>
                </issueHandlers>
            </psalm>',
        );
        $codebase = (new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        ))->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();
        $file_path = __DIR__ . DIRECTORY_SEPARATOR . 'A.php';

        (new InitScannerTask())->run($channel, new NullCancellation());

        $this->addFile(
            $file_path,
            '<?php
                use Other\A;
                class A {}
            ',
        );
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanner->scanFiles($codebase->classlikes);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        $this->assertSame([], $result['issues']);
        $this->assertSame([['type' => 'ParseError', 'index' => 0, 'count' => 1]], $result['issue_handlers']);
    }

    public function testTheStoragesAWorkerReportsShareEqualDeclaredTypes(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        (new InitScannerTask())->run($channel, new NullCancellation());

        foreach (['A', 'B'] as $class) {
            $this->addFile(
                $class . '.php',
                '<?php
                    final class ' . $class . ' {
                        public string $p = "";
                        public function f(string $s, A $a): int { return 0; }
                    }
                    function ' . $class . '_function(string $s): int { return 0; }
                ',
            );
            $codebase->scanner->addFileToDeepScan($class . '.php');
        }

        $codebase->scanner->scanFiles($codebase->classlikes);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        $a = $result['classlike_storage']['a'];
        $b = $result['classlike_storage']['b'];
        $a_function = $result['file_storage']['a.php']->functions['a_function'];

        $this->assertNotNull($a->methods['f']->params[0]->type);
        $this->assertSame($a->methods['f']->params[0]->type, $b->methods['f']->params[0]->type);
        $this->assertSame($a->methods['f']->return_type, $b->methods['f']->return_type);
        $this->assertSame($a->properties['p']->type, $b->properties['p']->type);
        $this->assertSame($a->methods['f']->return_type, $a_function->return_type);
        // a class name is checked at each place
        $this->assertNotSame($a->methods['f']->params[1]->type, $b->methods['f']->params[1]->type);
    }

    /**
     * Merging what a worker reports into the parent leaves it with the same globals as merging all the worker has
     * (see Functions::addGlobalFunctions()), including when the worker replaced a stub it inherited.
     */
    public function testMergingWhatTheWorkerReportsLeavesTheParentWithAllOfTheWorkersGlobals(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $inherited = new FunctionStorage();
        $codebase->functions->addGlobalFunction('inherited_function', $inherited);
        $inherited_constant = Type::getInt();
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', $inherited_constant);

        (new InitScannerTask())->run($channel, new NullCancellation());

        $added = new FunctionStorage();
        $codebase->functions->addGlobalFunction('inherited_function', new FunctionStorage());
        $codebase->functions->addGlobalFunction('added_function', $added);
        $added_constant = Type::getString();
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', Type::getString());
        $codebase->addGlobalConstantType('ADDED_CONSTANT', $added_constant);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        // The stubs are static, so the parent is a new codebase with only what it had before the fork
        $parent = (new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        ))->getCodebase();
        $parent->functions->addGlobalFunction('inherited_function', $inherited);
        $parent->addGlobalConstantType('INHERITED_CONSTANT', $inherited_constant);
        $parent->functions->addGlobalFunctions($result['global_functions']);
        $parent->addGlobalConstantTypes($result['global_constants']);

        $this->assertSame(
            ['inherited_function' => $inherited, 'added_function' => $added],
            $parent->functions->getAllStubbedFunctions(),
        );
        $this->assertSame(
            ['INHERITED_CONSTANT' => $inherited_constant, 'ADDED_CONSTANT' => $added_constant],
            $parent->getAllStubbedConstants(),
        );
    }
}
