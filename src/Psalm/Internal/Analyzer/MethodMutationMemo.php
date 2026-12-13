<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\KnownArraySizesCollector;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\Possibilities;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use WeakMap;

use function array_keys;
use function array_map;
use function array_pop;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strtolower;
use function substr;

/**
 * Remembers what collecting the property initialisations of an inherited method (FileAnalyzer::getMethodMutations())
 * gave, for the other classes that run it with the same input.
 *
 * Each class checks what its constructor initialises by analysing the constructors of its ancestors with `$this` of
 * its own class: the subclasses of a base class all analyse the same constructor again. What differs between two
 * such analyses, and how it is handled:
 * - the members the bodies look up by name, on any object or through `static::`, and the magic methods: the entry
 *   holds what each resolves to on the class of `$this` (getFingerprint()), with the assertions of those methods,
 *   whose `$this->` properties join the names;
 * - `$this` as a value (passed, returned, compared, `instanceof static`, `get_class()`, the result of a method
 *   returning `static`...): not remembered;
 * - the templates (a generic `$this`), pseudo members and mixins of the class of `$this`: refused, but the template
 *   arguments it gives its ancestors are part of the fingerprint;
 * - types and issues naming the class of `$this` or a class between it and the method's class: not remembered;
 * - the `$this->` variables of the caller (the input): part of the entry, but for the properties only the class of
 *   `$this` has and that nothing named reads;
 * - the calling method, a constructor of the class of `$this`, which code use graph edges start from: refused when
 *   the graph records edges;
 * - the root file, whose functions and constants the bodies see: refused when it declares any;
 * - plugins, which see `$this`: refused when there are any.
 * The issues the analysis raises are added again on reuse.
 *
 * @internal
 * @psalm-type Names = array{
 *     methods: array<string, true>,
 *     properties: array<string, true>,
 *     constants: array<string, true>,
 *     values?: array<string, true>,
 *     ...
 * }
 */
final class MethodMutationMemo
{
    private const MAX_ENTRIES_PER_KEY = 8;

    /** members PHP resolves on an object without naming them */
    private const MAGIC_METHODS = ['__get', '__set', '__isset', '__unset', '__call', '__invoke', '__tostring'];

    /**
     * @var array<string, list<array{
     *     methods: array<string, true>,
     *     properties: array<string, true>,
     *     constants: array<string, true>,
     *     fingerprint: string,
     *     input: string,
     *     vars: array<string, Union>,
     *     possibly: array<string, true>,
     *     issues: list<array{CodeIssue, array<string>, bool}>
     * }>>
     */
    private static array $entries = [];

    /**
     * @var list<array{
     *     methods: array<string, true>,
     *     properties: array<string, true>,
     *     constants: array<string, true>,
     *     values: array<string, true>,
     *     escaped: bool,
     *     issues: list<array{CodeIssue, array<string>, bool}>
     * }>
     */
    private static array $recordings = [];

    /**
     * @var ?WeakMap<
     *     PhpParser\Node\Stmt\ClassMethod,
     *     Names|null
     * >
     */
    private static ?WeakMap $names = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clear(): void
    {
        self::$entries = [];
        self::$recordings = [];
        self::$names = null;
    }

    /**
     * The key of the call, null when its analysis can't be remembered
     */
    public static function getKey(
        Codebase $codebase,
        MethodIdentifier $method_id,
        Context $this_context,
        string $root_file_path,
    ): ?string {
        $root_file_storage = $codebase->file_storage_provider->get($root_file_path);

        if ($codebase->code_use_graph->recordsEdges()
            || $codebase->language_server
            || $codebase->alter_code
            || $codebase->config->getPluginClasses()
            || $codebase->config->plugin_paths
            || $root_file_storage->declaring_function_ids
            || $root_file_storage->functions
            || $root_file_storage->declaring_constants
            || $root_file_storage->constants
            || $this_context->self === null
            || IssueBuffer::isRecording()
            || self::getThisStorage($codebase, $this_context) === null
            // the bounds of the templates the class running the method gives its ancestors are read through the
            // calling method, of the class of `$this`
            || ($codebase->classlike_storage_provider->get($this_context->self)->template_extended_params ?? []) !== []
        ) {
            return null;
        }

        $initialized_methods = $this_context->initialized_methods;
        ksort($initialized_methods);

        return strtolower((string) $method_id)
            . '|' . strtolower($this_context->self)
            . '|' . ($this_context->collect_initializations ? 'i' : '')
            . ($this_context->collect_nonprivate_initializations ? 'n' : '')
            . '|' . implode(',', array_keys($initialized_methods));
    }

