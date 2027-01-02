<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Closure;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Codebase\MutationLevelResolver;
use Psalm\Storage\Capabilities;
use Psalm\Tests\TestCase;
use ReflectionProperty;

use function array_keys;
use function basename;

/**
 * @psalm-import-type MutationInfo from MutationLevelResolver
 */
final class CodeUseGraphTest extends TestCase
{
    /**
     * Nothing is treated as external code in these unit tests.
     *
     * @return Closure(string): bool
     * @psalm-pure
     */
    private static function notExternal(): Closure
    {
        return static fn(string $_node_id): bool => false;
    }

    public function testConstantNodeNormalizesNamespaceCaseAndLeadingSlash(): void
    {
        self::assertSame(
            CodeUseGraph::constantNode('foo\bar\Baz'),
            CodeUseGraph::constantNode('\Foo\bar\Baz'),
        );
        self::assertSame('foo\bar\Baz', CodeUseGraph::constantMemberId('\Foo\bar\Baz'));
    }

    public function testResolvesCyclesRecursively(): void
    {
        $graph = new CodeUseGraph();
        // method ids (with ::) so they are not free-function entry points
        $used_a = CodeUseGraph::functionLikeNode('used\\c::a');
        $used_b = CodeUseGraph::functionLikeNode('used\\c::b');
        $unused_a = CodeUseGraph::functionLikeNode('unused\\c::a');
        $unused_b = CodeUseGraph::functionLikeNode('unused\\c::b');

        $graph->addEdge($used_a, $used_b);
        $graph->addEdge($used_b, $used_a);
        $graph->addEdge($unused_a, $unused_b);
        $graph->addEdge($unused_b, $unused_a);
        $graph->markAsPublicApi($used_a);

        $graph->resolve(self::notExternal());

        self::assertTrue($graph->isUsed($used_a));
        self::assertTrue($graph->isUsed($used_b));
        self::assertFalse($graph->isUsed($unused_a));
        self::assertFalse($graph->isUsed($unused_b));
    }

    public function testPotentialCallsOnlyMakeNodesPossiblyUsed(): void
    {
        $graph = new CodeUseGraph();
        $file = CodeUseGraph::fileNode('/entry.php');
        $class = CodeUseGraph::classNode('a');
        $entry = CodeUseGraph::functionLikeNode('a::entry');
        $helper = CodeUseGraph::functionLikeNode('a::helper');
        $read = CodeUseGraph::propertyNode('a', 'read');
        $written = CodeUseGraph::propertyNode('a', 'written');
        $dead = CodeUseGraph::propertyNode('a', 'dead');
        $graph->addEdge($file, $class);
        $graph->addEdge($entry, $helper);
        $graph->addEdge($helper, $read);
        $graph->addEdge($helper, $written, CodeUseGraph::EDGE_WRITE);
        $graph->resolve(self::notExternal(), [
            $file => [$class => [$entry => true]],
        ]);

        foreach ([$entry, $helper, $read] as $node) {
            self::assertFalse($graph->isUsed($node));
            self::assertTrue($graph->isPossiblyUsed($node));
        }

        self::assertFalse($graph->isPossiblyUsed($written));
        self::assertFalse($graph->isPossiblyUsed($dead));
        self::assertTrue($graph->isUsed($class));
        self::assertFalse($graph->isPossiblyUsed($class));
        self::assertSame([$entry => true], $graph->getPossiblyUsedReferencingNodes($helper));
    }

    public function testPotentialCallWaitsForItsReceiverClass(): void
    {
        $graph = new CodeUseGraph();
        $file = CodeUseGraph::fileNode('/entry.php');
        $class_a = CodeUseGraph::classNode('a');
        $class_b = CodeUseGraph::classNode('b');
        $entry = CodeUseGraph::functionLikeNode('a::entry');
        $b_action = CodeUseGraph::functionLikeNode('b::action');
        $graph->addEdge($file, $class_a);
        $graph->addEdge($entry, $class_b);
        $graph->resolve(self::notExternal(), [
            // b is only instantiated by a::entry, itself only possibly used
            $file => [$class_a => [$entry => true], $class_b => [$b_action => true]],
        ]);

        self::assertTrue($graph->isPossiblyUsed($class_b));
        self::assertTrue($graph->isPossiblyUsed($b_action));

        $graph->resolve(self::notExternal(), [
            $file => [$class_b => [$b_action => true]],
        ]);

        self::assertFalse($graph->isPossiblyUsed($b_action));
    }

