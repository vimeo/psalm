<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Trait_;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\SimpleNameResolver;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use ReflectionProperty;

use function array_intersect_key;
use function array_keys;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function min;
use function spl_object_id;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * Records, while a class is scanned, how the strings some of its members hold start, for the names of the keyed stores
 * (see TaintStore), which are often built by them: what a method ending in a return returns by all its returns
 * (`return "lock_$id";`), what a private or readonly property gets from its default and its constructor only
 * (`private string $key = self::KEY;`), what the private methods of the class are called with in it, and what the
 * class gives the constructors of the classes it creates. They are kept in the storage of the class, as the scan may
 * run in other processes than the analysis.
 *
 * A start is a list of parts: `L` and a literal, `C` and a class constant (`Class::NAME`), `R` and a property of
 * `$this`, `N` and the offset of an argument of the constructor, `F` and a method called on `$this`, `self` or
 * `static`, then `M` where something the scan doesn't know follows. That of a named argument begins with `A` and its
 * name. The magic constants the scan knows the value of in a method (see getMagicConstants()) are literals.
 *
 * @internal
 */
final class StringStartScanner
{
    /** Between the parts of a start, and between the starts of a property */
    private const PART_SEPARATOR = "\0";
    private const START_SEPARATOR = "\1";

    /** Between the starts of the arguments of a call */
    private const ARGUMENT_SEPARATOR = "\2";

    /** What the scan doesn't know */
    private const MORE = 'M';

    /** Before the name of a named argument, the first part of its start */
    private const NAME = 'A';

    /** A `new` whose arguments the scan can't tell the parameters of */
    private const UNKNOWN_CALL = '?';

    /**
     * The properties and constructor arguments being resolved, whose starts can depend on each other: one met again
     * is not known
     *
     * @var array<string, true>
     */
    private static array $resolving = [];

    /**
     * The values of the magic constants of the class being scanned that the scan knows, by the spl_object_id() of
     * their nodes
     *
     * @var array<int, string>
     */
    private static array $magic_constants = [];

    public static function scan(ClassLike $class, ClassLikeStorage $storage, Aliases $aliases): void
    {
        $nodes = StringStartVisitor::collect($class->stmts, $class->getMethods());
        self::$magic_constants = self::getMagicConstants($class, $nodes, $storage->name, $aliases);
        try {
            self::scanClass($class, $nodes, $storage, $aliases);
        } finally {
            self::$magic_constants = [];
        }
    }

