<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLike\ReturnTypeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLike\ReturnTypeCollector;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\TypeExpander;
use Psalm\StatementsSource;
use Psalm\Type;
use Psalm\Type\Union;
use WeakMap;

use function array_diff;
use function array_filter;
use function array_values;
use function count;
use function in_array;
use function trim;

/**
 * Turns the analyses of methods, hooks and files into the types of a TypeReport
 *
 * The types of a class wait for the code that declares it: only once that is analysed is it known what that code was
 * analysed for, and whether it reaches the class.
 *
 * @internal
 * @psalm-type Types = array<string, array<string, array<string, ?string>>> by file, site and analysis
 */
final class TypeCollector
{
    public readonly TypeReport $report;

    private readonly CanonicalNames $names;

    /** @var WeakMap<NodeDataProvider, BodyTypes> */
    private WeakMap $bodies;

    /** @var array<string, array<int, Types>> the types of the classes not collected yet, by file and offset */
    private array $class_types = [];

    /**
     * @psalm-capabilities read-props
     */
    public function __construct(private readonly Codebase $codebase)
    {
        $this->report = new TypeReport();
        $this->names = new CanonicalNames($codebase);
        $this->bodies = new WeakMap();
    }

    public function getBody(NodeDataProvider $node_data): BodyTypes
    {
        return $this->bodies[$node_data] ??= new BodyTypes();
    }

    /**
     * @param array<Node> $stmts
     */
    public function startFile(string $file_path, array $stmts): void
    {
        unset($this->class_types[$file_path]);
        $this->report->addFile($file_path, $stmts);
    }