    /**
     * Gives $this_context what a remembered analysis of the call did, if it had the same input and its class
     * resolves the names the analysis looked up the same way
     */
    public static function replay(Codebase $codebase, string $key, Context $this_context): bool
    {
        if (!isset(self::$entries[$key])) {
            return false;
        }

        $this_storage = self::getThisStorage($codebase, $this_context);

        if ($this_storage === null) {
            return false;
        }

        $known_properties = self::getKnownProperties($codebase, $this_context);

        foreach (self::$entries[$key] as $entry) {
            if (self::getFingerprint($codebase, $this_storage, $entry) !== $entry['fingerprint']
                || self::getInputSignature(
                    $this_context->vars_in_scope,
                    $this_context->vars_possibly_in_scope,
                    $known_properties,
                    $entry['properties'],
                ) !== $entry['input']
            ) {
                continue;
            }

            foreach ($entry['vars'] as $var_id => $type) {
                $this_context->vars_in_scope[$var_id] = $type;
            }

            foreach ($entry['possibly'] as $var_id => $_) {
                $this_context->vars_possibly_in_scope[$var_id] = true;
            }

            // the analysis would raise them again, and IssueBuffer keeps the first of equal ones
            foreach ($entry['issues'] as [$issue, $suppressed_issues, $is_fixable]) {
                IssueBuffer::accepts(clone $issue, $suppressed_issues, $is_fixable);
            }

            $recording = array_pop(self::$recordings);

            if ($recording !== null) {
                $recording['methods'] += $entry['methods'];
                $recording['properties'] += $entry['properties'];
                $recording['constants'] += $entry['constants'];
                self::$recordings[] = $recording;
            }

            return true;
        }

        return false;
    }

    public static function startRecording(): void
    {
        self::$recordings[] = [
            'methods' => [],
            'properties' => [],
            'constants' => [],
            'values' => [],
            'escaped' => false,
            'issues' => [],
        ];
    }

    public static function abandonRecording(): void
    {
        array_pop(self::$recordings);
    }

