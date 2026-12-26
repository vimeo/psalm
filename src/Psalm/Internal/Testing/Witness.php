<?php

declare(strict_types=1);

namespace Psalm\Internal\Testing;

use Override;
use PhpParser\Node;
use PhpParser\Node\Stmt\Nop;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Json\Json;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\StatementsSource;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * What an analyzed call of Psalm\Testing\assertType() saw, as JSON, or that Psalm skipped the code from here on, or,
 * without a message, that a file was analyzed to its end. It is recorded, kept or dropped like an issue at that place,
 * but never reported.
 *
 * @internal
 */
final class Witness extends CodeIssue implements AfterFileAnalysisInterface
{
    public const FUNCTION_ID = 'psalm\testing\asserttype';
    public const SKIPPED = 'skipped';

    /**
     * No reported issue has a type with a namespace: this is how IssueBuffer tells the data of a witness from an issue
     */
    #[Override]
    public static function getIssueType(): string
    {
        return self::class;
    }

    public static function register(Codebase $codebase): void
    {
        $functions = $codebase->functions;
        $functions->existence_provider->registerClosure(self::FUNCTION_ID, static fn(): bool => true);
        $functions->params_provider->registerClosure(self::FUNCTION_ID, static fn(): array => [
            new FunctionLikeParameter('expected', false, Type::getString(), is_optional: false),
            new FunctionLikeParameter('value', false, Type::getMixed(), is_optional: false),
        ]);
        $functions->return_type_provider->registerClosure(self::FUNCTION_ID, self::analyzeCall(...));
        $codebase->config->eventDispatcher->registerClass(self::class);
    }

    #[Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        $source = $event->getStatementsSource();

        // the analysis of a file where another one includes it doesn't stand for its own
        if ($source->getRequireNesting() === 0) {
            $location = new CodeLocation\Raw('', $source->getFilePath(), $source->getFileName(), 0, 0);
            IssueBuffer::bubbleUp(new self('', $location));
        }
    }

    /**
     * The errors in the code that is skipped would go unnoticed, as the one it is skipped for can be an expected one
     */
    public static function skip(SourceAnalyzer $source, ?Node $skipped, ?Context $context): void
    {
        // a block with only a comment has nothing to skip
        if ($skipped !== null
            && !$skipped instanceof Nop
            && $source->getProjectAnalyzer()->test_run !== null
            && !$context?->collect_initializations
            && !$context?->collect_mutations
        ) {
            IssueBuffer::bubbleUp(new self(self::SKIPPED, new CodeLocation($source, $skipped)));
        }
    }

    private static function analyzeCall(FunctionReturnTypeProviderEvent $event): Union
    {
        $source = $event->getStatementsSource();
        $types = [];

        foreach ($event->getCallArgs() as $i => $arg) {
            $types[$arg->name->name ?? $i] = $source instanceof StatementsAnalyzer && !$arg->unpack
                ? $source->node_data->getType($arg->value)
                : null;
        }

        $expected = $types['expected'] ?? $types[0] ?? null;
        $expected = $expected?->isSingleStringLiteral() ? $expected->getSingleStringLiteral()->value : null;
        $actual = $value = $types['value'] ?? $types[1] ?? null;
        if ($actual !== null) {
            // what a new object holds by now, which @psalm-check-type-exact doesn't see; the value itself stays open
            (new TypeVariableResolver($source->getCodebase(), construction_site_only: false))->traverse($actual);
        }

        $aliases = $source->getAliasedClassesFlipped();
        $written = $actual?->toNamespacedString($source->getNamespace(), $aliases, null, false);

        IssueBuffer::bubbleUp(new self(Json::encode([
            'line' => $event->getStmt()->getStartLine(),
            'expected' => $expected,
            'actual' => $actual?->getId(),
            'mismatch' => self::getMismatch($source, $expected, $actual),
            // the actual type as it is written in this scope, if it can be
            'suggested_type' => self::getMismatch($source, $written, $actual) === null ? $written : null,
        ]), new CodeLocation($source, $event->getStmt())));

        return $value === null || $value->isNever() ? Type::getMixed() : $value;
    }

    private static function getMismatch(StatementsSource $source, ?string $expected, ?Union $actual): ?string
    {
        if ($expected === null || $actual === null) {
            return 'assertType() takes a literal type string and a value Psalm infers a type for';
        }

        $codebase = $source->getCodebase();
        $aliases = $source->getAliases();
        $templates = $source->getTemplateTypeMap() ?? [];
        $self = $source->getFQCLN();
        $parent = $source->getParentFQCLN();

        try {
            $tokens = TypeTokenizer::getFullyQualifiedTokens($expected, $aliases, $templates, null, $self, $parent);
            $type = TypeParser::parseTokens($tokens, null, $templates, [], true);
        } catch (TypeParseTreeException $e) {
            return '"' . $expected . '" is not a type (' . $e->getMessage() . '), actual ' . $actual->getId();
        }

        $type = TypeExpander::expandUnion($codebase, $type, $self, $self, $parent);

        // the ids too: a template and mixed contain each other
        return $type->getId() === $actual->getId()
            && UnionTypeComparator::isContainedBy($codebase, $actual, $type, false, false, null, false, false)
            && UnionTypeComparator::isContainedBy($codebase, $type, $actual, false, false, null, false, false)
                ? null
                : 'Expected ' . $expected . ', actual ' . $actual->getId();
    }
}
