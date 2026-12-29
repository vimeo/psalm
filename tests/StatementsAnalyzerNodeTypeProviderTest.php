<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PhpParser\Node\Expr\Variable;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;

final class StatementsAnalyzerNodeTypeProviderTest extends TestCase
{
    /**
     * @psalm-capabilities read-props|read-globals
     */
    private function makeStatementsAnalyzer(): StatementsAnalyzer
    {
        $file_analyzer = new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');

        return new StatementsAnalyzer($file_analyzer, new NodeDataProvider(), false);
    }

    public function testReusesTheProviderWhileNodeDataIsUnchanged(): void
    {
        $statements_analyzer = $this->makeStatementsAnalyzer();

        $this->assertSame(
            $statements_analyzer->getNodeTypeProvider(),
            $statements_analyzer->getNodeTypeProvider(),
        );
    }

    public function testFollowsSwappedNodeData(): void
    {
        $statements_analyzer = $this->makeStatementsAnalyzer();
        $expr = new Variable('a');

        $statements_analyzer->node_data->setType($expr, Type::getInt());
        $provider = $statements_analyzer->getNodeTypeProvider();

        $old_node_data = $statements_analyzer->node_data;
        $statements_analyzer->node_data = new NodeDataProvider();
        $statements_analyzer->node_data->setType($expr, Type::getString());

        $this->assertSame('int', $provider->getType($expr)?->getId());

        $swapped_provider = $statements_analyzer->getNodeTypeProvider();

        $this->assertNotSame($provider, $swapped_provider);
        $this->assertSame('string', $swapped_provider->getType($expr)?->getId());

        $swapped_provider->setType($expr, Type::getFloat());
        $this->assertSame('float', $statements_analyzer->node_data->getType($expr)?->getId());
        $this->assertSame('int', $old_node_data->getType($expr)?->getId());

        $statements_analyzer->node_data = $old_node_data;

        $this->assertSame($provider, $statements_analyzer->getNodeTypeProvider());
        $this->assertSame('int', $statements_analyzer->getNodeTypeProvider()->getType($expr)?->getId());
    }

    public function testSeesTypesSetAfterItWasHandedOut(): void
    {
        $statements_analyzer = $this->makeStatementsAnalyzer();
        $expr = new Variable('a');

        $provider = $statements_analyzer->getNodeTypeProvider();
        $this->assertNull($provider->getType($expr));

        $statements_analyzer->node_data->setType($expr, Type::getInt());

        $this->assertSame('int', $provider->getType($expr)?->getId());
    }
}
