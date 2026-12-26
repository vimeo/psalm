<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;

/**
 * Represents a closure where we know the return type and params
 *
 * @psalm-immutable
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class TClosure extends TNamedObject
{
    use CallableTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public function isCallableType(): bool
    {
        return true;
    }
    
    /**
     * @param list<FunctionLikeParameter> $params
     * @param array<string, bool> $byref_uses
     * @param CapabilitySet|Union $purity A capability set or a purity type (see {@see CallableTrait::$purity})
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     * @param ?non-empty-lowercase-string $callable_id The id of the underlying function/method, when
     *                                        known (e.g. for a first-class callable `foo(...)`). It doesn't
     *                                        change how the type reads, but it keeps closures made from
     *                                        different functions apart. It is used to re-dispatch taint
     *                                        sinks/sources on invocation, and to infer the templates of a
     *                                        generic function or method there.
     * @param array<string, non-empty-list<string>> $byref_use_scopes For a name of $byref_uses, the scopes whose
     *                                  variable it is (see
     *                                  {@see \Psalm\Internal\Analyzer\ClosureAnalyzer::getByRefUseScopes()}); a
     *                                  name without scopes is taken to be a variable of any scope
     * @param array<string, Union> $byref_use_types For a name of $byref_uses, what the closure may leave in the
     *                                  variable when it returns
     * @param array<string, Union> $byref_use_creation_types For a name of $byref_uses, the type of the variable once
     *                                  the closure is created
     * @param non-empty-list<CallableTemplateParam>|null $templates see {@see CallableTrait::$templates}
     * @param ?Union $body_return_type The narrower type the body returns from the variables of
     *                                  $byref_use_creation_types, when $return_type is the declared one: a call of the
     *                                  closure returns it only while they still hold what they did
     */
    public function __construct(
        ?array $params = null,
        ?Union $return_type = null,
        int|Union $purity = Capabilities::ALL,
        public array $byref_uses = [],
        array $extra_types = [],
        bool $from_docblock = false,
        public ?string $callable_id = null,
        public array $byref_use_scopes = [],
        public array $byref_use_types = [],
        public array $byref_use_creation_types = [],
        ?array $templates = null,
        public ?Union $body_return_type = null,
    ) {
        $this->params = $params;
        $this->return_type = $return_type;
        $this->purity = self::purityFrom($purity);
        $this->templates = $templates;
        parent::__construct(
            'Closure',
            false,
            false,
            $extra_types,
            $from_docblock,
        );
    }

    /**
     * Closures made from different functions or methods are kept apart, though their types read the same
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        $key = $this->getSignatureKey();

        if ($this->callable_id !== null) {
            $key .= '#' . $this->callable_id;
        }

        // parenthesised so that the intersection doesn't read as part of the return type
        return $include_extra && $this->extra_types
            ? '(' . $key . ')&' . $this->getIntersectionTypesKey()
            : $key;
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->params !== null && $this->extra_types
            ? '(' . $this->getSignatureId($exact) . ')' . $this->getIntersectionTypesId($exact)
            : $this->getSignatureId($exact) . $this->getIntersectionTypesId($exact);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        $type_string = $use_phpdoc_format
            ? $this->getNamespacedName($namespace, $aliased_classes, $this_class)
            : $this->toNamespacedSignature($namespace, $aliased_classes, $this_class, true);
        $intersection_types = $this->getNamespacedIntersectionTypes(
            $namespace,
            $aliased_classes,
            $this_class,
            $use_phpdoc_format,
        );

        // the PHPDoc format has no signatures
        return !$use_phpdoc_format && $this->params !== null && $intersection_types
            ? '(' . $type_string . ')' . $intersection_types
            : $type_string . $intersection_types;
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type instanceof self
            && $this->callable_id === $other_type->callable_id
            && parent::equals($other_type, $ensure_source_equality);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): string {
        return $this->addNativeIntersectionTypes(
            Type::getStringFromFQCLN($this->value, $namespace, $aliased_classes, $this_class, true),
            $namespace,
            $aliased_classes,
            $this_class,
            $analysis_php_version_id,
        );
    }

    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        // it can, if it's just 'Closure'
        return $this->params === null
            && $this->return_type === null
            && $this->hasFixedPurity()
            && $this->getCapabilities() === Capabilities::ALL
            && $this->canExpressIntersectionTypesInPhp($analysis_php_version_id);
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        $replaced = $this->replaceCallableTemplateTypesWithArgTypes($template_result, $codebase);
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes($template_result, $codebase);
        if (!$replaced && $intersection === null) {
            return $this;
        }
        return new static(
            $replaced[0] ?? $this->params,
            $replaced[1] ?? $this->return_type,
            $replaced[2] ?? $this->purity,
            $this->byref_uses,
            $intersection ?? $this->extra_types,
            $this->from_docblock,
            $this->callable_id,
            $this->byref_use_scopes,
            $this->byref_use_types,
            $this->byref_use_creation_types,
            $this->templates,
            $this->body_return_type,
        );
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithStandins(
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Atomic $input_type = null,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $add_lower_bound = false,
        int $depth = 0,
    ): self {
        $replaced = $this->replaceCallableTemplateTypesWithStandins(
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
        );
        $intersection = $this->replaceIntersectionTemplateTypesWithStandins(
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
        );
        if (!$replaced && !$intersection) {
            return $this;
        }
        return new static(
            $replaced[0] ?? $this->params,
            $replaced[1] ?? $this->return_type,
            $replaced[2] ?? $this->purity,
            $this->byref_uses,
            $intersection ?? $this->extra_types,
            $this->from_docblock,
            $this->callable_id,
            $this->byref_use_scopes,
            $this->byref_use_types,
            $this->byref_use_creation_types,
            $this->templates,
            $this->body_return_type,
        );
    }

    #[Override]
    protected function getChildNodeKeys(): array
    {
        return [...parent::getChildNodeKeys(), ...$this->getCallableChildNodeKeys()];
    }
}
