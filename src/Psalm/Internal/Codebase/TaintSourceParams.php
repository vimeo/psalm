<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;

use function array_key_first;
use function explode;
use function implode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * The actions of the classes below a class-like with `@psalm-taint-source-params` (or one Codebase::
 * addTaintSourceParams() registered), and the methods Codebase::addTaintAction() registered: the methods a framework
 * calls with the request, whose parameters are sources in their bodies.
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class TaintSourceParams
{
    private const NAME = '[A-Za-z_\x80-\xff][\w\x80-\xff]*';

    /**
     * The magic methods but `__invoke()`, which PHP, not a framework, calls
     */
    private const MAGIC_METHODS = [
        '__construct' => true,
        '__destruct' => true,
        '__call' => true,
        '__callstatic' => true,
        '__get' => true,
        '__set' => true,
        '__isset' => true,
        '__unset' => true,
        '__sleep' => true,
        '__wakeup' => true,
        '__serialize' => true,
        '__unserialize' => true,
        '__tostring' => true,
        '__set_state' => true,
        '__clone' => true,
        '__debuginfo' => true,
    ];

    /**
     * The taints and the `except` lists Codebase::addTaintSourceParams() gave to class-likes
     *
     * @var array<lowercase-string, array{int, list<lowercase-string>}>
     */
    private array $class_likes = [];

    /**
     * The taints of the actions Codebase::addTaintAction() added, by the method ids it was given
     *
     * @var array<lowercase-string, int>
     */
    private array $requested_actions = [];

    /**
     * The taints of $requested_actions by `class::method` of the class whose body is analysed and the name the method
     * has there, as the storages resolve them since the codebase was last populated: null until an action is looked up
     *
     * @var array<lowercase-string, int>|null
     */
    private ?array $actions = null;

    /**
     * The text of a tag, with its continuation lines up to a blank line: the line of the tag may have nothing more
     *
     * @psalm-pure
     */
    public static function getTagText(string $tag): string
    {
        $words = [];

        foreach (explode("\n", $tag) as $offset => $line) {
            // the `*` starting a line of the docblock, which the first line of the tag doesn't have
            $line = trim($offset === 0 ? $line : (string) preg_replace('/^\s*\*/', '', $line));

            if ($line === '') {
                if ($offset === 0) {
                    continue;
                }

                break;
            }

            $words[] = $line;
        }

        return implode(' ', $words);
    }

    /**
     * Whether $taint names a taint, or a complement of taints (`~header`, `~header|cookie`, `~(header|cookie)`) whose
     * every taint does: a name starting with a letter, a digit, `_` or `-`, not with a mark like the `*` of a docblock
     * line
     *
     * @psalm-pure
     */
    public static function isTaintName(string $taint): bool
    {
        $names = [$taint];

        if (str_starts_with($taint, '~')) {
            $names = substr($taint, 1);

            if (str_starts_with($names, '(') && str_ends_with($names, ')')) {
                $names = substr($names, 1, -1);
            }

            $names = explode('|', $names);
        }

        foreach ($names as $name) {
            if (preg_match('/^[\p{L}\p{N}_-]/u', $name) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $selector names methods in an `except` list: a method name, or its start followed by `*`
     *
     * @psalm-pure
     */
    public static function isSelector(string $selector): bool
    {
        return preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*\*?$/D', $selector) === 1;
    }

    /**
     * The lowercased selectors of a comma-separated `except` list, or null if it isn't one
     *
     * @return list<lowercase-string>|null
     * @psalm-pure
     */
    public static function parseExcept(string $list): ?array
    {
        $selectors = [];

        foreach (explode(',', $list) as $selector) {
            $selector = trim($selector);

            if (!self::isSelector($selector)) {
                return null;
            }

            $selectors[] = strtolower($selector);
        }

        return $selectors;
    }

    /**
     * See Codebase::addTaintSourceParams()
     *
     * @param list<string> $except
     * @throws InvalidArgumentException if $except holds something else than method names
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addClassLike(Codebase $codebase, string $fq_classlike_name, int $taints, array $except): bool
    {
        $selectors = [];
        foreach ($except as $selector) {
            if (!self::isSelector($selector)) {
                throw new InvalidArgumentException('"' . $selector . '" names no method');
            }

            $selectors[] = strtolower($selector);
        }

        $fq_classlike_name = ltrim($fq_classlike_name, '\\');

        if (!$codebase->classlike_storage_provider->has($fq_classlike_name)) {
            return false;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_classlike_name);
        if ($storage->is_trait || $storage->is_enum) {
            return false;
        }

        $fq_classlike_name_lc = strtolower($storage->name);
        [$registered_taints, $registered_except] = $this->class_likes[$fq_classlike_name_lc] ?? [0, []];
        $this->class_likes[$fq_classlike_name_lc] = [
            $registered_taints | $taints,
            [...$registered_except, ...$selectors],
        ];

        return true;
    }

    /**
     * See Codebase::addTaintAction()
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addAction(Codebase $codebase, string $method_id, int $taints): bool
    {
        $method_id = strtolower(ltrim($method_id, '\\'));

        if (self::resolveAction($codebase, $method_id) === null) {
            return false;
        }

        $this->requested_actions[$method_id] = ($this->requested_actions[$method_id] ?? 0) | $taints;
        $this->actions = null;

        return true;
    }

    /**
     * Forgets how the method ids Codebase::addTaintAction() was given resolve: a long-running process (the language
     * server) populates the codebase again after a change, which may move a method to another class
     *
     * @psalm-external-mutation-free
     */
    public function forgetResolvedActions(): void
    {
        $this->actions = null;
    }

    /**
     * The `class::method` of the class whose body Psalm analyses for the method $method_id and the name the method has
     * there, or null if it isn't a method that can be an action
     *
     * @return lowercase-string|null
     * @psalm-capabilities read-props
     */
    private static function resolveAction(Codebase $codebase, string $method_id): ?string
    {
        if (preg_match('/^' . self::NAME . '(?:\\\\' . self::NAME . ')*::' . self::NAME . '$/D', $method_id) !== 1) {
            return null;
        }

        $method_id = MethodIdentifier::fromMethodIdReference($method_id);

        // a trait's body is analysed only for the classes using it
        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)
            || $codebase->classlike_storage_provider->get($method_id->fq_class_name)->is_trait
            || !self::hasAncestors($codebase, $codebase->classlike_storage_provider->get($method_id->fq_class_name))
        ) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        // the class whose analysis of the body gives the sources, and the name the method has there
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        // in a long-running process, a class the method came from may be gone since: the request waits for a later
        // population
        if ($declaring_method_id === null
            || $appearing_method_id === null
            || !$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)
            || !$codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
        ) {
            return null;
        }

        $appearing_class = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name);
        $declaring_class = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);
        $method = $declaring_class->methods[$declaring_method_id->method_name] ?? null;

        // the body is analysed for the class it appears in, also when a trait of a dependency declares it, but not
        // for a class that only takes a trait method under an alias, as it declares a method of the original name
        if ($method === null
            || $method->is_static
            || $method->abstract
            || $declaring_class->is_interface
            || $appearing_class->location === null
            || !$codebase->config->isInProjectDirs($appearing_class->location->file_path)
            || strtolower(FunctionLikeAnalyzer::getBodyMethodId($codebase, $method_id)->fq_class_name)
                !== strtolower($appearing_class->name)
            || !self::isActionName($appearing_method_id->method_name)
            || ($declaring_class->is_trait
                ? $appearing_class->trait_visibility_map[$appearing_method_id->method_name] ?? $method->visibility
                : $method->visibility) !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
        ) {
            return null;
        }

        return strtolower($appearing_class->name) . '::' . $appearing_method_id->method_name;
    }

    /**
     * The taints the parameters of the method $method_name, whose body is analysed for $class_storage, are sources of
     * as those of an action Codebase::addTaintAction() added
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props|write-this-props
     */
    private function getActionTaints(Codebase $codebase, ClassLikeStorage $class_storage, string $method_name): int
    {
        if ($this->requested_actions === []) {
            return 0;
        }

        if ($this->actions === null) {
            $this->actions = [];

            foreach ($this->requested_actions as $method_id => $taints) {
                $key = self::resolveAction($codebase, $method_id);

                if ($key !== null) {
                    $this->actions[$key] = ($this->actions[$key] ?? 0) | $taints;
                }
            }
        }

        return $this->actions[strtolower($class_storage->name) . '::' . $method_name] ?? 0;
    }

    /**
     * The parameters of $method, whose body is analysed for $class_storage, with the taints they are sources of in it
     * as those of an action (see ofMethod()) added to those of their own `@psalm-taint-source`. A parameter whose
     * native type takes objects, which a framework resolves from its container or loads for a route, or that
     * `@psalm-taint-source-params none` names, gets none.
     *
     * @param list<FunctionLikeParameter> $params
     * @return list<FunctionLikeParameter>
     * @psalm-capabilities read-props|write-this-props
     */
    public function addToParams(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodStorage $method,
        array $params,
    ): array {
        $action_taints = $this->ofMethod($codebase, $class_storage, $method);

        if ($action_taints === 0) {
            return $params;
        }

        foreach ($params as $offset => $param) {
            if ($param->no_taint_source_params
                || $param->signature_type?->hasObjectType() === true
                || ($param->taint_source_types | $action_taints) === $param->taint_source_types
            ) {
                continue;
            }

            // the storage of the parameter is shared by the classes the body is analysed for
            $param = clone $param;
            $param->taint_source_types |= $action_taints;
            $params[$offset] = $param;
        }

        return $params;
    }

    /**
     * The taints the parameters of $method are sources of in its body analysed for $class_storage, by each name the
     * method has there: a method of a trait also by the names the class gives it (`use T { body as public action; }`).
     * `@psalm-taint-source-params none` on the method leaves out all of them.
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private function ofMethod(Codebase $codebase, ClassLikeStorage $class_storage, MethodStorage $method): int
    {
        if ($method->is_static
            || $method->no_taint_source_params
            || $method->defining_fqcln === null
            || !$codebase->classlike_storage_provider->has($method->defining_fqcln)
        ) {
            return 0;
        }

        $method_name = strtolower((string) $method->cased_name);
        $defining_class = $codebase->classlike_storage_provider->get($method->defining_fqcln);

        if (!$defining_class->is_trait) {
            return $this->ofBinding($codebase, $class_storage, $method_name, $method->visibility);
        }

        $defining_class_lc = strtolower($defining_class->name);
        $class_lc = strtolower($class_storage->name);
        $taints = 0;

        // the names the class has the method under: its own, and the aliases of the traits, also of the traits used by
        // the traits it uses
        foreach ($class_storage->declaring_method_ids as $name => $declaring_method_id) {
            if ($declaring_method_id->method_name === $method_name
                && strtolower($declaring_method_id->fq_class_name) === $defining_class_lc
                // not an alias a parent gives the method: its body is analysed for that parent
                && strtolower($class_storage->appearing_method_ids[$name]->fq_class_name ?? '') === $class_lc
            ) {
                $taints |= $this->ofBinding(
                    $codebase,
                    $class_storage,
                    $name,
                    self::getVisibility($codebase, $class_storage, $name, $method),
                );
            }
        }

        return $taints;
    }

    /**
     * The taints the parameters of a method named $method_name in $class_storage are sources of: a public method, or
     * `__invoke()`, gets those of each class-like $class_storage extends or implements that has
     * `@psalm-taint-source-params`, unless that class-like has a method of that name with a body or an `except` list
     * names it, and those Codebase::addTaintAction() gives it
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props|write-this-props
     */
    private function ofBinding(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name,
        int $visibility,
    ): int {
        if ($visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC || !self::isActionName($method_name)) {
            return 0;
        }

        $action_taints = $this->getActionTaints($codebase, $class_storage, $method_name);
        $taints = 0;

        foreach ([$class_storage->parent_classes, $class_storage->class_implements] as $ancestors) {
            foreach ($ancestors as $ancestor_lc => $_) {
                if (!$codebase->classlike_storage_provider->has($ancestor_lc)) {
                    continue;
                }

                $ancestor = $codebase->classlike_storage_provider->get($ancestor_lc);
                [$registered_taints, $registered_except] = $this->class_likes[$ancestor_lc] ?? [0, []];

                if ($ancestor->taint_source_params === 0 && $registered_taints === 0) {
                    continue;
                }

                if (self::excepts($ancestor->taint_source_params_except, $method_name)
                    || self::excepts($registered_except, $method_name)
                ) {
                    return $action_taints;
                }

                if (!self::declaresConcreteMethod($codebase, $ancestor, $method_name)) {
                    $taints |= $ancestor->taint_source_params | $registered_taints;
                }
            }
        }

        return $taints | $action_taints;
    }

    /**
     * Whether a method of that name may be an action: of the magic methods, only `__invoke()`
     *
     * @psalm-pure
     */
    private static function isActionName(string $method_name_lc): bool
    {
        return !isset(self::MAGIC_METHODS[$method_name_lc]);
    }

    /**
     * @param list<lowercase-string> $selectors
     * @psalm-pure
     */
    private static function excepts(array $selectors, string $method_name): bool
    {
        foreach ($selectors as $selector) {
            if (str_ends_with($selector, '*')
                ? str_starts_with($method_name, substr($selector, 0, -1))
                : $method_name === $selector
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $ancestor declares or inherits a method $method_name with a body, which the descendants inherit or
     * override: that method is the framework's, but an implementation of an abstract or interface method is an
     * action, and a private method is no method of the descendants
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function declaresConcreteMethod(
        Codebase $codebase,
        ClassLikeStorage $ancestor,
        string $method_name,
    ): bool {
        $declaring_method_id = $ancestor->declaring_method_ids[$method_name] ?? null;

        if ($declaring_method_id === null) {
            return false;
        }

        // a class-like a long-running process lost since the last change has no method
        if (!$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)) {
            return false;
        }

        $declaring_class = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);
        $method = $declaring_class->methods[$declaring_method_id->method_name] ?? null;

        return $method !== null
            && !$method->abstract
            && !$declaring_class->is_interface
            && ($declaring_class->is_trait
                ? self::getVisibility($codebase, $ancestor, $method_name, $method)
                : $method->visibility) !== ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * The visibility of the method of a trait that $class_storage has as $method_name: the one the class using the
     * trait gives it (`use T { show as public; }`), also when $class_storage inherits it from that class
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function getVisibility(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name,
        MethodStorage $method,
    ): int {
        $appearing_method_id = $class_storage->appearing_method_ids[$method_name] ?? null;
        $appearing_class = $appearing_method_id !== null
            && $codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
                ? $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)
                : $class_storage;

        return $appearing_class->trait_visibility_map[$appearing_method_id->method_name ?? $method_name]
            ?? $class_storage->trait_visibility_map[$method_name]
            ?? $method->visibility;
    }

    /**
     * Whether the class-likes $class_storage extends and the traits it and they use are known: a long-running process
     * may have lost one since the last change
     *
     * @psalm-capabilities read-props
     */
    private static function hasAncestors(Codebase $codebase, ClassLikeStorage $class_storage): bool
    {
        $traits = $class_storage->used_traits;

        foreach ($class_storage->parent_classes as $parent_lc => $_) {
            if (!$codebase->classlike_storage_provider->has($parent_lc)) {
                return false;
            }

            $traits += $codebase->classlike_storage_provider->get($parent_lc)->used_traits;
        }

        // the traits the traits use too, each once
        $checked = [];

        while ($traits !== []) {
            $used_trait_lc = array_key_first($traits);
            unset($traits[$used_trait_lc]);

            // a trait used under a `class_alias()` name, as the populator resolves it
            $trait_lc = strtolower($codebase->classlikes->getUnAliasedName($used_trait_lc));

            if (isset($checked[$trait_lc])) {
                continue;
            }

            if (!$codebase->classlike_storage_provider->has($trait_lc)) {
                return false;
            }

            $trait_storage = $codebase->classlike_storage_provider->get($trait_lc);

            // a class-like that took the name of a lost trait isn't the trait
            if (!$trait_storage->is_trait) {
                return false;
            }

            $checked[$trait_lc] = true;
            $traits += $trait_storage->used_traits;
        }

        return true;
    }
}