    public function testPotentialReachabilityCanActivateDeferredOverrides(): void
    {
        $graph = new CodeUseGraph();
        $file = CodeUseGraph::fileNode('/entry.php');
        $class_a = CodeUseGraph::classNode('a');
        $class_b = CodeUseGraph::classNode('b');
        $entry = CodeUseGraph::functionLikeNode('a::entry');
        $parent = CodeUseGraph::functionLikeNode('parent::api');
        $override = CodeUseGraph::functionLikeNode('b::api');
        $graph->addEdge($file, $class_a);
        $graph->addEdge($entry, $class_b);
        $graph->addEdge($parent, $override, CodeUseGraph::EDGE_OVERRIDE);
        $graph->markAsPublicApi($parent);

        $graph->resolve(self::notExternal());

        self::assertFalse($graph->isUsed($override));
        self::assertFalse($graph->isPossiblyUsed($override));

        $graph->resolve(self::notExternal(), [
            $file => [$class_a => [$entry => true]],
        ]);

        self::assertTrue($graph->isPossiblyUsed($class_b));
        self::assertTrue($graph->isPossiblyUsed($override));
        self::assertFalse($graph->isUsed($override));
    }

    public function testReplayedUseWaitsForTheClassOfItsTarget(): void
    {
        $graph = new CodeUseGraph();
        $class_node = CodeUseGraph::classNode('child');
        $method_node = CodeUseGraph::functionLikeNode('child::boot');

        $graph->enterReplayedCode();
        $graph->addReference($class_node, null, file_path: 'a.php');
        $graph->addReference($method_node, null, file_path: 'a.php');
        $graph->leaveReplayedCode();

        $graph->resolve(self::notExternal());
        self::assertFalse($graph->isUsed($class_node));
        self::assertFalse($graph->isUsed($method_node));

        $graph->addReference($class_node, null, file_path: 'b.php');
        $graph->resolve(self::notExternal());
        self::assertTrue($graph->isUsed($class_node));
        self::assertTrue($graph->isUsed($method_node));
    }

    public function testReplayedUseGivesWayToAnotherUseButNotToAWrite(): void
    {
        $class_node = CodeUseGraph::classNode('child');
        $property_node = CodeUseGraph::propertyNode('child', 'name');

        foreach ([[true, false], [false, true]] as $replayed_in_turn) {
            $graph = new CodeUseGraph();

            foreach ($replayed_in_turn as $replayed) {
                if ($replayed) {
                    $graph->enterReplayedCode();
                    $graph->addReference($class_node, null, file_path: 'a.php');
                    $graph->addReference($property_node, null, file_path: 'a.php');
                    $graph->leaveReplayedCode();
                } else {
                    $graph->addReference($class_node, null, file_path: 'a.php');
                    $graph->addReference($property_node, null, null, CodeUseGraph::EDGE_WRITE, 'a.php');
                }
            }

            $graph->resolve(self::notExternal());
            self::assertTrue($graph->isUsed($class_node));
            self::assertTrue($graph->isUsed($property_node));
        }
    }

    public function testReplayedUseIsAReferenceToTheMember(): void
    {
        $graph = new CodeUseGraph();
        $context = new Context('Base');
        $context->calling_method_id = 'base::greet';

        $graph->enterReplayedCode();
        $graph->addReference(CodeUseGraph::functionLikeNode('child::sign'), $context);
        $graph->leaveReplayedCode();

        self::assertSame(['child::sign' => ['base::greet' => true]], $graph->getFunctionLikeReferencesToMembers());
    }

