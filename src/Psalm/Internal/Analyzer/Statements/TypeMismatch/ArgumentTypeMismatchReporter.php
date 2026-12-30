<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Issue\ArgumentTypeCoercion;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ImplicitToStringCast;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidScalarArgument;
use Psalm\Issue\MixedArgumentTypeCoercion;
use Psalm\Issue\NullArgument;
use Psalm\Issue\PossiblyFalseArgument;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\Issue\PossiblyNullArgument;
use Psalm\Type\Union;

/**
 * @internal
 */
final class ArgumentTypeMismatchReporter extends TypeMismatchReporter
{
    /** echo and print take any scalar, which they cast to string */
    private readonly bool $casts_to_string;

    /**
     * @psalm-capabilities read-props
     */
    public function __construct(
        StatementsAnalyzer $statements_analyzer,
        Union $value_type,
        Union $expected_type,
        CodeLocation $location,
        private readonly int $argument_offset,
        private readonly ?string $cased_method_id,
        private readonly bool $strict_types,
    ) {
        parent::__construct($statements_analyzer, $value_type, $expected_type, $location);

        $this->casts_to_string = $cased_method_id === 'echo' || $cased_method_id === 'print';
    }

    /**
     * The start of the issue messages, built only when an issue is reported
     *
     * @psalm-capabilities read-props
     */
    private function argument(): string
    {
        return 'Argument ' . ($this->argument_offset + 1)
            . ($this->cased_method_id !== null && $this->cased_method_id !== '' ? ' of ' . $this->cased_method_id : '');
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function isStrict(): bool
    {
        return $this->strict_types
            && !$this->value_type->hasArray()
            && ($this->expected_type->flags & Union::FROM_DOCBLOCK) === 0
            && !$this->casts_to_string
            && $this->cased_method_id !== 'sprintf';
    }

    #[Override]
    protected function mixedCoercion(TypeComparisonResult $result): ?CodeIssue
    {
        if ($this->value_type->hasMixed()) {
            return null;
        }

        $before = $this->argument() . ' expects ' . $this->expected_type->getId() . ', but parent type ';
        $explanation = $this->explain();
        $issue = new MixedArgumentTypeCoercion(
            $before . $this->getValueTypeId() . ' provided' . $explanation->lines,
            $this->location,
            $this->cased_method_id,
            $this->statements_analyzer->variable_use_graph?->getOriginLocation($this->value_type, $this->location),
        );
        return self::explained($issue, $explanation, $before, ' provided');
    }

    #[Override]
    protected function coercion(): ?CodeIssue
    {
        if ($this->value_type->hasMixed() || $this->casts_to_string) {
            return null;
        }

        $before = $this->argument() . ' expects ' . $this->expected_type->getId() . ', but parent type ';
        $explanation = $this->explain();
        $issue = new ArgumentTypeCoercion(
            $before . $this->getValueTypeId() . ' provided' . $explanation->lines,
            $this->location,
            $this->cased_method_id,
        );
        return self::explained($issue, $explanation, $before, ' provided');
    }

    #[Override]
    protected function toStringCast(): ?CodeIssue
    {
        if ($this->casts_to_string) {
            return null;
        }

        return new ImplicitToStringCast(
            $this->argument() . ' expects ' . $this->expected_type->getId()
                . ', but ' . $this->getValueTypeId() . ' provided with a __toString method',
            $this->location,
        );
    }

    #[Override]
    protected function mismatch(TypeComparisonResult $result): ?CodeIssue
    {
        if ($result->scalar_type_match_found && $this->casts_to_string) {
            return null;
        }

        $possibly = !$result->scalar_type_match_found && $this->canFit();
        $before = $this->argument() . ' expects ' . $this->expected_type->getId()
            . ($possibly ? ', but possibly different type ' : ', but ')
            . (($this->value_type->flags & Union::POSSIBLY_UNDEFINED) !== 0 ? 'possibly undefined ' : '');
        $explanation = $this->explain();
        $message = $before . $this->getValueTypeId() . ' provided' . $explanation->lines;

        if ($result->scalar_type_match_found) {
            $issue = new InvalidScalarArgument($message, $this->location, $this->cased_method_id);
        } elseif ($possibly) {
            $issue = new PossiblyInvalidArgument($message, $this->location, $this->cased_method_id);
        } else {
            $issue = new InvalidArgument($message, $this->location, $this->cased_method_id);
        }

        return self::explained($issue, $explanation, $before, ' provided');
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function ignoresFalse(): bool
    {
        return !isset($this->expected_type->getAtomicTypes()['true']);
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function nullIssue(): CodeIssue
    {
        return new NullArgument(
            $this->argument() . ' cannot be null, null value provided to parameter with type '
                . $this->expected_type->getId(),
            $this->location,
            $this->cased_method_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function possiblyNullIssue(): CodeIssue
    {
        return new PossiblyNullArgument(
            $this->argument() . ' cannot be null, possibly null value provided',
            $this->location,
            $this->cased_method_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function falseIssue(): CodeIssue
    {
        return new InvalidArgument(
            $this->argument() . ' cannot be false, false value provided to parameter with type '
                . $this->expected_type->getId(),
            $this->location,
            $this->cased_method_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function possiblyFalseIssue(): CodeIssue
    {
        return new PossiblyFalseArgument(
            $this->argument() . ' cannot be false, possibly false value provided',
            $this->location,
            $this->cased_method_id,
        );
    }

    #[Override]
    protected function acceptsNull(): bool
    {
        return $this->casts_to_string || parent::acceptsNull();
    }

    #[Override]
    protected function acceptsFalse(): bool
    {
        return $this->casts_to_string || parent::acceptsFalse();
    }
}
