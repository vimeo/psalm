<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\LiteralStringHasher;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;

use function count;
use function implode;
use function str_contains;
use function strtolower;

/**
 * @psalm-immutable
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
trait CallableTrait
{
    /**
     * @var list<FunctionLikeParameter>|null
     */
    public ?array $params = [];

    public ?Union $return_type = null;

    /**
     * The purity of the callable: a capability set ({@see TCapabilities}), or a purity template
     * parameter ({@see TTemplateParam} bound by `@psalm-purity-template`) that is resolved from
     * the closure actually passed at each call site.
     */
    public Union $purity;

    /**
     * The templates the callable declares, as `T` in `Closure<T>(T): T`, which each call infers anew: see
     * {@see \Psalm\Internal\Type\CallableTemplates} for how the signature refers to them
     *
     * @var non-empty-list<CallableTemplateParam>|null
     */
    public ?array $templates = null;

    /**
     * @param non-empty-list<CallableTemplateParam>|null $templates
     * @return static
     */
    public function setTemplates(?array $templates): self
    {
        if ($this->templates === $templates) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->templates = $templates;
        return $cloned;
    }

    /**
     * @param list<FunctionLikeParameter>|null $params
     * @return static
     */
    public function replace(?array $params, ?Union $return_type): self
    {
        if ($this->params === $params && $this->return_type === $return_type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->params = $params;
        $cloned->return_type = $return_type;
        return $cloned;
    }
    /**
     * @param CapabilitySet|Union $purity
     * @return static
     */
    public function setPurity(int|Union $purity): self
    {
        $purity = self::purityFrom($purity);
        if ($this->purity === $purity || $this->purity->getId() === $purity->getId()) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->purity = $purity;
        return $cloned;
    }

    /**
     * The capabilities this callable needs from its caller. An unresolved purity template
     * counts as its upper bound (any capability): use {@see CallPurityResolver} where the
     * enclosing function-like's own purity templates must be taken into account.
     *
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    public function getCapabilities(): int
    {
        return Capabilities::fromType($this->purity);
    }

    /**
     * Whether the purity is fixed (no purity template involved).
     *
     * @psalm-mutation-free
     */
    public function hasFixedPurity(): bool
    {
        foreach ($this->purity->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TCapabilities) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param CapabilitySet|Union $purity
     * @psalm-pure
     */
    public static function purityFrom(int|Union $purity): Union
    {
        if ($purity instanceof Union) {
            return $purity;
        }

        return new Union([new TCapabilities($purity)]);
    }

    /**
     * The callable keyword with its `[...]` purity suffix (`Closure[pure]`, `callable[impure]`).
     * The `pure-`/`impure-` prefixes are only parsed.
     *
     * @param ?string $purity the purity as it should be printed, if not by its id
     * @psalm-mutation-free
     */
    private function getPurityString(?string $purity = null, ?string $name = null): string
    {
        return ($name ?? $this->value) . '[' . ($purity ?? $this->purity->getId()) . ']';
    }

    /**
     * The keyword, or for a closure the name of its class as written in the namespace
     *
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    private function getNamespacedName(?string $namespace, array $aliased_classes, ?string $this_class): string
    {
        return $this instanceof TNamedObject
            ? Type::getStringFromFQCLN($this->value, $namespace, $aliased_classes, $this_class)
            : $this->value;
    }

    /**
     * A by-reference parameter prints as `int &$_` (`int &...$_` for a variadic one) so that it parses back.
     * A variadic parameter is optional already and `int...=` doesn't parse, so it gets no `=`.
     *
     * @psalm-capabilities read-props
     */
    private static function formatParam(FunctionLikeParameter $param, string $type_string): string
    {
        if ($param->is_variadic) {
            return $type_string . ($param->by_ref ? ' &...$_' : '...');
        }

        return $type_string . ($param->by_ref ? ' &$_' : '') . ($param->is_optional ? '=' : '');
    }

    /**
     * @psalm-mutation-free
     */
    private function formatReturnType(string $type_string): string
    {
        if ($this->return_type === null) {
            return '';
        }

        $recursive_parts = $this->return_type->getRecursiveParts();
        $return_type_multiple = $recursive_parts !== null
            ? count($recursive_parts) > 1
            : count($this->return_type->getAtomicTypes()) > 1 || $this->return_type->hasDisjointShapes();

        return ':' . ($return_type_multiple
            || (str_contains($type_string, '&') && TypeTokenizer::hasTopLevelOperator($type_string, '&'))
                ? '(' . $type_string . ')'
                : $type_string);
    }

    public function getParamString(): string
    {
        if ($this->params === null) {
            return '';
        }

        $params_array = [];

        foreach ($this->params as $param) {
            $params_array[] = self::formatParam($param, $param->type ? $param->type->getId() : 'mixed');
        }

        return '(' . implode(', ', $params_array) . ')';
    }

    public function getReturnTypeString(): string
    {
        return $this->formatReturnType($this->return_type ? $this->return_type->getId() : '');
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return $this->getSignatureKey();
    }

    /**
     * Ids abbreviate long literal strings. When the key has one, it is built with each literal string replaced by its
     * hash, so that callables differing by such a literal get different keys.
     *
     * @internal
     * @param ?string $keyword the keyword with its purity suffix, if not the one of the callable
     */
    public function getSignatureKey(?string $keyword = null): string
    {
        $keyword ??= $this->getPurityString();

        $key = $keyword . $this->getTemplatesId() . $this->getParamString() . $this->getReturnTypeString();

        if (!str_contains($key, "...'") && !str_contains($key, '..."')) {
            return $key;
        }

        $callable = $this;
        /** @psalm-suppress ImpureMethodCall LiteralStringHasher will always clone */
        (new LiteralStringHasher())->traverse($callable);

        // a short literal may be the hash of a long one: keys built from ids never contain `...'`, so the suffix
        // keeps them apart
        return $keyword . $callable->getTemplatesId() . $callable->getParamString()
            . $callable->getReturnTypeString() . "{'...'}";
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
        if ($use_phpdoc_format) {
            return $this->getNamespacedName($namespace, $aliased_classes, $this_class);
        }

        return $this->toNamespacedSignature($namespace, $aliased_classes, $this_class, true);
    }

    /**
     * The templates, parameters and return type, after the keyword and its purity if $with_keyword
     *
     * @internal
     * @param  array<lowercase-string, string> $aliased_classes
     */
    public function toNamespacedSignature(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $with_keyword = false,
    ): string {
        $keyword = $this->getNamespacedName($namespace, $aliased_classes, $this_class);
        $header = '';

        if ($this->templates !== null) {
            $declarations = [];

            // a class of the name of a template is written in full
            foreach ($this->templates as $template) {
                $name = strtolower($template->name);

                foreach ($aliased_classes as $fq_class_name => $alias) {
                    if (strtolower($alias) === $name) {
                        unset($aliased_classes[$fq_class_name]);
                    }
                }

                $aliased_classes[$name] = '\\' . $template->name;
            }

            foreach ($this->templates as $template) {
                $declarations[] = $template->name
                    . ($template->as->isMixed()
                        ? ''
                        : ' of ' . $template->as->toNamespacedString($namespace, $aliased_classes, $this_class, false))
                    . ($template->default
                        ? ' = '
                            . $template->default->toNamespacedString($namespace, $aliased_classes, $this_class, false)
                        : '');
            }

            $header = '<' . implode(', ', $declarations) . '>';
        }

        $prefix = $with_keyword
            ? $this->getPurityString(
                $this->purity->toNamespacedString($namespace, $aliased_classes, $this_class, false),
                $keyword,
            ) . $header
            : $header;

        $param_string = '';

        if ($this->params !== null) {
            $params_array = [];

            foreach ($this->params as $param) {
                $params_array[] = self::formatParam(
                    $param,
                    $param->type
                        ? $param->type->toNamespacedString($namespace, $aliased_classes, $this_class, false)
                        : 'mixed',
                );
            }

            $param_string = '(' . implode(', ', $params_array) . ')';
        }

        return $prefix . $param_string . $this->formatReturnType(
            $this->return_type
                ? $this->return_type->toNamespacedString($namespace, $aliased_classes, $this_class, false)
                : '',
        );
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
        if ($this instanceof TNamedObject) {
            return parent::toNamespacedString($namespace, $aliased_classes, $this_class, true);
        }

        return $this->value;
    }

    /**
     * The templates the callable declares, as written after its purity: `<T of int = 5, U>`
     */
    public function getTemplatesId(bool $exact = true): string
    {
        if ($this->templates === null) {
            return '';
        }

        $declarations = [];

        foreach ($this->templates as $template) {
            $declarations[] = $template->name
                . ($template->as->isMixed() ? '' : ' of ' . $template->as->getId($exact))
                . ($template->default ? ' = ' . $template->default->getId($exact) : '');
        }

        return '<' . implode(', ', $declarations) . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->getSignatureId($exact);
    }

    /**
     * The id of the keyword with its purity, the templates, parameters and return type
     */
    protected function getSignatureId(bool $exact = true): string
    {
        return $this->getPurityString() . $this->getTemplatesId($exact) . $this->getParamString()
            . $this->formatReturnType($this->return_type ? $this->return_type->getId($exact) : '');
    }

    /**
     * @return array{list<FunctionLikeParameter>|null, Union|null, Union}|null
     */
    protected function replaceCallableTemplateTypesWithStandins(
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
    ): ?array {
        $replaced = false;
        $params = $this->params;
        if ($params !== null && $params !== []) {
            foreach ($params as $offset => $param) {
                if (!$param->type) {
                    continue;
                }

                $input_param_type = null;

                if (($input_type instanceof TClosure || $input_type instanceof TCallable)
                    && isset($input_type->params[$offset])
                ) {
                    $input_param_type = $input_type->params[$offset]->type;
                }

                $new_param = $param->setType(TemplateStandinTypeReplacer::replace(
                    $param->type,
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_param_type,
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    $replace,
                    !$add_lower_bound,
                    null,
                    $depth,
                ));
                $replaced = $replaced || $new_param !== $param;
                $params[$offset] = $new_param;
            }
        }

        $return_type = $this->return_type;
        if ($return_type) {
            $return_type = TemplateStandinTypeReplacer::replace(
                $return_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type instanceof TCallable || $input_type instanceof TClosure
                    ? $input_type->return_type
                    : null,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
            );
            $replaced = $replaced || $this->return_type !== $return_type;
        }

        // the purity of the passed closure binds the purity template, if any
        $purity = TemplateStandinTypeReplacer::replace(
            $this->purity,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type instanceof TCallable || $input_type instanceof TClosure
                ? $input_type->purity
                : null,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
        );
        $replaced = $replaced || $this->purity !== $purity;

        if ($replaced) {
            return [$params, $return_type, $purity];
        }
        return null;
    }


    /**
     * @return array{list<FunctionLikeParameter>|null, Union|null, Union}|null
     */
    protected function replaceCallableTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): ?array {
        $replaced = false;

        $params = $this->params;
        if ($params !== null && $params !== []) {
            // what a callable takes is on the other side of what it is read from: a write, `never` for a `*`
            $param_template_result = $template_result->flipStarPosition();

            foreach ($params as $k => $param) {
                if ($param->type) {
                    $new_param = $param->setType(TemplateInferredTypeReplacer::replace(
                        $param->type,
                        $param_template_result,
                        $codebase,
                    ));
                    $replaced = $replaced || $new_param !== $param;
                    $params[$k] = $new_param;
                }
            }
        }

        $return_type = $this->return_type;
        if ($return_type) {
            $return_type = TemplateInferredTypeReplacer::replace(
                $return_type,
                $template_result,
                $codebase,
            );
            $replaced = $replaced || $return_type !== $this->return_type;
        }

        $purity = TemplateInferredTypeReplacer::replace(
            $this->purity,
            $template_result,
            $codebase,
        );
        $replaced = $replaced || $purity !== $this->purity;

        if ($replaced) {
            return [$params, $return_type, $purity];
        }
        return null;
    }

    /**
     * @return list<'params'|'return_type'|'purity'|'templates'>
     * @psalm-pure
     */
    protected function getCallableChildNodeKeys(): array
    {
        return ['params', 'return_type', 'purity', 'templates'];
    }
}