    public function testReplayedUseFromAClosureIsAnEscapeWhateverTheOrder(): void
    {
        $run = CodeUseGraph::functionLikeNode('base::run');
        $show = CodeUseGraph::functionLikeNode('base::show');
        $context = new Context('Base');
        $context->calling_method_id = 'base::run';

        foreach ([[false], [true], [true, false], [false, true]] as $escapes) {
            $graph = new CodeUseGraph();

            foreach ($escapes as $is_replayed_escape) {
                if ($is_replayed_escape) {
                    $graph->enterReplayedCode();
                    $graph->enterEscapingCode();
                    $graph->addReference($show, $context);
                    $graph->leaveEscapingCode();
                    $graph->leaveReplayedCode();
                } else {
                    $graph->addReference($show, $context);
                }
            }

            self::assertSame(
                $escapes === [false] ? [$show => true] : [],
                $graph->getOnlyReachableThrough([$run => true], static fn(string $_): bool => false, []),
            );
        }
    }

    public function testImplicitCallGivesWayToUseAndEscapeInEitherOrder(): void
    {
        $class_node = CodeUseGraph::classNode('widget');
        $method_node = CodeUseGraph::functionLikeNode('widget::__invoke');

        foreach ([CodeUseGraph::EDGE_USE, CodeUseGraph::EDGE_ESCAPE] as $use_type) {
            foreach ([
                [$use_type, CodeUseGraph::EDGE_IMPLICIT_CALL],
                [CodeUseGraph::EDGE_IMPLICIT_CALL, $use_type],
            ] as [$first_type, $second_type]) {
                $graph = new CodeUseGraph();
                $graph->addEdge($class_node, $method_node, $first_type);
                $graph->addEdge($class_node, $method_node, $second_type);

                self::assertSame([$class_node => true], $graph->getReferencingNodes($method_node, $use_type));
                self::assertSame([], $graph->getReferencingNodes($method_node, CodeUseGraph::EDGE_IMPLICIT_CALL));
            }
        }
    }

    public function testDynamicNameIsOnlyReachedFromItsCallers(): void
    {
        $graph = new CodeUseGraph();
        $cli = CodeUseGraph::functionLikeNode('a::cli');
        $web = CodeUseGraph::functionLikeNode('a::web');
        $target = CodeUseGraph::functionLikeNode('t::target');
        $name = CodeUseGraph::dynamicNameNode('a::');
        $is_entry_point = static fn(string $node_id): bool => $node_id !== $target;
        $graph->addEdge($cli, $target);

        $calls = [
            $name => [CodeUseGraph::classNode('a') => [$target => true]],
            $cli => [CodeUseGraph::PUBLIC_API => [$name => true]],
        ];
        self::assertSame(
            [$target => true],
            $graph->getOnlyReachableThrough([$cli => true], $is_entry_point, $calls),
        );

        $calls[$web] = [CodeUseGraph::PUBLIC_API => [$name => true]];
        self::assertSame([], $graph->getOnlyReachableThrough([$cli => true], $is_entry_point, $calls));
    }

    public function testPotentialCallFromDeadMethodReachesNothing(): void
    {
        $graph = new CodeUseGraph();
        $file = CodeUseGraph::fileNode('/entry.php');
        $class = CodeUseGraph::classNode('a');
        $dead_dispatch = CodeUseGraph::functionLikeNode('a::dead');
        $entry = CodeUseGraph::functionLikeNode('a::entry');
        $property = CodeUseGraph::propertyNode('a', 'value');
        $graph->addEdge($file, $class);
        $graph->addEdge($entry, $property);
        $graph->addEdge($dead_dispatch, $class);
        $graph->resolve(self::notExternal(), [
            $dead_dispatch => [$class => [$entry => true]],
        ]);

        self::assertFalse($graph->isPossiblyUsed($entry));
        self::assertFalse($graph->isPossiblyUsed($property));
    }

