<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Provider;

use PhpParser\Node\Expr\Variable;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Tests\TestCase;
use Psalm\Type;

final class NodeDataProviderTest extends TestCase
{
    public function testRollbackRestoresWhatTheTrialOverwrote(): void
    {
        $node_data = new NodeDataProvider();
        $set = new Variable('set');
        $unset = new Variable('unset');
        $int = Type::getInt();

        $node_data->setType($set, $int);
        $node_data->setAssertions($set, null);
        $node_data->markOffsetChecked($set);

        $node_data->startTrial();
        $node_data->setType($set, Type::getString());
        $node_data->setType($unset, Type::getString());
        $node_data->setAssertions($set, []);
        $node_data->clearNodeOfTypeAndAssertions($set);
        $node_data->markOffsetChecked($unset);
        $node_data->rollbackTrial();

        $this->assertSame($int, $node_data->getType($set));
        $this->assertNull($node_data->getType($unset));
        $this->assertNull($node_data->getAssertions($set));
        $this->assertTrue($node_data->isOffsetChecked($set));
        $this->assertFalse($node_data->isOffsetChecked($unset));
    }

    public function testNestedTrialsRollBackTheirOwnWrites(): void
    {
        $node_data = new NodeDataProvider();
        $node = new Variable('a');
        $int = Type::getInt();
        $string = Type::getString();

        $node_data->startTrial();
        $node_data->setType($node, $int);
        $node_data->startTrial();
        $node_data->setType($node, $string);
        $node_data->markEvaluated([$node]);
        $node_data->rollbackTrial();

        $this->assertSame($int, $node_data->getType($node));
        $this->assertFalse($node_data->isEvaluated($node));

        $node_data->rollbackTrial();

        $this->assertNull($node_data->getType($node));

        // writes after the last trial are kept
        $node_data->setType($node, $string);
        $this->assertSame($string, $node_data->getType($node));
    }
}