    /**
     * @param array<Node> $stmts
     */
    public function endFile(string $file_path, array $stmts, NodeDataProvider $node_data): void
    {
        $this->report->addTypes($this->collect($file_path, $stmts, $node_data, null));
        $this->forgetFile($file_path);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetFile(string $file_path): void
    {
        unset($this->class_types[$file_path]);
    }

    /**
     * Drops the classes a function declares, for an analysis of it that is not reported
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetClassesIn(string $file_path, Node $function): void
    {
        foreach ($this->class_types[$file_path] ?? [] as $offset => $_) {
            if ($offset > $function->getStartFilePos() && $offset < $function->getEndFilePos()) {
                unset($this->class_types[$file_path][$offset]);
            }
        }
    }

    /**
     * @param Node\FunctionLike $function a method, or the closure a property hook is analysed as
     * @param FunctionLikeAnalyzer<*> $analyzer
     */
    public function addMember(
        Node\FunctionLike $function,
        FunctionLikeAnalyzer $analyzer,
        string $class_name,
        NodeDataProvider $node_data,
    ): void {
        $class_storage = $this->codebase->classlike_storage_provider->get($class_name);
        $class_location = $class_storage->stmt_location;

        if ($class_location === null) {
            return;
        }

        $class_file_path = $class_location->file_path;
        $class_offset = $class_location->raw_file_start;

        // an anonymous class is only told apart in the code of a trait, which others use too
        $analysis = match (true) {
            !$class_storage->anonymous => $class_storage->name,
            self::isInTrait($analyzer) => TypeReport::getAnonymousClassId($class_file_path, $class_offset),
            default => '',
        };

        $types = $this->collect(
            $analyzer->getFilePath(),
            [$function],
            $node_data,
            $class_file_path === $analyzer->getFilePath() ? $class_offset : -1,
        );

        $this->class_types[$class_file_path][$class_offset] ??= [];
        self::merge($this->class_types[$class_file_path][$class_offset], $types, $analysis);
    }

    /**
     * @param array<Node> $nodes
     * @param ?int $class_offset where the class starts whose member the nodes are, null for those of a file
     * @return Types
     */
    private function collect(
        string $file_path,
        array $nodes,
        NodeDataProvider $node_data,
        ?int $class_offset,
    ): array {
        $types = [];
        $body = $this->getBody($node_data);

        (new NodeTraverser(new TypeSiteVisitor(
            function (SiteKind $kind, Node $node) use (&$types, $body, $file_path, $node_data): void {
                $type = $body->getType($kind, $node, $node_data);
                $types[$file_path][TypeReport::getId($kind, $node)]['']
                    = $type !== null ? $this->names->print($type) : null;
            },
            function (Stmt\ClassLike $class) use (&$types, $file_path, $class_offset): void {
                $offset = $class->getStartFilePos();

                // a method of a trait can create the class it is analysed for
                if ($offset === $class_offset) {
                    return;
                }

                if (isset($this->class_types[$file_path][$offset])) {
                    self::merge($types, $this->class_types[$file_path][$offset], '');
                    unset($this->class_types[$file_path][$offset]);
                } elseif ($class_offset !== null) {
                    // this analysis doesn't reach the class, those for other users of the trait may
                    (new NodeTraverser(new TypeSiteVisitor(
                        static function (SiteKind $kind, Node $node) use (&$types, $file_path): void {
                            $types[$file_path][TypeReport::getId($kind, $node)][''] = null;
                        },
                    )))->traverse([$class]);
                }
            },
        )))->traverse($nodes);

        return $types;
    }

    /**
     * @param Types $types
     * @param Types $added
     * @param string $analysis what the code around the added types was analysed for
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function merge(array &$types, array $added, string $analysis): void
    {
        foreach ($added as $file_path => $types_by_site) {
            foreach ($types_by_site as $id => $types_by_analysis) {
                foreach ($types_by_analysis as $inner_analysis => $type) {
                    $types[$file_path][$id][trim($analysis . "\0" . $inner_analysis, "\0")] = $type;
                }
            }
        }
    }

    private static function isInTrait(StatementsSource $source): bool
    {
        while (!$source instanceof ClassLikeAnalyzer && ($outer = $source->getSource()) !== $source) {
            $source = $outer;
        }

        return $source instanceof TraitAnalyzer;
    }

    /**
     * The type the analysed body returns, whatever is declared
     *
     * @param FunctionLikeAnalyzer<*> $analyzer
     */
    public function inferReturnType(
        Node\FunctionLike $function,
        FunctionLikeAnalyzer $analyzer,
        NodeDataProvider $node_data,
        bool $has_yield,
        bool $has_returned,
    ): Union {
        $stmts = $function->getStmts() ?? [];

        if ($function instanceof Expr\ArrowFunction) {
            // each call of getStmts() makes another statement
            $return = new Stmt\Return_($function->expr, $function->expr->getAttributes());
            $type = $node_data->getType($function->expr)
                ?? ($analyzer->has_unanalyzed_code ? null : Type::getMixed());

            // as ReturnAnalyzer has it
            if ($type !== null) {
                $node_data->setType($return, $type->isVoid() ? Type::getNull() : $type);
            }

            $stmts = [$return];
        }

        $control_actions = ScopeAnalyzer::getControlActions($stmts, $node_data, [], false, true);
        $end_is_reached = in_array(ScopeAnalyzer::ACTION_NONE, $control_actions, true);
        $yield_types = [];
        $parts = ReturnTypeCollector::getReturnTypes(
            $this->codebase,
            $node_data,
            $stmts,
            $yield_types,
            $has_yield,
            $analyzer->has_unanalyzed_code,
        );

        if ($has_yield) {
            $type = ReturnTypeCollector::getGeneratorType($this->codebase, $parts, $yield_types, $end_is_reached);
        } elseif ($control_actions === [ScopeAnalyzer::ACTION_END]) {
            $type = Type::getNever();
        } else {
            $parts = ReturnTypeAnalyzer::addImplicitNullReturn($parts, $has_returned, $end_is_reached);

            if (array_diff($control_actions, [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_RETURN]) !== []) {
                $parts[] = Type::getVoid();
            }

            if (count($parts) > 1) {
                $parts = array_values(array_filter($parts, static fn(Union $part): bool => !$part->isNever()));
            }

            $type = $parts !== [] ? Type::combineUnionTypeArray($parts, $this->codebase) : Type::getVoid();
        }

        $source = $analyzer->getSource();
        $type = TypeExpander::expandUnion(
            $this->codebase,
            $type,
            $source->getFQCLN(),
            $source->getFQCLN(),
            $source->getParentFQCLN(),
        );

        return $has_yield && $analyzer instanceof ClosureAnalyzer ? $analyzer->bindGenerators($type) : $type;
    }

    /**
     * @psalm-pure
     */
    public static function isPropertyHook(Node\FunctionLike $function): bool
    {
        return $function->getAttribute(ClassAnalyzer::PROPERTY_HOOK_ATTRIBUTE) !== null;
    }
}