    public function testUsedReturnUsesFunction(): void
    {
        $graph = new CodeUseGraph();
        $function = CodeUseGraph::functionLikeNode('a\\c::m');
        $return = CodeUseGraph::functionLikeReturnNode('a\\c::m');
        $graph->addEdge($return, $function, CodeUseGraph::EDGE_RETURN);
        $graph->markAsPublicApi($return);

        $graph->resolve(self::notExternal());

        self::assertTrue($graph->isUsed($return));
        self::assertTrue($graph->isUsed($function));
        self::assertSame([$return => true], $graph->getReferencingNodes($function));
    }

    public function testCanResolveAgainAfterGraphChanges(): void
    {
        $graph = new CodeUseGraph();
        $a = CodeUseGraph::functionLikeNode('a\\c::m');
        $b = CodeUseGraph::functionLikeNode('b\\c::m');
        $graph->markAsPublicApi($a);
        $graph->resolve(self::notExternal());
        self::assertFalse($graph->isUsed($b));

        $graph->addEdge($a, $b);
        $graph->resolve(self::notExternal());

        self::assertTrue($graph->isUsed($b));
    }

    public function testWriteEdgeDoesNotMarkPropertyUsed(): void
    {
        $graph = new CodeUseGraph();
        $property = CodeUseGraph::propertyNode('a\\c', 'value');

        // a read from top-level code of /read.php, a write from /write.php
        $graph->addReference($property, null, null, CodeUseGraph::EDGE_USE, '/read.php');
        $graph->addReference($property, null, null, CodeUseGraph::EDGE_WRITE, '/write.php');

        $graph->resolve(self::notExternal());
        self::assertTrue($graph->isUsed($property), 'a read keeps the property used');

        // dropping the only read leaves just the write, which must not keep it used
        $graph->removeReferencesFromFile('/read.php');
        $graph->resolve(self::notExternal());

        self::assertFalse($graph->isUsed($property), 'a write alone does not use the property');
        self::assertSame(
            [CodeUseGraph::fileNode('/write.php') => true],
            $graph->getReferencingNodes($property),
        );
    }

    /**
     * @param lowercase-string&non-falsy-string $method_id
     */
    private static function addMethodReference(
        CodeUseGraph $graph,
        string $method_id,
        string $target_node,
        string $file_path,
    ): void {
        $context = new Context();
        $context->calling_method_id = $method_id;

        $graph->addReference($target_node, $context, null, CodeUseGraph::EDGE_USE, $file_path);
    }

    public function testRemovingReferencesFromFileLeavesOtherFilesAndSeesLaterNodes(): void
    {
        $graph = new CodeUseGraph();
        $target = CodeUseGraph::propertyNode('t\\c', 'value');
        $method_a = CodeUseGraph::functionLikeNode('a\\c::m');
        $method_b = CodeUseGraph::functionLikeNode('b\\c::m');
        $method_a2 = CodeUseGraph::functionLikeNode('a\\c::n');

        self::addMethodReference($graph, 'a\\c::m', $target, '/a.php');
        self::addMethodReference($graph, 'b\\c::m', $target, '/b.php');

        $graph->removeReferencesFromFile('/a.php');

        self::assertSame([$method_b => true], $graph->getReferencingNodes($target));

        // a node added to the file after the removal must be found by the next one
        self::addMethodReference($graph, 'a\\c::n', $target, '/a.php');
        self::assertSame([$method_b => true, $method_a2 => true], $graph->getReferencingNodes($target));

        $graph->removeReferencesFromFile('/a.php');

        self::assertSame([$method_b => true], $graph->getReferencingNodes($target));
        self::assertNull($graph->getNodeFile($method_a));
        self::assertNull($graph->getNodeFile($method_a2));
        self::assertSame('/b.php', $graph->getNodeFile($method_b));
    }

