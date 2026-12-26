<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function strlen;
use function substr;

/**
 * Reports how a value fits the type expected where it goes (an argument, a property, a returned value) once
 * UnionTypeComparator::isContainedBy() compared them. Each subclass gives the issues of its place.
 *
 * @internal
 */
abstract class TypeMismatchReporter
{
    /**
     * @param bool $can_fit false when no part of the value fits, whatever the types say
     */
    public function __construct(
        protected readonly StatementsAnalyzer $statements_analyzer,
        protected readonly Union $value_type,
        protected readonly Union $expected_type,
        protected readonly CodeLocation $location,
        private readonly bool $can_fit = true,
    ) {
    }

    /**
     * Reports the coercion, __toString cast or mismatch found by the comparison
     *
     * @return bool whether the value fits the expected type, through a coercion or not
     */
    final public function reportComparison(bool $type_match_found, TypeComparisonResult $result): bool
    {
        $type_match_found = $this->isMatchAccepted($type_match_found);

        // under strict_types, a native type casts neither a scalar nor an object
        if (($result->scalar_type_match_found || $result->to_string_cast) && $this->isStrict()) {
            $result->scalar_type_match_found = false;

            if ($result->to_string_cast) {
                // the object fits neither through the cast nor through a coercion of the cast string
                $result->to_string_cast = false;
                $result->type_coerced = false;
                $result->type_coerced_from_mixed = false;
                $type_match_found = false;
            }
        }

        if ($result->type_coerced) {
            $this->add($result->type_coerced_from_mixed ? $this->mixedCoercion($result) : $this->coercion());
        }

        if ($result->to_string_cast) {
            $this->add($this->toStringCast());
        }

        if ($type_match_found || $result->type_coerced) {
            return true;
        }

        if (self::fitsWithUnknownClasses(
            $this->statements_analyzer->getCodebase(),
            $this->value_type,
            $this->expected_type,
        )) {
            return true;
        }

        $this->add($this->mismatch($result));

        return false;
    }

    /**
     * Whether the place accepts a match the comparison found: a place may check more than the types
     */
    protected function isMatchAccepted(bool $type_match_found): bool
    {
        return $type_match_found;
    }

    /**
     * Reports a null or a false value, or a possibly null or false one, the expected type does not accept
     *
     * @return bool whether the value is null or false, and the expected type does not accept it
     */
    final public function reportNullAndFalse(): bool
    {
        if (UnionTypeComparator::allowsNull($this->value_type) && !$this->acceptsNull()) {
            if ($this->value_type->isNull()) {
                $this->add($this->nullIssue());

                return true;
            }

            if (!$this->value_type->ignore_nullable_issues) {
                $this->add($this->possiblyNullIssue());
            }
        }

        if (UnionTypeComparator::allowsFalse($this->value_type) && !$this->acceptsFalse()) {
            if ($this->value_type->isFalse()) {
                $this->add($this->falseIssue());

                return true;
            }

            if (!$this->value_type->ignore_falsable_issues) {
                $this->add($this->possiblyFalseIssue());
            }
        }

        return false;
    }

    /**
     * Whether some of the values of the type can fit the expected type
     */
    final public function canFit(): bool
    {
        return $this->can_fit && UnionTypeComparator::canBeContainedBy(
            $this->statements_analyzer->getCodebase(),
            $this->value_type,
            $this->expected_type,
            true,
            true,
            coerced_parts_match: true,
        );
    }

    final protected function getValueTypeId(): string
    {
        return $this->getTypeId($this->value_type);
    }

    /**
     * The id of $type in a message, its type variables resolved
     */
    final protected function getTypeId(Union $type): string
    {
        return TypeVariableResolver::resolveForMessage(
            $type,
            $this->statements_analyzer->getCodebase(),
        )->getId();
    }

    /**
     * The lines that name the parts of the value that do not fit the expected type, to append to the message of an
     * issue once the issue is built: it compares the types once more
     */
    final protected function explain(): MismatchExplanation
    {
        return MismatchReasonPrinter::explain(
            $this->statements_analyzer->getCodebase(),
            $this->value_type,
            $this->expected_type,
            true,
            $this->ignoresFalse(),
        );
    }