    /**
     * Ends the innermost recording, and remembers what the analysis did to $this_context if it can be reused
     *
     * @param array<string, Union> $vars_before
     * @param array<string, bool> $possibly_before
     */
    public static function endRecording(
        Codebase $codebase,
        string $key,
        Context $this_context,
        array $vars_before,
        array $possibly_before,
    ): void {
        $recording = array_pop(self::$recordings);

        if ($recording === null) {
            return;
        }

        // what the inner analyses looked up, the outer ones looked up too
        $outer = array_pop(self::$recordings);

        if ($outer !== null) {
            $outer['methods'] += $recording['methods'];
            $outer['properties'] += $recording['properties'];
            $outer['constants'] += $recording['constants'];
            $outer['values'] += $recording['values'];
            $outer['escaped'] = $outer['escaped'] || $recording['escaped'];
            $outer['issues'] = [...$outer['issues'], ...$recording['issues']];
            self::$recordings[] = $outer;
        }

        $this_storage = self::getThisStorage($codebase, $this_context);

        if ($this_storage === null
            || $this_context->self === null
            || $recording['escaped']
            || ($this_context->vars_in_scope['$this'] ?? null) !== ($vars_before['$this'] ?? null)
            || count(self::$entries[$key] ?? []) >= self::MAX_ENTRIES_PER_KEY
        ) {
            return;
        }

        // the value of a call returning `static` is an object of the class of `$this`
        foreach ($recording['values'] as $method_name => $_) {
            $declaring_method_id = $this_storage->declaring_method_ids[$method_name] ?? null;
            $return_type = $declaring_method_id === null
                ? null
                : $codebase->methods->getStorage($declaring_method_id)->return_type;

            if ($return_type !== null) {
                $static_visitor = new ContainsStaticVisitor();
                $static_visitor->traverse($return_type);

                if ($static_visitor->matches()) {
                    return;
                }
            }
        }

        // what the assertions of the methods say about `$this` reads the properties they name
        foreach ($recording['methods'] as $method_name => $_) {
            foreach (self::getAssertions($codebase, $this_storage, $method_name) as $assertion) {
                if (is_string($assertion->var_id) && str_starts_with($assertion->var_id, '$this->')) {
                    $rest = substr($assertion->var_id, 7);
                    $recording['properties'][substr($rest, 0, strcspn($rest, '-['))] = true;
                }
            }
        }

        $known_properties = self::getKnownProperties($codebase, $this_context);

        $input = self::getInputSignature($vars_before, $possibly_before, $known_properties, $recording['properties']);

        if ($input === null) {
            return;
        }

        // the classes between the one of the method and that of `$this`, which another `$this` doesn't have
        $method_class_storage = $codebase->classlike_storage_provider->get($this_context->self);
        $own_class_names = [strtolower($this_storage->name)];

        foreach ($this_storage->parent_classes as $parent_class_lc => $_) {
            if ($parent_class_lc !== strtolower($method_class_storage->name)
                && !isset($method_class_storage->parent_classes[$parent_class_lc])
            ) {
                $own_class_names[] = $parent_class_lc;
            }
        }

        // another `$this` raises the same issues, unless they name it
        foreach ($recording['issues'] as [$issue]) {
            if (self::namesAny($issue->message, $own_class_names)) {
                return;
            }
        }

        $vars = [];

        foreach ($this_context->vars_in_scope as $var_id => $type) {
            if (($vars_before[$var_id] ?? null) === $type) {
                continue;
            }

            if ($type->parent_nodes
                || !self::isInInput($var_id, $known_properties, $recording['properties'])
            ) {
                return;
            }

            if (self::namesAny($type->getId(), $own_class_names)) {
                return;
            }

            $vars[$var_id] = $type;
        }

        $possibly = [];

        foreach ($this_context->vars_possibly_in_scope as $var_id => $_) {
            if (!isset($possibly_before[$var_id])) {
                if (!self::isInInput($var_id, $known_properties, $recording['properties'])) {
                    return;
                }

                $possibly[$var_id] = true;
            }
        }

        self::$entries[$key][] = [
            'methods' => $recording['methods'],
            'properties' => $recording['properties'],
            'constants' => $recording['constants'],
            'fingerprint' => self::getFingerprint($codebase, $this_storage, $recording),
            'input' => $input,
            'vars' => $vars,
            'possibly' => $possibly,
            'issues' => $recording['issues'],
        ];
    }

    /**
     * Notes an issue the analysis of the innermost recording raises
     *
     * @param array<string> $suppressed_issues
     */
    public static function noteIssue(CodeIssue $issue, array $suppressed_issues, bool $is_fixable): void
    {
        $recording = array_pop(self::$recordings);

        if ($recording !== null) {
            $recording['issues'][] = [clone $issue, $suppressed_issues, $is_fixable];
            self::$recordings[] = $recording;
        }
    }

    public static function isRecording(): bool
    {
        return self::$recordings !== [];
    }