    public function testFileIndexIsNotRebuiltBetweenRemovals(): void
    {
        $graph = new CodeUseGraph();
        $target = CodeUseGraph::propertyNode('t\\c', 'value');

        self::addMethodReference($graph, 'a\\c::m', $target, '/a.php');
        self::addMethodReference($graph, 'b\\c::m', $target, '/b.php');

        $index = new ReflectionProperty(CodeUseGraph::class, 'file_nodes');

        $graph->removeReferencesFromFile('/a.php');
        self::assertIsArray($index->getValue($graph), 'the index is built by the first removal');

        $graph->removeReferencesFromFile('/b.php');
        self::assertSame([], $index->getValue($graph), 'removals update the index instead of dropping it');

        self::addMethodReference($graph, 'c\\c::m', $target, '/c.php');
        self::assertSame(
            [
                '/c.php' => [CodeUseGraph::functionLikeNode('c\\c::m') => true],
            ],
            $index->getValue($graph),
            'additions update the index instead of dropping it',
        );
    }

    public function testCacheDataRoundTripsIntoEmptyAndPopulatedGraphs(): void
    {
        $target = CodeUseGraph::propertyNode('t\\c', 'value');
        $other = CodeUseGraph::propertyNode('t\\c', 'other');
        $method_a = CodeUseGraph::functionLikeNode('a\\c::m');
        $method_b = CodeUseGraph::functionLikeNode('b\\c::m');

        $source = new CodeUseGraph();
        self::addMethodReference($source, 'a\\c::m', $target, '/a.php');
        $source->addReference($target, null, null, CodeUseGraph::EDGE_WRITE, '/w.php');

        $empty = new CodeUseGraph();
        $empty->loadCacheData($source->getCacheData());

        self::assertSame($source->getReferencingNodes($target), $empty->getReferencingNodes($target));
        self::assertSame('/a.php', $empty->getNodeFile($method_a));

        // nodes added after loading are indexed on both sides, and files can still be invalidated
        self::addMethodReference($empty, 'b\\c::m', $other, '/b.php');
        self::assertSame([$method_b => true], $empty->getReferencingNodes($other));
        $empty->removeReferencesFromFile('/a.php');
        self::assertSame([CodeUseGraph::fileNode('/w.php') => true], $empty->getReferencingNodes($target));

        $populated = new CodeUseGraph();
        self::addMethodReference($populated, 'b\\c::m', $target, '/b.php');
        $populated->loadCacheData($source->getCacheData());

        self::assertSame(
            [$method_b => true, $method_a => true, CodeUseGraph::fileNode('/w.php') => true],
            $populated->getReferencingNodes($target),
        );
        self::assertSame('/b.php', $populated->getNodeFile($method_b));
    }

    public function testMergedNodesAreFoundByALaterFileRemoval(): void
    {
        $target = CodeUseGraph::propertyNode('t\\c', 'value');
        $method_a = CodeUseGraph::functionLikeNode('a\\c::m');
        $method_b = CodeUseGraph::functionLikeNode('b\\c::m');
        $method_c = CodeUseGraph::functionLikeNode('c\\c::m');

        $merged = new CodeUseGraph();
        self::addMethodReference($merged, 'b\\c::m', $target, '/b.php');

        $loaded_source = new CodeUseGraph();
        self::addMethodReference($loaded_source, 'c\\c::m', $target, '/c.php');

        $graph = new CodeUseGraph();
        self::addMethodReference($graph, 'a\\c::m', $target, '/a.php');

        // builds the file index
        $graph->removeReferencesFromFile('/unrelated.php');

        $graph->addGraph($merged);
        $graph->loadCacheData($loaded_source->getCacheData());

        self::assertSame(
            [$method_a => true, $method_b => true, $method_c => true],
            $graph->getReferencingNodes($target),
        );

        $graph->removeReferencesFromFile('/b.php');
        self::assertSame([$method_a => true, $method_c => true], $graph->getReferencingNodes($target));
        self::assertNull($graph->getNodeFile($method_b));

        $graph->removeReferencesFromFile('/c.php');
        self::assertSame([$method_a => true], $graph->getReferencingNodes($target));
        self::assertNull($graph->getNodeFile($method_c));
        self::assertSame('/a.php', $graph->getNodeFile($method_a));
    }

