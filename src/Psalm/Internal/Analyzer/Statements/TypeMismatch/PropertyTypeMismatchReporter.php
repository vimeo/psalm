<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ImplicitToStringCast;
use Psalm\Issue\InvalidPropertyAssignmentValue;
use Psalm\Issue\MixedPropertyTypeCoercion;
use Psalm\Issue\PossiblyFalsePropertyAssignmentValue;
use Psalm\Issue\PossiblyInvalidPropertyAssignmentValue;
use Psalm\Issue\PossiblyNullPropertyAssignmentValue;
use Psalm\Issue\PropertyTypeCoercion;
use Psalm\Type\Union;

/**
 * @internal
 */
final class PropertyTypeMismatchReporter extends TypeMismatchReporter
{
    /**
     * @param string $name the property as written at the assignment
     * @param bool $defers_mismatch a mismatch is reported by reportDeferredMismatch(), once the other properties the
     *                              assignment may write are checked
     * @psalm-capabilities read-props
     */
    public function __construct(
        StatementsAnalyzer $statements_analyzer,
        Union $value_type,
        Union $expected_type,
        CodeLocation $location,
        private readonly string $name,
        private readonly string $property_id,
        private readonly bool $strict_types,
        private readonly bool $defers_mismatch = false,
    ) {
        parent::__construct($statements_analyzer, $value_type, $expected_type, $location);
    }

    public function reportDeferredMismatch(bool $possibly): void
    {
        $this->add($this->createMismatch($possibly));
    }

    #[Override]
    protected function mixedCoercion(TypeComparisonResult $result): ?CodeIssue
    {
        $message = $this->name . ' expects \'' . $this->expected_type->getId() . '\', '
            . ' parent type `' . $this->value_type->getId() . '` provided';
        $issue = new MixedPropertyTypeCoercion(
            $message . $this->explain(),
            $this->location,
            $this->property_id,
        );
        $issue->dupe_key = $message;

        return $issue;
    }

    #[Override]
    protected function coercion(): ?CodeIssue
    {
        $message = $this->name . ' expects \'' . $this->expected_type->getId() . '\', '
            . ' parent type \'' . $this->value_type->getId() . '\' provided';
        $issue = new PropertyTypeCoercion(
            $message . $this->explain(),
            $this->location,
            $this->property_id,
        );
        $issue->dupe_key = $message;

        return $issue;
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function toStringCast(): ?CodeIssue
    {
        return new ImplicitToStringCast(
            $this->name . ' expects \'' . $this->expected_type->__toString() . '\', '
                . '\'' . $this->value_type->__toString() . '\' provided with a __toString method',
            $this->location,
        );
    }

    #[Override]
    protected function mismatch(TypeComparisonResult $result, bool $possibly): ?CodeIssue
    {
        return $this->defers_mismatch ? null : $this->createMismatch($possibly);
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function possiblyNullIssue(): ?CodeIssue
    {
        return new PossiblyNullPropertyAssignmentValue(
            $this->name . ' with non-nullable declared type \'' . $this->expected_type->__toString()
                . '\' cannot be assigned nullable type \'' . $this->value_type->__toString() . '\'',
            $this->location,
            $this->property_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function possiblyFalseIssue(): ?CodeIssue
    {
        return new PossiblyFalsePropertyAssignmentValue(
            $this->name . ' with non-falsable declared type \'' . $this->expected_type->__toString()
                . '\' cannot be assigned possibly false type \'' . $this->value_type->__toString() . '\'',
            $this->location,
            $this->property_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function isStrict(): bool
    {
        return $this->strict_types && !$this->expected_type->from_docblock;
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function reportsPossiblyInvalid(): bool
    {
        return !$this->defers_mismatch;
    }

    private function createMismatch(bool $possibly): CodeIssue
    {
        $reasons = $this->explain();

        if ($possibly) {
            $message = $this->name . ' with declared type \'' . $this->expected_type->getId()
                . '\' cannot be assigned possibly different type \'' . $this->value_type->getId() . '\'';
            $issue = new PossiblyInvalidPropertyAssignmentValue(
                $message . $reasons,
                $this->location,
                $this->property_id,
            );
        } else {
            $message = $this->name . ' with declared type \'' . $this->expected_type->getId()
                . '\' cannot be assigned type \'' . $this->value_type->getId() . '\'';
            $issue = new InvalidPropertyAssignmentValue($message . $reasons, $this->location, $this->property_id);
        }

        $issue->dupe_key = $message;

        return $issue;
    }
}