    private static function scanClass(
        ClassLike $class,
        StringStartVisitor $nodes,
        ClassLikeStorage $storage,
        Aliases $aliases,
    ): void {
        $self = $storage->name;
        $encoded = self::getCallArguments($aliases, $self, $class, $nodes);
        $properties = self::getKnownProperties($class);
        $starts = [];

        foreach ($class->getMethods() as $method) {
            $body = $nodes->getBody($method);
            $return_start = self::getReturnStart($aliases, $self, $method, $body);
            if ($return_start !== null) {
                $encoded['m:' . $method->name->toLowerString()] = $return_start;
            }

            $is_constructor = $method->name->toLowerString() === '__construct';
            foreach ($body->assigns as $assign) {
                $property = self::getOwnPropertyName($assign->var);
                if ($property === null) {
                    continue;
                }

                if ($is_constructor) {
                    $starts[$property][] = self::getStart($aliases, $self, $assign->expr);
                } else {
                    // set again later: it may hold anything
                    unset($properties[$property]);
                }
            }

            if (!$is_constructor) {
                continue;
            }

            foreach ($method->params as $offset => $param) {
                $encoded['d:' . $offset] = implode(
                    self::PART_SEPARATOR,
                    $param->default === null ? [self::MORE] : self::getStart($aliases, $self, $param->default),
                );

                if ($param->isPromoted() && $param->var instanceof Variable && is_string($param->var->name)) {
                    // what the constructor is called with, or the default
                    $starts[$param->var->name][] = ['N' . $offset];
                }
            }
        }

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                // a property without type nor default starts null; a typed one without default is set by the
                // constructor
                if ($item->default !== null) {
                    $starts[$item->name->toString()][] = self::getStart($aliases, $self, $item->default);
                } elseif ($property->type === null) {
                    $starts[$item->name->toString()][] = [self::MORE];
                }
            }
        }

        foreach ($starts as $property => $property_starts) {
            if (!isset($properties[$property])) {
                continue;
            }

            $encoded_starts = [];
            foreach ($property_starts as $start) {
                $encoded_starts[] = implode(self::PART_SEPARATOR, $start);
            }

            $encoded['p:' . $property] = implode(self::START_SEPARATOR, $encoded_starts);
        }

        // a start of nothing known is the same as none recorded: the storages of every class keep these
        foreach ($encoded as $key => $value) {
            if (strpos($key, 'new:') !== 0 && in_array(self::MORE, explode(self::START_SEPARATOR, $value), true)) {
                unset($encoded[$key]);
            }
        }

        $storage->string_starts = $encoded;
    }

    /**
     * Records how what the function returns starts, as for the methods of a class
     */
    public static function scanFunction(Function_ $function, FunctionStorage $storage, Aliases $aliases): void
    {
        $stmts = $function->stmts;
        $last_stmt = $stmts === [] ? null : $stmts[count($stmts) - 1];

        // the nodes of the body are only needed for a function that ends in a return
        $return_start = $last_stmt instanceof Return_ && $last_stmt->expr !== null
            ? self::getReturnStart(
                $aliases,
                '',
                $function,
                StringStartVisitor::collect($stmts, [$function])->getBody($function),
            )
            : null;

        // a start of nothing known is the same as none recorded
        $storage->return_string_start = $return_start === null
            || in_array(self::MORE, explode(self::START_SEPARATOR, $return_start), true)
            ? null
            : $return_start;
    }

    /**
     * Records what a call written outside classes gives the constructor it runs, as for those of a class
     */
    public static function scanCall(CallLike $call, FileStorage $storage, Aliases $aliases): void
    {
        $target = self::getConstructedClass($aliases, '', null, $call);
        if ($target === null) {
            return;
        }

        $key = 'new:' . $target;
        $arguments = self::getNewArguments($aliases, '', $call);
        $storage->string_starts[$key] = isset($storage->string_starts[$key])
            ? $storage->string_starts[$key] . self::START_SEPARATOR . $arguments
            : $arguments;
    }

    /**
     * The start of what the method returns (of the items of the list it returns), null if the scan didn't record it
     */
    public static function getMethodStart(Codebase $codebase, string $class, string $method): ?string
    {
        $storage = self::getStorage($codebase, $class);
        $encoded = $storage->string_starts['m:' . strtolower($method)] ?? null;
        if ($storage === null || $encoded === null) {
            return null;
        }

        $resolving_id = $storage->name . '::' . strtolower($method) . '()';
        if (isset(self::$resolving[$resolving_id])) {
            return '';
        }

        self::$resolving[$resolving_id] = true;
        try {
            return self::getCommonStartOf($codebase, explode(self::START_SEPARATOR, $encoded), $storage->name);
        } finally {
            unset(self::$resolving[$resolving_id]);
        }
    }

    /**
     * The start of what the function returns (of the items of the list it returns), null if the scan didn't record it
     */
    public static function getFunctionStart(Codebase $codebase, FunctionStorage $storage): ?string
    {
        return $storage->return_string_start === null
            ? null
            : self::getCommonStartOf($codebase, explode(self::START_SEPARATOR, $storage->return_string_start), '');
    }

    /**
     * What all the arguments the parameter of the method can be given start with, null if the scan didn't record them:
     * those of the private methods, called in their class, and of the constructors, called by `new`
     */
    public static function getParameterStart(Codebase $codebase, string $class, string $method, int $offset): ?string
    {
        if (strtolower($method) === '__construct') {
            return self::getConstructorArgumentStart($codebase, $class, $offset);
        }

        $storage = self::getStorage($codebase, $class);
        $encoded = $storage->string_starts['a:' . strtolower($method) . ':' . $offset] ?? null;

        return $storage === null || $encoded === null
            ? null
            : self::getCommonStartOf($codebase, explode(self::START_SEPARATOR, $encoded), $storage->name);
    }

    /**
     * What all the values the property can hold start with, null if the scan didn't record it
     */
    public static function getPropertyStart(Codebase $codebase, string $class, string $property): ?string
    {
        $storage = self::getStorage($codebase, $class);
        $encoded = $storage->string_starts['p:' . $property] ?? null;
        if ($storage === null || $encoded === null) {
            return null;
        }

        $resolving_id = $storage->name . '::$' . $property;
        if (isset(self::$resolving[$resolving_id])) {
            return '';
        }

        self::$resolving[$resolving_id] = true;
        try {
            return self::getCommonStartOf($codebase, explode(self::START_SEPARATOR, $encoded), $storage->name);
        } finally {
            unset(self::$resolving[$resolving_id]);
        }
    }

    /**
     * @psalm-pure
     */
    public static function getCommonStart(string $first, string $second): string
    {
        $length = 0;
        $max_length = min(strlen($first), strlen($second));
        while ($length < $max_length && $first[$length] === $second[$length]) {
            $length++;
        }

        return substr($first, 0, $length);
    }

    /**
     * What the arguments the constructor of the class is given in the code scanned start with, null if nothing calls it
     */
    private static function getConstructorArgumentStart(Codebase $codebase, string $class, int $offset): ?string
    {
        $storage = self::getStorage($codebase, $class);
        if ($storage === null) {
            return null;
        }

        $resolving_id = $storage->name . '::__construct#' . $offset;
        if (isset(self::$resolving[$resolving_id])) {
            return '';
        }

        self::$resolving[$resolving_id] = true;
        try {
            $default = $storage->string_starts['d:' . $offset] ?? '';
            $param = $storage->methods['__construct']->params[$offset] ?? null;
            $common = null;
            foreach (self::getNews($codebase, $storage->name) as [$self, $call]) {
                if ($call === self::UNKNOWN_CALL) {
                    return '';
                }

                // an argument is resolved in the class giving it, the default in the class created
                $argument = self::getNewArgument($call, $offset, $param?->name);
                $start = $argument !== null
                    ? self::resolve($codebase, $self, $argument)
                    : self::resolve($codebase, $storage->name, $default);
                $common = $common === null ? $start : self::getCommonStart($common, $start);
            }

            return $common;
        } finally {
            unset(self::$resolving[$resolving_id]);
        }
    }

    /**
     * The start of the argument a `new` gives to the parameter (see getNewArguments()), null when it gets its default
     *
     * @psalm-pure
     */
    private static function getNewArgument(string $call, int $offset, ?string $param_name): ?string
    {
        foreach ($call === '' ? [] : explode(self::ARGUMENT_SEPARATOR, $call) as $index => $argument) {
            if (!str_starts_with($argument, self::NAME)) {
                if ($index === $offset) {
                    return $argument;
                }

                continue;
            }

            [$name, $start] = explode(self::PART_SEPARATOR, $argument, 2) + [1 => self::MORE];
            if ($name === self::NAME . $param_name) {
                return $start;
            }
        }

        return null;
    }

    /**
     * The calls of the constructor the class declares or inherits in the code scanned: the class making each (none
     * outside classes), and the starts of its arguments (see getNewArguments())
     *
     * @return list<array{string, string}>
     */
    private static function getNews(Codebase $codebase, string $class): array
    {
        if ($codebase->constructor_argument_starts === null) {
            $news = [];
            $classes = ClassLikeStorageProvider::getAll();
            foreach ([...array_values($classes), ...array_values(FileStorageProvider::getAll())] as $storage) {
                foreach ($storage->string_starts as $key => $calls) {
                    if (strpos($key, 'new:') !== 0) {
                        continue;
                    }

                    $targets = [];
                    $created = self::getConstructedClasses($codebase, $classes, $storage, substr($key, 4));
                    foreach ($created as $target) {
                        $constructor = $classes[$target]->declaring_method_ids['__construct'] ?? null;
                        $targets[$target] = true;
                        $targets[strtolower($constructor->fq_class_name ?? $target)] = true;
                    }

                    $self = $storage instanceof ClassLikeStorage ? $storage->name : '';
                    foreach (explode(self::START_SEPARATOR, $calls) as $call) {
                        foreach ($targets as $target => $_) {
                            $news[$target][] = [$self, $call];
                        }
                    }
                }
            }

            $codebase->constructor_argument_starts = $news;
        }

        return $codebase->constructor_argument_starts[strtolower($class)] ?? [];
    }

    /**
     * The classes (lowercase) named by what getConstructedClass() returned for a call written in the class or file:
     * `self` and `parent` in a trait are those of each class using it
     *
     * @param array<string, ClassLikeStorage> $all_classes
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getConstructedClasses(
        Codebase $codebase,
        array $all_classes,
        ClassLikeStorage|FileStorage $storage,
        string $name,
    ): array {
        if (!$storage instanceof ClassLikeStorage || ($name !== 'self' && $name !== 'parent')) {
            return [$codebase->classlikes->getUnAliasedNameLc($name)];
        }

        $classes = [];
        $traits = [strtolower($storage->name) => true];
        for ($found = true; $found;) {
            $found = false;
            foreach ($all_classes as $class_name => $class) {
                if (array_intersect_key($class->used_traits, $traits) === []) {
                    continue;
                }

                if ($class->is_trait) {
                    $found = $found || !isset($traits[$class_name]);
                    $traits[$class_name] = true;
                } elseif ($name === 'self') {
                    $classes[$class_name] = true;
                } elseif ($class->parent_class !== null) {
                    $classes[$codebase->classlikes->getUnAliasedNameLc($class->parent_class)] = true;
                }
            }
        }

        return array_keys($classes);
    }

    /**
     * @param list<string> $starts
     */
    private static function getCommonStartOf(Codebase $codebase, array $starts, string $self): string
    {
        $common = null;
        foreach ($starts as $start) {
            $resolved = self::resolve($codebase, $self, $start);
            $common = $common === null ? $resolved : self::getCommonStart($common, $resolved);
        }

        return (string) $common;
    }

    /**
     * The starts of what a function-like ending in a return returns, separated by START_SEPARATOR: those of all its
     * returns (`return "lock_$id";`), or the items of the list it returns from a variable that it only sets to literal
     * lists and assigns items of (`$keys[] = "lock_$id"; ... return $keys;`), null if neither
     */
    private static function getReturnStart(
        Aliases $aliases,
        string $self,
        ClassMethod|Function_ $function_like,
        StringStartBody $body,
    ): ?string {
        $stmts = $function_like->stmts ?? [];
        $return = $stmts === [] ? null : $stmts[count($stmts) - 1];
        if (!$return instanceof Return_ || $return->expr === null) {
            return null;
        }

        if (count($stmts) === 1 || !$return->expr instanceof Variable || !is_string($return->expr->name)) {
            $starts = [];
            foreach ($body->own_exits as $own_return) {
                // a generator, whose returns don't give what it returns
                if (!$own_return instanceof Return_) {
                    return null;
                }

                if ($own_return->expr === null) {
                    return null;
                }

                $starts[] = implode(self::PART_SEPARATOR, self::getStart($aliases, $self, $own_return->expr));
            }

            return $starts === [] ? null : implode(self::START_SEPARATOR, $starts);
        }

        // the last statement is the only return
        if ($body->return_count !== 1) {
            return null;
        }

        $name = $return->expr->name;
        $known = [spl_object_id($return->expr) => true];
        $starts = [];
        foreach ($body->assigns as $assign) {
            if ($assign->var instanceof ArrayDimFetch
                && $assign->var->var instanceof Variable
                && $assign->var->var->name === $name
            ) {
                $known[spl_object_id($assign->var->var)] = true;
                $starts[] = implode(self::PART_SEPARATOR, self::getStart($aliases, $self, $assign->expr));
            } elseif ($assign->var instanceof Variable
                && $assign->var->name === $name
                && $assign->expr instanceof Array_
            ) {
                $known[spl_object_id($assign->var)] = true;
                foreach ($assign->expr->items as $item) {
                    if ($item->unpack) {
                        return null;
                    }

                    $starts[] = implode(self::PART_SEPARATOR, self::getStart($aliases, $self, $item->value));
                }
            }
        }

        // a parameter holds the items the caller gives it, unless the function first sets it to a literal list
        foreach ($function_like->params as $param) {
            if ($param->var instanceof Variable
                && $param->var->name === $name
                && !self::isFirstSetToAList($stmts, $body, $name)
            ) {
                return null;
            }
        }

        // the variable used in any other way may get anything
        foreach ($body->variables as $variable) {
            if ($variable->name === $name && !isset($known[spl_object_id($variable)])) {
                return null;
            }
        }

        return $starts === [] ? null : implode(self::START_SEPARATOR, $starts);
    }

    /**
     * Whether the first use of the variable is a statement setting it to a literal list
     *
     * @param list<Stmt> $stmts
     * @psalm-capabilities read-props
     */
    private static function isFirstSetToAList(array $stmts, StringStartBody $body, string $name): bool
    {
        foreach ($body->variables as $variable) {
            if ($variable->name !== $name) {
                continue;
            }

            foreach ($stmts as $stmt) {
                if ($stmt instanceof Expression
                    && $stmt->expr instanceof Assign
                    && $stmt->expr->var === $variable
                    && $stmt->expr->expr instanceof Array_
                ) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * What the private methods of the class are called with in it (`a:method:offset`: the starts of the arguments of
     * each call), unless the class may call them otherwise (a string or a first-class callable naming them, an unpacked
     * argument), and what the class gives the constructors of the classes it creates (`new:class`: the calls, each the
     * starts of its arguments)
     *
     * @return array<string, string>
     */
    private static function getCallArguments(
        Aliases $aliases,
        string $self,
        ClassLike $class,
        StringStartVisitor $nodes,
    ): array {
        $private = [];
        foreach ($class->getMethods() as $method) {
            // named otherwise than by a call: called with anything
            if ($method->isPrivate() && !isset($nodes->strings[$method->name->toLowerString()])) {
                $private[$method->name->toLowerString()] = $method;
            }
        }

        $news = [];
        foreach ($nodes->own_calls as $call) {
            $target = self::getConstructedClass($aliases, $self, $class, $call);
            if ($target !== null) {
                $news[$target][] = self::getNewArguments($aliases, $self, $call);
            }
        }

        $arguments = [];
        foreach ($nodes->calls as $call) {
            $name = self::getOwnCallName($call);
            if ($name === null || !isset($private[$name])) {
                continue;
            }

            $method = $private[$name];
            if ($call->isPartialFunctionApplication()) {
                unset($private[$name]);
                continue;
            }

            foreach ($method->params as $offset => $param) {
                $argument = self::getArgument($call->getArgs(), $offset, $param);
                if ($argument === false) {
                    unset($private[$name]);
                    continue 2;
                }

                $given = $argument ?? $param->default;
                $start = $given === null ? [self::MORE] : self::getStart($aliases, $self, $given);
                $arguments['a:' . $name . ':' . $offset][] = implode(self::PART_SEPARATOR, $start);
            }
        }

        $encoded = [];
        foreach ($arguments as $key => $starts) {
            $method = explode(':', $key)[1] ?? '';
            if (isset($private[$method])) {
                $encoded[$key] = implode(self::START_SEPARATOR, $starts);
            }
        }

        foreach ($news as $target => $target_calls) {
            $encoded['new:' . $target] = implode(self::START_SEPARATOR, $target_calls);
        }

        return $encoded;
    }

    /**
     * The class (lowercase) whose constructor the call runs: a `new`, that of a class without a constructor of its own
     * included, or `parent::__construct()`. In a trait, `self` and `parent` stay as they are (see
     * getConstructedClasses()). Null if it runs none, or if the scan can't tell.
     *
     * @param ?ClassLike $within the class the call is written in
     * @psalm-capabilities read-props
     */
    private static function getConstructedClass(
        Aliases $aliases,
        string $self,
        ?ClassLike $within,
        CallLike $call,
    ): ?string {
        $class = null;
        if ($call instanceof New_) {
            $class = $call->class instanceof Class_ && $call->class->getMethod('__construct') === null
                ? $call->class->extends
                : $call->class;
        } elseif ($call instanceof StaticCall
            && $call->name instanceof Identifier
            && $call->name->toLowerString() === '__construct'
        ) {
            $class = $call->class;
        }

        if (!$class instanceof Name) {
            return null;
        }

        $name = $class->toLowerString();
        if ($name === 'self' || $name === 'static') {
            return match (true) {
                $within === null => null,
                $within instanceof Trait_ => 'self',
                default => strtolower($self),
            };
        }

        if ($name === 'parent') {
            if ($within instanceof Trait_) {
                return $name;
            }

            $class = $within instanceof Class_ ? $within->extends : null;
        }

        return $class === null ? null : strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($class, $aliases));
    }

    /**
     * The name of the method of the class the call calls on `$this`, `self` or `static`
     *
     * @psalm-mutation-free
     */
    private static function getOwnCallName(CallLike $call): ?string
    {
        if ($call instanceof MethodCall
            && $call->var instanceof Variable
            && $call->var->name === 'this'
            && $call->name instanceof Identifier
        ) {
            return strtolower($call->name->name);
        }

        if ($call instanceof StaticCall
            && $call->class instanceof Name
            && in_array(strtolower($call->class->name), ['self', 'static'], true)
            && $call->name instanceof Identifier
        ) {
            return strtolower($call->name->name);
        }

        return null;
    }

    /**
     * The argument given to the parameter, null when it gets its default, false when the scan can't tell
     *
     * @param array<array-key, Arg> $args
     * @psalm-mutation-free
     */
    private static function getArgument(array $args, int $offset, Param $param): Expr|false|null
    {
        foreach ($args as $index => $arg) {
            if ($arg->unpack) {
                return false;
            }

            if ($arg->name === null
                ? $index === $offset
                : ($param->var instanceof Variable && $arg->name->toString() === $param->var->name)
            ) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * The starts of the arguments of the `new` or of the call of the constructor, separated by ARGUMENT_SEPARATOR, or
     * UNKNOWN_CALL when the scan can't tell which parameters they are given to
     */
    private static function getNewArguments(Aliases $aliases, string $self, CallLike $call): string
    {
        if ($call->isPartialFunctionApplication()) {
            return self::UNKNOWN_CALL;
        }

        $arguments = [];
        foreach ($call->getArgs() as $arg) {
            if ($arg->unpack) {
                return self::UNKNOWN_CALL;
            }

            $start = self::getStart($aliases, $self, $arg->value);
            if ($arg->name !== null) {
                $start = [self::NAME . $arg->name->toString(), ...$start];
            }

            $arguments[] = implode(self::PART_SEPARATOR, $start);
        }

        return implode(self::ARGUMENT_SEPARATOR, $arguments);
    }

    /**
     * The properties only the class can set: private or readonly
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getKnownProperties(ClassLike $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            if ($property->isPrivate() || $property->isReadonly()) {
                foreach ($property->props as $item) {
                    $properties[$item->name->toString()] = true;
                }
            }
        }

        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if (($param->isPrivate() || $param->isReadonly())
                && $param->var instanceof Variable
                && is_string($param->var->name)
            ) {
                $properties[$param->var->name] = true;
            }
        }

        return $properties;
    }

    /**
     * The name of the property of `$this` the expression fetches, if it does
     *
     * @psalm-mutation-free
     */
    public static function getOwnPropertyName(Expr $expr): ?string
    {
        if ($expr instanceof PropertyFetch
            && $expr->var instanceof Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Identifier
        ) {
            return $expr->name->toString();
        }

        return null;
    }

    /**
     * The values of the magic constants in the methods of the class that are the same wherever the methods run:
     * `__NAMESPACE__`, and `__CLASS__`, `__FUNCTION__` and `__METHOD__` unless the class is a trait (whose `__CLASS__`
     * is the class using it) or anonymous. Not those in the closures, arrow functions, functions and classes declared
     * in the methods, which have names of their own, nor those of the default values of the parameters.
     *
     * @return array<int, string>
     * @psalm-capabilities read-props
     */
    private static function getMagicConstants(
        ClassLike $class,
        StringStartVisitor $nodes,
        string $self,
        Aliases $aliases,
    ): array {
        $is_named = $class->name !== null && !$class instanceof Trait_;
        $values = [];
        foreach ($class->getMethods() as $method) {
            foreach ($nodes->getBody($method)->own_magic_constants as $constant) {
                $value = match (true) {
                    $constant instanceof MagicConst\Namespace_ => $aliases->namespace ?? '',
                    !$is_named => null,
                    $constant instanceof MagicConst\Class_ => $self,
                    $constant instanceof MagicConst\Function_ => SimpleNameResolver::getWrittenMethodName($method),
                    $constant instanceof MagicConst\Method
                        => $self . '::' . SimpleNameResolver::getWrittenMethodName($method),
                    default => null,
                };
                if ($value !== null) {
                    $values[spl_object_id($constant)] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private static function getStart(Aliases $aliases, string $self, Expr $expr): array
    {
        if ($expr instanceof String_) {
            return ['L' . $expr->value];
        }

        if ($expr instanceof MagicConst) {
            $value = self::$magic_constants[spl_object_id($expr)] ?? null;

            return $value === null ? [self::MORE] : ['L' . $value];
        }

        if ($expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $is_self = in_array($expr->class->toLowerString(), ['self', 'static'], true);
            $class = $is_self ? $self : ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $aliases);

            return ['C' . $class . '::' . $expr->name->toString()];
        }

        if ($expr instanceof Concat) {
            return self::concat(
                self::getStart($aliases, $self, $expr->left),
                self::getStart($aliases, $self, $expr->right),
            );
        }

        $property = self::getOwnPropertyName($expr);
        if ($property !== null) {
            return ['R' . $property];
        }

        if ($expr instanceof CallLike && !$expr->isPartialFunctionApplication()) {
            $method = self::getOwnCallName($expr);
            if ($method !== null) {
                return ['F' . $method];
            }
        }

        if ($expr instanceof InterpolatedString) {
            $start = [];
            foreach ($expr->parts as $part) {
                $start = self::concat(
                    $start,
                    $part instanceof InterpolatedStringPart
                        ? ['L' . $part->value]
                        : self::getStart($aliases, $self, $part),
                );
            }

            return $start;
        }

        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && !$expr->isPartialFunctionApplication()
            && $expr->name->toLowerString() === 'sprintf'
        ) {
            $args = $expr->getArgs();
            if (isset($args[0]) && $args[0]->value instanceof String_) {
                return self::getSprintfStart($aliases, $self, $args[0]->value->value, $args);
            }
        }

        return [self::MORE];
    }

    /**
     * The format up to its conversions, with what they put in: only `%s` puts its argument as it is
     *
     * @param array<array-key, Arg> $args
     * @return list<string>
     */
    private static function getSprintfStart(Aliases $aliases, string $self, string $format, array $args): array
    {
        $start = [];
        for ($argument = 1;; $argument++) {
            $conversion = strpos($format, '%');
            if ($conversion === false) {
                return self::concat($start, ['L' . $format]);
            }

            $start = self::concat($start, ['L' . substr($format, 0, $conversion)]);
            if (substr($format, $conversion, 2) !== '%s' || !isset($args[$argument])) {
                return self::concat($start, [self::MORE]);
            }

            $start = self::concat($start, self::getStart($aliases, $self, $args[$argument]->value));
            $format = substr($format, $conversion + 2);
        }
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     * @return list<string>
     * @psalm-pure
     */
    private static function concat(array $left, array $right): array
    {
        if (in_array(self::MORE, $left, true)) {
            return $left;
        }

        foreach ($right as $part) {
            $left[] = $part;
        }

        return $left;
    }

    private static function resolve(Codebase $codebase, string $self, string $encoded): string
    {
        $start = '';
        foreach (explode(self::PART_SEPARATOR, $encoded) as $part) {
            if ($part === '' || $part === self::MORE) {
                return $start;
            }

            if ($part[0] === 'L') {
                $start .= substr($part, 1);
                continue;
            }

            if ($part[0] === 'R') {
                return $start . (self::getPropertyStart($codebase, $self, substr($part, 1)) ?? '');
            }

            if ($part[0] === 'N') {
                return $start . (self::getConstructorArgumentStart($codebase, $self, (int) substr($part, 1)) ?? '');
            }

            if ($part[0] === 'F') {
                return $start . (self::getOwnMethodStart($codebase, $self, substr($part, 1)) ?? '');
            }

            $constant = explode('::', substr($part, 1));
            if (count($constant) !== 2) {
                return $start;
            }

            $type = $codebase->classOrInterfaceOrEnumExists($constant[0])
                ? $codebase->classlikes->getClassConstantType(
                    $constant[0],
                    $constant[1],
                    ReflectionProperty::IS_PRIVATE,
                )
                : null;
            if ($type === null || !$type->isSingleStringLiteral()) {
                return $start;
            }

            $start .= $type->getSingleStringLiteral()->value;
        }

        return $start;
    }

    /**
     * The start of what the method of the class called on `$this`, `self` or `static` returns, as declared for the
     * class
     */
    private static function getOwnMethodStart(Codebase $codebase, string $self, string $method): ?string
    {
        if ($self === '' || !$codebase->classOrInterfaceExists($self)) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($self, strtolower($method)),
        );

        return $declaring_method_id === null || !self::isOwnMethodFinal($codebase, $self, $declaring_method_id)
            ? null
            : self::getMethodStart($codebase, $declaring_method_id->fq_class_name, $declaring_method_id->method_name);
    }

    /**
     * Whether calling the method on `$this` or `static` in the class calls the method declared for it: no class
     * extending it can override it
     *
     * @psalm-capabilities read-props
     */
    public static function isOwnMethodFinal(
        Codebase $codebase,
        string $self,
        MethodIdentifier $declaring_method_id,
    ): bool {
        $method_storage = $codebase->methods->getStorage($declaring_method_id);

        return self::getStorage($codebase, $self)?->final === true
            || $method_storage->final
            || $method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /** @psalm-capabilities read-props */
    private static function getStorage(Codebase $codebase, string $class): ?ClassLikeStorage
    {
        return $codebase->classlike_storage_provider->has($class)
            ? $codebase->classlike_storage_provider->get($class)
            : null;
    }
}