    public function testRemovingAFileRemovesAllItsNodes(): void
    {
        $graph = new CodeUseGraph();
        $target_one = CodeUseGraph::propertyNode('t\\c', 'one');
        $target_two = CodeUseGraph::propertyNode('t\\c', 'two');
        $method_a = CodeUseGraph::functionLikeNode('a\\c::m');
        $method_a2 = CodeUseGraph::functionLikeNode('a\\c::n');
        $method_a3 = CodeUseGraph::functionLikeNode('a\\c::o');
        $method_b = CodeUseGraph::functionLikeNode('b\\c::m');

        self::addMethodReference($graph, 'a\\c::m', $target_one, '/a.php');
        self::addMethodReference($graph, 'a\\c::n', $target_one, '/a.php');
        self::addMethodReference($graph, 'a\\c::n', $target_two, '/a.php');
        self::addMethodReference($graph, 'a\\c::o', $target_two, '/a.php');
        self::addMethodReference($graph, 'b\\c::m', $target_one, '/b.php');
        self::addMethodReference($graph, 'b\\c::m', $target_two, '/b.php');

        $graph->removeReferencesFromFile('/a.php');

        self::assertSame([$method_b => true], $graph->getReferencingNodes($target_one));
        self::assertSame([$method_b => true], $graph->getReferencingNodes($target_two));
        self::assertNull($graph->getNodeFile($method_a));
        self::assertNull($graph->getNodeFile($method_a2));
        self::assertNull($graph->getNodeFile($method_a3));
        self::assertSame('/b.php', $graph->getNodeFile($method_b));
    }

    public function testRemovingAFileKeepsTheNodesAskedFor(): void
    {
        $graph = new CodeUseGraph();
        $target_one = CodeUseGraph::propertyNode('t\\c', 'one');
        $target_two = CodeUseGraph::propertyNode('t\\c', 'two');
        $method_a = CodeUseGraph::functionLikeNode('a\\c::m');
        $method_a2 = CodeUseGraph::functionLikeNode('a\\c::n');
        $method_a3 = CodeUseGraph::functionLikeNode('a\\c::o');

        self::addMethodReference($graph, 'a\\c::m', $target_one, '/a.php');
        self::addMethodReference($graph, 'a\\c::n', $target_one, '/a.php');
        self::addMethodReference($graph, 'a\\c::n', $target_two, '/a.php');
        self::addMethodReference($graph, 'a\\c::o', $target_two, '/a.php');

        $graph->removeReferencesFromFile('/a.php', [$method_a2 => true, $method_a3 => true]);

        self::assertSame([$method_a2 => true], $graph->getReferencingNodes($target_one));
        self::assertSame([$method_a2 => true, $method_a3 => true], $graph->getReferencingNodes($target_two));
        self::assertNull($graph->getNodeFile($method_a));
        self::assertSame('/a.php', $graph->getNodeFile($method_a2));
        self::assertSame('/a.php', $graph->getNodeFile($method_a3));
    }

    public function testGraphWithoutEdgesRecordsNeitherEdgesNorTheirFilesAndLocations(): void
    {
        $target = CodeUseGraph::propertyNode('t\\c', 'value');
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $graph = new CodeUseGraph(collect_locations: true, record_edges: false);

        $context = new Context();
        $context->calling_method_id = 'a\\c::m';
        $graph->addReference($target, $context, new Raw('', '/a.php', 'a.php', 0, 0));
        $graph->addEdge($method, $target);
        $graph->markAsPublicApi($method);

        self::assertSame([], $graph->getAllReferences());
        self::assertSame([], $graph->getReferenceLocations($target));
        self::assertNull($graph->getNodeFile($method));

        $cache_data = $graph->getCacheData();
        self::assertSame([], $cache_data['edges']);
        self::assertSame([], $cache_data['node_files']);
        self::assertFalse($cache_data['edges_recorded']);
    }

