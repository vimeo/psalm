<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Override;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\FalsableReturnStatement;
use Psalm\Issue\InvalidReturnStatement;
use Psalm\Issue\LessSpecificReturnStatement;
use Psalm\Issue\MixedReturnStatement;
use Psalm\Issue\MixedReturnTypeCoercion;
use Psalm\Issue\NullableReturnStatement;
use Psalm\Type\Union;

/**
 * Reports how the value of a return statement fits the declared return type
 *
 * @internal
 */
final class ReturnTypeMismatchReporter extends TypeMismatchReporter
{
    /**
     * @param Union $value_type the returned type, expanded
     * @param Union $returned_type the returned type as inferred
     * @psalm-capabilities read-props
     */
    public function __construct(
        StatementsAnalyzer $statements_analyzer,
        Union $value_type,
        Union $expected_type,
        CodeLocation $location,
        private readonly Union $returned_type,
        private readonly string $cased_method_id,
        private readonly Context $context,
    ) {
        parent::__construct($statements_analyzer, $value_type, $expected_type, $location);
    }

    /**
     * PHP checks a callable where it is returned
     */
    #[Override]
    protected function isMatchAccepted(bool $type_match_found): bool
    {
        return $type_match_found
            && CallableTypeComparator::getNonStaticMethodsNotCallableInScope(
                $this->statements_analyzer,
                $this->value_type,
                $this->expected_type,
                $this->context,
            ) === [];
    }

    #[Override]
    protected function mixedCoercion(TypeComparisonResult $result): ?CodeIssue
    {
        if ($result->type_coerced_from_as_mixed) {
            return null;
        }

        if ($this->value_type->hasMixed()) {
            return new MixedReturnStatement('Could not infer a return type', $this->location);
        }

        $after = $this->getMoreGeneralMessageEnd();
        $explanation = $this->explain();
        $issue = new MixedReturnTypeCoercion(
            'The type \'' . $this->getReturnedTypeId() . $after . $explanation->lines,
            $this->location,
        );
        return self::explained($issue, $explanation, 'The type \'', $after);
    }

    #[Override]
    protected function coercion(): ?CodeIssue
    {
        $after = $this->getMoreGeneralMessageEnd();
        $explanation = $this->explain();
        $issue = new LessSpecificReturnStatement(
            'The type \'' . $this->getReturnedTypeId() . $after . $explanation->lines,
            $this->location,
        );
        return self::explained($issue, $explanation, 'The type \'', $after);
    }

    /**
     * ReturnTypeAnalyzer reports it once for the function-like
     *
     * @psalm-pure
     */
    #[Override]
    protected function toStringCast(): ?CodeIssue
    {
        return null;
    }

    #[Override]
    protected function mismatch(TypeComparisonResult $result, bool $possibly): ?CodeIssue
    {
        $after = '\' does not match the declared return type \'' . $this->expected_type->getId()
            . '\' for ' . $this->cased_method_id;
        $explanation = $this->explain();

        $issue = new InvalidReturnStatement(
            'The inferred type \'' . $this->getValueTypeId() . $after . $explanation->lines,
            $this->location,
        );
        return self::explained($issue, $explanation, 'The inferred type \'', $after);
    }

    #[Override]
    protected function possiblyNullIssue(): ?CodeIssue
    {
        return new NullableReturnStatement(
            'The declared return type \'' . $this->expected_type->getId() . '\' for ' . $this->cased_method_id
                . ' is not nullable, but the function returns \'' . $this->getValueTypeId() . '\'',
            $this->location,
        );
    }

    #[Override]
    protected function possiblyFalseIssue(): ?CodeIssue
    {
        return new FalsableReturnStatement(
            'The declared return type \'' . $this->expected_type->getId() . '\' for ' . $this->cased_method_id
                . ' does not allow false, but the function returns \'' . $this->getValueTypeId() . '\'',
            $this->location,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function isStrict(): bool
    {
        return $this->context->strict_types && !$this->expected_type->from_docblock;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function reportsPossiblyInvalid(): bool
    {
        return false;
    }

    #[Override]
    protected function acceptsNull(): bool
    {
        return parent::acceptsNull() || $this->expected_type->hasUnconstrainedMixedTemplate();
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getMoreGeneralMessageEnd(): string
    {
        return '\' is more general than the declared return type \'' . $this->expected_type->getId() . '\' for '
            . $this->cased_method_id;
    }

    private function getReturnedTypeId(): string
    {
        return TypeVariableResolver::resolveForMessage(
            $this->returned_type,
            $this->statements_analyzer->getCodebase(),
        )->getId();
    }
}