    /**
     * Whether the value may fit the expected type once each class Psalm does not know, which is reported where it is
     * named, is read as an object of any class: a value of such a class fits a type that holds an object, and only an
     * object fits such a class
     */
    public static function fitsWithUnknownClasses(Codebase $codebase, Union $value_type, Union $expected_type): bool
    {
        $known_value_types = [];
        $holds_an_unknown_class = false;

        foreach ($value_type->getAtomicTypes() as $atomic_type) {
            if (self::isOfAnUnknownClass($codebase, $atomic_type)) {
                $holds_an_unknown_class = true;
            } else {
                $known_value_types[] = $atomic_type;
            }
        }

        $expected_atomic_types = [];
        $expects_an_unknown_class = false;

        foreach ($expected_type->getAtomicTypes() as $atomic_type) {
            if (self::isOfAnUnknownClass($codebase, $atomic_type)) {
                $expects_an_unknown_class = true;
                $expected_atomic_types[] = new TObject($atomic_type->from_docblock);
            } else {
                $expected_atomic_types[] = $atomic_type;
            }
        }

        if (!$holds_an_unknown_class && !$expects_an_unknown_class) {
            return false;
        }

        $object_expected_type = new Union($expected_atomic_types);

        return (!$holds_an_unknown_class
                || UnionTypeComparator::canBeContainedBy($codebase, $object_expected_type, Type::getObject()))
            && ($known_value_types === []
                || UnionTypeComparator::isContainedBy(
                    $codebase,
                    new Union($known_value_types),
                    $object_expected_type,
                    true,
                    true,
                ));
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isOfAnUnknownClass(Codebase $codebase, Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TNamedObject
            && !$codebase->classlike_storage_provider->has(
                $codebase->classlikes->getUnAliasedName($atomic_type->value),
            );
    }

    /**
     * Keeps the lines of $explanation, which end the message of the issue, out of what identifies the issue: the key
     * that dedupes it and its CodeClimate fingerprint. The message has the value's type between $before and $after.
     *
     * @template T of CodeIssue
     * @param T $issue
     * @return T
     */
    public static function explained(
        CodeIssue $issue,
        MismatchExplanation $explanation,
        string $before,
        string $after,
    ): CodeIssue {
        if ($explanation->lines !== '') {
            $headline = substr($issue->message, 0, -strlen($explanation->lines));
            $issue->dupe_key = $headline;

            IssueBuffer::setHeadline(
                $issue,
                $headline,
                $explanation->value_type_outline === null
                    ? null
                    : $before . $explanation->value_type_outline . $after,
            );
        }

        return $issue;
    }

    /**
     * The value is wider than the expected type only by a mixed part
     */
    abstract protected function mixedCoercion(TypeComparisonResult $result): ?CodeIssue;

    /**
     * The value is wider than the expected type
     */
    abstract protected function coercion(): ?CodeIssue;

    /**
     * The value is an object that fits the expected type once cast to string
     */
    abstract protected function toStringCast(): ?CodeIssue;

    /**
     * The value does not fit the expected type
     */
    abstract protected function mismatch(TypeComparisonResult $result): ?CodeIssue;

    abstract protected function possiblyNullIssue(): ?CodeIssue;

    abstract protected function possiblyFalseIssue(): ?CodeIssue;

    protected function nullIssue(): ?CodeIssue
    {
        return $this->possiblyNullIssue();
    }

    protected function falseIssue(): ?CodeIssue
    {
        return $this->possiblyFalseIssue();
    }

    /**
     * Whether the value is checked under strict_types, where only an int fits a float
     */
    protected function isStrict(): bool
    {
        return false;
    }

    /**
     * Whether the comparison the reporter is given left out a false the value may be
     */
    protected function ignoresFalse(): bool
    {
        return true;
    }

    protected function acceptsNull(): bool
    {
        return UnionTypeComparator::allowsNull($this->expected_type)
            || $this->expectsTypeVariable()
            || $this->templateAccepts(TNull::class);
    }

    protected function acceptsFalse(): bool
    {
        return self::typeAcceptsFalse($this->expected_type)
            || $this->expectsTypeVariable()
            || $this->templateAccepts(TFalse::class);
    }

    /**
     * Whether a false value fits the type: a conditional type takes it if one of its branches does
     *
     * @psalm-pure
     */
    private static function typeAcceptsFalse(Union $type): bool
    {
        if ($type->isFalsable() || isset($type->getAtomicTypes()['bool']) || $type->hasScalar()) {
            return true;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional
                && (self::typeAcceptsFalse($atomic->if_type) || self::typeAcceptsFalse($atomic->else_type))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A null or false value against a type variable is recorded as its bound by UnionTypeComparator, and checked
     * against the variable's upper bound there
     *
     * @psalm-capabilities read-props
     */
    final protected function expectsTypeVariable(): bool
    {
        foreach ($this->expected_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTypeVariable) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the expected type is a template whose lower bound contains the value, so it takes the value whatever
     * type it stands for
     *
     * @param class-string<TNull>|class-string<TFalse> $value_class
     */
    private function templateAccepts(string $value_class): bool
    {
        if ($this->statements_analyzer->codebase->type_template_lower_bounds->isEmpty()) {
            return false;
        }

        foreach ($this->expected_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && AtomicTypeComparator::isContainedBy(
                    $this->statements_analyzer->codebase,
                    new $value_class(),
                    $atomic_type,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    final protected function add(?CodeIssue $issue): void
    {
        if ($issue) {
            IssueBuffer::maybeAdd($issue, $this->statements_analyzer->getSuppressedIssues());
        }
    }
}