    public function testGraphWithoutEdgesRecordsTheEdgesToItsRecordedTargets(): void
    {
        $private_method = CodeUseGraph::functionLikeNode('a\\c::helper');
        $public_method = CodeUseGraph::functionLikeNode('a\\c::run');
        $graph = new CodeUseGraph(record_edges: false);
        $graph->recorded_targets = [$private_method => true];

        self::addMethodReference($graph, 'a\\c::m', $private_method, '/a.php');
        self::addMethodReference($graph, 'a\\c::m', $public_method, '/a.php');
        $graph->addEdge(CodeUseGraph::functionLikeNode('a\\c::n'), $private_method, CodeUseGraph::EDGE_ESCAPE);
        $graph->addEdge(CodeUseGraph::functionLikeNode('a\\c::n'), $public_method, CodeUseGraph::EDGE_ESCAPE);

        self::assertTrue($graph->recordsEdges());
        self::assertSame(
            [
                CodeUseGraph::functionLikeNode('a\\c::m') => true,
                CodeUseGraph::functionLikeNode('a\\c::n') => true,
            ],
            $graph->getReferencingNodes($private_method),
        );
        self::assertSame([], $graph->getReferencingNodes($public_method));
        // the graph has no edges to the other nodes to cache
        $cache_data = $graph->getCacheData();
        self::assertSame([], $cache_data['edges']);
        self::assertFalse($cache_data['edges_recorded']);
    }

    public function testGraphRecordingEdgesDoesNotRecordANodeUsingItself(): void
    {
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $graph = new CodeUseGraph(record_edges: true);

        $graph->addEdge($method, $method);

        self::assertSame([], $graph->getAllReferences());
    }

    public function testGraphWithEdgesNotesTheFilesOfItsReferencesAndMutationInfo(): void
    {
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $graph = new CodeUseGraph();
        self::addMethodReference($graph, 'a\\c::m', CodeUseGraph::propertyNode('t\\c', 'value'), '/a.php');

        self::assertTrue($graph->getCacheData()['edges_recorded']);

        $other_method = CodeUseGraph::functionLikeNode('b\\c::m');
        $graph->addMutationInfo($other_method, self::mutationInfo('/b.php'));
        self::assertSame('/a.php', $graph->getNodeFile($method));
        self::assertSame('/b.php', $graph->getNodeFile($other_method));
    }

    public function testCachedEdgesAreNotLoadedIntoAGraphWithoutEdges(): void
    {
        $target = CodeUseGraph::propertyNode('t\\c', 'value');
        $method = CodeUseGraph::functionLikeNode('a\\c::m');

        $source = new CodeUseGraph();
        self::addMethodReference($source, 'a\\c::m', $target, '/a.php');
        $source->addMutationInfo($method, self::mutationInfo('/a.php'));

        $graph = new CodeUseGraph(record_edges: false);
        $graph->loadCacheData($source->getCacheData());

        self::assertSame([], $graph->getAllReferences());
        self::assertSame([], $graph->getCacheData()['edges']);
        self::assertSame('/a.php', $graph->getNodeFile($method));
        self::assertArrayHasKey($method, $graph->getMutationInfo());
    }

    public function testMutationInfoOfAGraphWithoutEdgesIsRemovedWithItsFile(): void
    {
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $other_method = CodeUseGraph::functionLikeNode('b\\c::m');
        $graph = new CodeUseGraph(record_edges: false);

        // builds the index of the files, which the nodes added later must be found in
        $graph->removeReferencesFromFile('/none.php');

        $graph->addMutationInfo($method, self::mutationInfo('/a.php'));
        $graph->addMutationInfo($other_method, self::mutationInfo('/b.php'));
        self::assertSame('/a.php', $graph->getNodeFile($method));

        // the first file seen stays
        $graph->addMutationInfo($method, self::mutationInfo('/moved.php'));
        self::assertSame('/a.php', $graph->getNodeFile($method));

        $graph->removeReferencesFromFile('/a.php');

        self::assertSame([$other_method], array_keys($graph->getMutationInfo()));
    }

    public function testMutationInfoOfAGraphWithEdgesIsRemovedWithItsFile(): void
    {
        $fn_a = CodeUseGraph::functionLikeNode('show@aaaaaaaaaaaaaaaa');
        $fn_b = CodeUseGraph::functionLikeNode('show@bbbbbbbbbbbbbbbb');
        $graph = new CodeUseGraph(record_edges: true);

        $graph->addMutationInfo($fn_a, self::mutationInfo('/a.php'));
        $graph->addMutationInfo($fn_b, self::mutationInfo('/b.php'));

        $graph->removeReferencesFromFile('/a.php');

        self::assertSame([$fn_b], array_keys($graph->getMutationInfo()));
    }