    /**
     * @param list<string> $class_names lowercase
     * @psalm-pure
     */
    private static function namesAny(string $text, array $class_names): bool
    {
        $text = strtolower($text);

        foreach ($class_names as $class_name) {
            if (str_contains($text, $class_name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The properties the class running the method has, which any class of `$this` has too
     *
     * @return array<string, mixed>
     * @psalm-capabilities read-props
     */
    private static function getKnownProperties(Codebase $codebase, Context $this_context): array
    {
        return $this_context->self === null
            ? []
            : $codebase->classlike_storage_provider->get($this_context->self)->appearing_property_ids;
    }

    /**
     * Whether a variable can be part of the input of the analysis: all but the properties of `$this` that only the
     * class of `$this` has and that the analysed methods don't name, which they can't read
     *
     * @param array<string, mixed> $known_properties
     * @param array<string, true> $properties
     * @psalm-pure
     */
    private static function isInInput(string $var_id, array $known_properties, array $properties): bool
    {
        if (!str_starts_with($var_id, '$this->')) {
            return true;
        }

        $rest = substr($var_id, 7);
        $length = strcspn($rest, '-[(');

        // what a call on `$this` returned, remembered under the name of the call
        if ($length === strlen($rest) ? false : $rest[$length] === '(') {
            return true;
        }

        $property_name = substr($rest, 0, $length);

        return isset($known_properties[$property_name]) || isset($properties[$property_name]);
    }

    /**
     * The state of the variables of `$this` that can be part of the input of the analysis, null when it can't be told
     *
     * @param array<string, Union> $vars
     * @param array<string, bool> $possibly
     * @param array<string, mixed> $known_properties
     * @param array<string, true> $properties
     * @psalm-pure
     */
    private static function getInputSignature(
        array $vars,
        array $possibly,
        array $known_properties,
        array $properties,
    ): ?string {
        $parts = [];

        foreach ($vars as $var_id => $type) {
            if (str_starts_with($var_id, '$this->') && self::isInInput($var_id, $known_properties, $properties)) {
                if ($type->parent_nodes) {
                    return null;
                }

                $parts[$var_id] = $var_id . '=' . self::getUnionKey($type);
            }
        }

        foreach ($possibly as $var_id => $_) {
            if (str_starts_with($var_id, '$this->') && self::isInInput($var_id, $known_properties, $properties)) {
                $parts[$var_id . '?'] = $var_id . '?';
            }
        }

        ksort($parts);

        return implode(';', $parts);
    }

    /**
     * Notes the names a method analysed for the innermost recording looks up, or that it lets `$this` escape
     */
    public static function noteAnalyzedMethod(PhpParser\Node\Stmt\ClassMethod $stmt): void
    {
        $recording = array_pop(self::$recordings);

        if ($recording === null) {
            return;
        }

        self::$names ??= new WeakMap();

        if (!self::$names->offsetExists($stmt)) {
            $names = ['methods' => [], 'properties' => [], 'constants' => [], 'values' => []];
            self::$names[$stmt] = self::collectNames($stmt->stmts ?? [], $names, self::returnsThis($stmt))
                ? $names
                : null;
        }

        $names = self::$names[$stmt];

        if ($names === null) {
            $recording['escaped'] = true;
        } else {
            $recording['methods'] += $names['methods'];
            $recording['properties'] += $names['properties'];
            $recording['constants'] += $names['constants'];
            $recording['values'] += $names['values'] ?? [];
        }

        self::$recordings[] = $recording;
    }

    /**
     * Whether `return $this;` is checked against a return type every class of `$this` has
     */
    private static function returnsThis(PhpParser\Node\Stmt\ClassMethod $stmt): bool
    {
        $return_type = $stmt->returnType instanceof PhpParser\Node\NullableType
            ? $stmt->returnType->type
            : $stmt->returnType;

        if ($return_type instanceof PhpParser\Node\Name || $return_type instanceof PhpParser\Node\Identifier) {
            return in_array($return_type->toLowerString(), ['static', 'self'], true);
        }

        $doc_comment = $stmt->getDocComment();

        return $return_type === null
            && $doc_comment !== null
            && preg_match('/@(?:psalm-|phpstan-)?return\s+(?:static|self|\$this)(?:\s|\*)/', $doc_comment->getText());
    }

    /**
     * Collects the names of the methods, properties and constants the nodes fetch or call on any object, and of the
     * constants and members they reach through `static::`, false when `$this` is used otherwise, or a name is dynamic
     *
     * @param Names $names
     * @param bool $returns_this whether the method can return `$this`
     * @param bool $discarded whether the value of the node is not used
     */
    private static function collectNames(
        mixed $node,
        array &$names,
        bool $returns_this,
        bool $discarded = false,
    ): bool {
        if (is_array($node)) {
            foreach (array_keys($node) as $offset) {
                if (!self::collectNames($node[$offset], $names, $returns_this)) {
                    return false;
                }
            }

            return true;
        }

        if (!$node instanceof PhpParser\Node) {
            return true;
        }

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            return self::collectNames($node->expr, $names, $returns_this, true);
        }

        if ($node instanceof PhpParser\Node\Expr\Variable) {
            // `$$name` can be `$this`
            return is_string($node->name) && $node->name !== 'this';
        }

        if ($node instanceof PhpParser\Node\Stmt\Return_
            && $node->expr instanceof PhpParser\Node\Expr\Variable
            && $node->expr->name === 'this'
        ) {
            return $returns_this;
        }

        if ($node instanceof PhpParser\Node\Expr\PropertyFetch
            || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $node instanceof PhpParser\Node\Expr\MethodCall
            || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            $member = $node->name;

            if (!$member instanceof PhpParser\Node\Identifier) {
                return false;
            }

            if ($node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                $names['properties'][$member->name] = true;
            } else {
                $names['methods'][strtolower($member->name)] = true;

                if (!$discarded) {
                    $names['values'][strtolower($member->name)] = true;
                }
            }

            if (!$node->var instanceof PhpParser\Node\Expr\Variable || $node->var->name !== 'this') {
                if (!self::collectNames($node->var, $names, $returns_this)) {
                    return false;
                }
            }

            return $node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || self::collectNames($node->args, $names, $returns_this);
        }

        if ($node instanceof PhpParser\Node\Expr\StaticCall
            || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch
            || $node instanceof PhpParser\Node\Expr\ClassConstFetch
        ) {
            $member = $node->name;

            if (!$member instanceof PhpParser\Node\Identifier) {
                return false;
            }

            $is_static = $node->class instanceof PhpParser\Node\Name && $node->class->toLowerString() === 'static';

            // a class it names resolves the member (`parent::__construct()`), whatever `$this` is
            if ($is_static || !$node->class instanceof PhpParser\Node\Name) {
                if ($node instanceof PhpParser\Node\Expr\StaticCall) {
                    $names['methods'][strtolower($member->name)] = true;

                    if (!$discarded) {
                        $names['values'][strtolower($member->name)] = true;
                    }
                } elseif ($node instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
                    $names['properties'][$member->name] = true;
                } elseif ($member->name === 'class') {
                    // `static::class` is the class of `$this`
                    return !$is_static && self::collectNames($node->class, $names, $returns_this);
                } else {
                    $names['constants'][$member->name] = true;
                }
            }
        }

        if (($node instanceof PhpParser\Node\Expr\New_ || $node instanceof PhpParser\Node\Expr\Instanceof_)
            && $node->class instanceof PhpParser\Node\Name
            && $node->class->toLowerString() === 'static'
        ) {
            return false;
        }

        if ($node instanceof PhpParser\Node\Expr\FuncCall
            && $node->name instanceof PhpParser\Node\Name
            && in_array(
                $node->name->getLast(),
                ['get_called_class', 'get_class', 'get_parent_class', 'get_object_vars', 'func_get_args'],
                true,
            )
        ) {
            return false;
        }

        if ($node instanceof PhpParser\Node\Expr\Include_
            || $node instanceof PhpParser\Node\Expr\Eval_
            // `$this` of an anonymous class is its own object
            || $node instanceof PhpParser\Node\Stmt\Class_
        ) {
            return false;
        }

        // a closure returns its own values
        $returns_this = $returns_this
            && !$node instanceof PhpParser\Node\Expr\Closure
            && !$node instanceof PhpParser\Node\Expr\ArrowFunction;

        foreach ($node->getSubNodeNames() as $name) {
            if (!self::collectNames($node->$name, $names, $returns_this)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The storage of the class of `$this`, null when `$this` holds more than a plain object of a class (a class with
     * templates gives a generic one), or the class has members its declarations don't tell (pseudo members, mixins)
     *
     * @psalm-capabilities read-props
     */
    private static function getThisStorage(Codebase $codebase, Context $this_context): ?ClassLikeStorage
    {
        $this_type = $this_context->vars_in_scope['$this'] ?? null;

        if ($this_type === null || !$this_type->isSingleAtomic()) {
            return null;
        }

        $this_atomic = $this_type->getSingleAtomic();

        if ($this_atomic::class !== TNamedObject::class || $this_atomic->extra_types) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($this_atomic->value);

        if ($storage->pseudo_methods
            || $storage->pseudo_static_methods
            || $storage->pseudo_property_get_types
            || $storage->pseudo_property_set_types
            || $storage->namedMixins
            || $storage->templatedMixins
        ) {
            return null;
        }

        return $storage;
    }

    /**
     * What the names resolve to on the class of `$this`
     *
     * @param Names $names
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getFingerprint(Codebase $codebase, ClassLikeStorage $storage, array $names): string
    {
        $methods = $names['methods'];
        $properties = $names['properties'];
        $constants = $names['constants'];

        foreach (self::MAGIC_METHODS as $magic_method) {
            $methods[$magic_method] = true;
        }

        ksort($methods);
        ksort($properties);
        ksort($constants);

        $fingerprint = ($storage->final ? 'f' : '')
            . ($storage->sealed_properties ? 'p' : '')
            . ($storage->sealed_methods ? 'm' : '');

        // the types of the members of templated ancestors, as the class extends them
        foreach ($storage->template_extended_params ?? [] as $extended_class => $params) {
            $fingerprint .= ';<' . $extended_class;

            foreach ($params as $template_name => $type) {
                $fingerprint .= ',' . $template_name . '=' . $type->getId();
            }
        }

        foreach ($methods as $method_name => $_) {
            $fingerprint .= ';' . $method_name . '=' . (string) ($storage->declaring_method_ids[$method_name] ?? '')
                . '/' . (string) ($storage->appearing_method_ids[$method_name] ?? '');

            // the assertions a class inherits from its interfaces too
            foreach (self::getAssertions($codebase, $storage, $method_name) as $assertion) {
                $fingerprint .= ',' . $assertion->var_id . ':' . implode('|', array_map(
                    static fn(Assertion $rule): string => (string) $rule,
                    $assertion->rule,
                ));
            }
        }

        foreach ($properties as $property_name => $_) {
            $fingerprint .= ';$' . $property_name . '=' . ($storage->declaring_property_ids[$property_name] ?? '')
                . '/' . ($storage->appearing_property_ids[$property_name] ?? '');
        }

        // an inherited constant has the declaration and the type of the one of the ancestor
        foreach ($constants as $constant_name => $_) {
            $constant = $storage->constants[$constant_name] ?? null;
            $fingerprint .= ';::' . $constant_name . '=' . ($constant === null
                ? ''
                : ($constant->location->file_path ?? '') . ':' . ($constant->location->raw_file_start ?? '')
                    . ':' . ($constant->type?->getId() ?? '') . ':' . ($constant->inferred_type?->getId() ?? ''));
        }

        return $fingerprint;
    }

    /**
     * The assertions a call of the method on an object of the class makes, its own and those it inherits
     *
     * @return list<Possibilities>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getAssertions(Codebase $codebase, ClassLikeStorage $storage, string $method_name): array
    {
        $declaring_method_id = $storage->declaring_method_ids[$method_name] ?? null;

        if ($declaring_method_id === null) {
            return [];
        }

        $method_storage = $codebase->methods->getStorage($declaring_method_id);
        $assertions_resolver = new AssertionsFromInheritanceResolver($codebase);

        return [
            ...$assertions_resolver->resolve($method_storage, $storage),
            ...$assertions_resolver->resolveIfTrue($method_storage, $storage),
            ...$assertions_resolver->resolveIfFalse($method_storage, $storage),
        ];
    }

    /**
     * A key telling apart the unions an analysis can tell apart
     *
     * @psalm-pure
     */
    private static function getUnionKey(Union $type): string
    {
        $key = $type->getId();

        foreach ($type->getAtomicTypes() as $atomic) {
            $key .= $atomic->from_docblock ? 'd' : '-';
        }

        $sizes_collector = new KnownArraySizesCollector();
        $sizes_collector->traverse($type);

        foreach ($sizes_collector->getSizes() as [$count, $min_count]) {
            $key .= '#' . ($count ?? '') . ',' . ($min_count ?? '');
        }

        return $key . '|' . ($type->from_docblock ? 'd' : '')
            . ($type->from_calculation ? 'c' : '')
            . ($type->from_property ? 'p' : '')
            . ($type->from_static_property ? 's' : '')
            . ($type->from_global_state ? 'g' : '')
            . ($type->possibly_filled_by_include ? 'f' : '')
            . ($type->possibly_missing_offset ? 'o' : '')
            . ($type->initialized ? 'i' : '') . '(' . ($type->initialized_class ?? '') . ')'
            . ($type->failed_reconciliation ? 'r' : '')
            . ($type->ignore_nullable_issues ? 'n' : '')
            . ($type->ignore_falsable_issues ? 'a' : '')
            . ($type->ignore_isset ? 'e' : '')
            . ($type->possibly_undefined ? 'u' : '')
            . ($type->possibly_undefined_from_try ? 't' : '')
            . ($type->explicit_never ? 'v' : '')
            . ($type->had_template ? 'h' : '')
            . ($type->from_template_default ? 'l' : '')
            . ($type->by_ref ? 'b' : '')
            . ($type->reference_free ? 'z' : '')
            . ($type->closure_state ? 'q' : '')
            . ($type->allow_mutations ? 'm' : '')
            . ($type->has_mutations ? 'x' : '')
            . ($type->propagate_parent_nodes ? 'y' : '')
            . ($type->different ? 'k' : '')
            . ($type->int_mask_bits ?? '');
    }
}
