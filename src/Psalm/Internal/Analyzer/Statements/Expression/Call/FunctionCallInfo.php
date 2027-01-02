<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Union;

use function array_any;
use function array_intersect_key;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class FunctionCallInfo
{
    public ?string $function_id = null;

    public bool $function_exists = false;

    public bool $is_stubbed = false;

    public bool $in_call_map = false;

    /**
     * @var array<string, Union>
     */
    public array $defined_constants = [];

    /**
     * @var ?array<int, FunctionLikeParameter>
     */
    public ?array $function_params = null;

    /**
     * Whether a closure or a callable of the callee gave $function_params, null when it declares none
     */
    public bool $has_callable = false;

    /**
     * The params of the callees of a union other than the one that gave $function_params, null for a closure or a
     * callable that declares none
     *
     * @var list<array<int, FunctionLikeParameter>|null>
     */
    public array $other_callees_params = [];

    /**
     * Whether the callee may be a callable whose params are unknown (a callable string, a mixed value)
     */
    public bool $has_unknown_callee = false;

    public bool $function_params_from_provider = false;

    /**
     * Whether the call of an object through its `__invoke()` analysed and counted the arguments in the type coverage
     */
    public bool $arguments_counted = false;

    public ?FunctionLikeStorage $function_storage = null;

    public ?PhpParser\Node\Name $new_function_name = null;

    /**
     * The functions the callee may name, $new_function_name being the last
     *
     * @var list<PhpParser\Node\Name>
     */
    public array $function_names = [];

    /**
     * When the call target is a callable value (closure / first-class callable) whose
     * underlying function id is known, this holds that id so taint sources can be
     * re-dispatched on invocation. If the target is a union of several distinct
     * callables (e.g. `rand() ? a(...) : b(...)`), every known id is collected here so
     * the taint behavior of all of them is re-dispatched, since any of them may run.
     *
     * Used as a set (id => true) to deduplicate repeated ids.
     *
     * @var array<non-empty-lowercase-string, true>
     */
    public array $callable_ids = [];

    /**
     * @param non-empty-lowercase-string $callable_id
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addCallableId(string $callable_id): void
    {
        $this->callable_ids[$callable_id] = true;
    }

    /**
     * The templates a call of a first-class callable infers, as a call of the function or method it was made from
     *
     * @var array<string, non-empty-array<string, Union>>
     */
    public array $callable_template_types = [];

    /**
     * The return type of the function or method a first-class callable was made from, with the templates in
     * $callable_template_types
     */
    public ?Union $callable_return_type = null;

    /**
     * The defaults of the templates of $callable_template_types that have one
     *
     * @var array<string, array<string, Union>>
     */
    public array $callable_template_defaults = [];

    /**
     * The variables of the scope the called closure may write, as it captured them by reference
     *
     * @var array<string, true>
     */
    public array $closure_written_var_ids = [];

    /**
     * The parameters and the capabilities of each closure the call may run, to check the global state its arguments
     * pass it once they are analysed
     *
     * @var list<array{?list<FunctionLikeParameter>, CapabilitySet}>
     */
    public array $closure_argument_checks = [];

    /**
     * What the callable values the call may run (a closure, a callable string or array) may write: of the caller's
     * `$this` (write-this-props), other objects (write-props) or global state
     *
     * @var CapabilitySet
     */
    public int $callable_capabilities = Capabilities::NONE;

    /**
     * The memoized method results no callable value the call may run can change, null before one is known
     *
     * @var array<string, true>|null
     */
    public ?array $kept_memoized_results = null;

    /**
     * The methods the call may call through a callable array (`[$object, 'method']`) or string (`'Foo::method'`), each
     * with the type of the object or class of the array
     *
     * @var list<array{MethodIdentifier, ?Union}>
     */
    public array $callable_methods = [];

    /**
     * The one of $callable_methods that gave $function_params: the arguments are checked as those of a call of it
     *
     * @var array{MethodIdentifier, ?Union}|null
     */
    public ?array $checked_method = null;

    /**
     * A callable value the call may run, what it may write and the memoized method results it cannot change
     *
     * @param CapabilitySet $capabilities
     * @param array<string, true> $kept_memoized_results
     * @psalm-capabilities read-props|write-this-props
     */
    public function addCallable(int $capabilities, array $kept_memoized_results = []): void
    {
        $this->callable_capabilities |= $capabilities;
        $this->kept_memoized_results = $this->kept_memoized_results === null
            ? $kept_memoized_results
            : array_intersect_key($this->kept_memoized_results, $kept_memoized_results);
    }

    /**
     * @mutation-free
     * @psalm-mutation-free
     */
    public function hasByReferenceParameters(): bool
    {
        if (null === $this->function_params) {
            return false;
        }

        return array_any($this->function_params, static fn(FunctionLikeParameter $param): bool => $param->by_ref);
    }
}