    public function testMutationInfosOfOneRunAreMergedAcrossWorkers(): void
    {
        $method = CodeUseGraph::functionLikeNode('a\\t::m');

        // a trait method as analysed for one class using it, in a worker...
        $worker = new CodeUseGraph();
        $worker->addMutationInfo($method, [
            'intrinsic' => Capabilities::READ_PROPS,
            'allowed' => Capabilities::ALL,
            'callees' => ['a\\t::ref' => true, 'a\\t::shared' => true],
            'wildcards' => ['f' => ['a']],
        ] + self::mutationInfo('/t.php'));

        // ...and for another class using it, in another process
        $main = new CodeUseGraph();
        $main->addMutationInfo($method, [
            'intrinsic' => Capabilities::WRITE_THIS_PROPS,
            'allowed' => Capabilities::EXTERNAL_MUTATION_FREE,
            'callees' => ['a\\c::ref' => true, 'a\\t::shared' => false],
            'default_intrinsic' => Capabilities::IO,
            'report' => false,
            'wildcards' => ['f' => ['a', 'b'], 'g' => ['c']],
        ] + self::mutationInfo('/t.php'));

        $main->addGraph($worker);

        $info = $main->getMutationInfo()[$method];

        self::assertSame(Capabilities::READ_PROPS | Capabilities::WRITE_THIS_PROPS, $info['intrinsic']);
        self::assertSame(Capabilities::EXTERNAL_MUTATION_FREE, $info['allowed']);
        self::assertSame(
            ['a\\c::ref' => true, 'a\\t::shared' => false, 'a\\t::ref' => true],
            $info['callees'],
        );
        self::assertSame(Capabilities::IO, $info['default_intrinsic']);
        self::assertFalse($info['report']);
        self::assertSame(['f' => ['a', 'b'], 'g' => ['c']], $info['wildcards'] ?? null);
    }

    public function testMutationInfoOfAPreviousRunIsReplacedAndNeverReplaces(): void
    {
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $cached_info = ['intrinsic' => Capabilities::IO, 'fresh' => false] + self::mutationInfo('/a.php');

        $graph = new CodeUseGraph();
        $graph->addMutationInfo($method, $cached_info);
        $graph->addMutationInfo($method, self::mutationInfo('/a.php'));

        self::assertSame(Capabilities::NONE, $graph->getMutationInfo()[$method]['intrinsic']);

        $cached = new CodeUseGraph();
        $cached->addMutationInfo($method, $cached_info);
        $graph->addGraph($cached);

        self::assertSame(Capabilities::NONE, $graph->getMutationInfo()[$method]['intrinsic']);
        self::assertTrue($graph->getMutationInfo()[$method]['fresh']);
    }

    /**
     * @return MutationInfo
     * @psalm-pure
     */
    private static function mutationInfo(string $file_path): array
    {
        return [
            'intrinsic' => 0,
            'allowed' => 0,
            'callees' => [],
            'default_intrinsic' => 0,
            'default_callees' => [],
            'location' => new Raw('', $file_path, basename($file_path), 0, 0),
            'cased_name' => 'm',
            'suppressed_issues' => [],
            'class' => null,
            'start' => 0,
            'fresh' => true,
            'report' => true,
        ];
    }

    public function testExternalCallerMarksTargetUsed(): void
    {
        $graph = new CodeUseGraph();
        $method = CodeUseGraph::functionLikeNode('a\\c::m');
        $external = CodeUseGraph::functionLikeNode('vendor\\c::caller');
        $graph->addEdge($external, $method);

        // the caller belongs to code outside the project, so what it calls is used
        $graph->resolve(static fn(string $node_id): bool => $node_id === $external);

        self::assertTrue($graph->isUsed($method));
    }
}
