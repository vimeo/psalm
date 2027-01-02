<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Union;

/**
 * @psalm-import-type CapabilitySet from Capabilities
 * @internal
 */
final class AtomicMethodCallAnalysisResult
{
    public ?Union $return_type = null;

    /**
     * What the sealed `__call()` of a receiver type returns for a method reported as undefined
     */
    public ?Union $undefined_magic_method_return_type = null;

    public bool $returns_by_ref = false;

    /**
     * Whether a method of a receiver of the call returns by value: the call returns a reference only if none does
     */
    public bool $returns_by_value = false;

    /** Whether a receiver is of a class that is missing, which is reported */
    public bool $has_missing_class = false;

    public bool $has_valid_method_call_type = false;

    public bool $has_mixed_method_call = false;

    /**
     * What the targets of the call may do whose effects Psalm hasn't charged: a method of a value of unknown type, of
     * a missing or mock class, or one called by an unknown name, which a contract of its class may limit
     *
     * @var CapabilitySet
     */
    public int $unresolved_target_capabilities = Capabilities::NONE;

    /**
     * Whether a call that found no method analysed the arguments: they are evaluated once
     */
    public bool $arguments_analyzed = false;

    public bool $arguments_analysis_failed = false;

    /**
     * @var array<string>
     */
    public array $invalid_method_call_types = [];

    /**
     * @var array<string, bool>
     */
    public array $existent_method_ids = [];

    /**
     * @var array<string>
     */
    public array $non_existent_class_method_ids = [];

    /**
     * @var array<string>
     */
    public array $non_existent_interface_method_ids = [];

    /**
     * @var array<string>
     */
    public array $non_existent_magic_method_ids = [];

    /**
     * Method ids => the classes whose __call() implements their calls, analyzed as those of other methods (see
     * MagicCallTaints)
     *
     * @var array<string, string>
     */
    public array $magic_call_classes = [];

    public bool $check_visibility = true;

    public bool $too_many_arguments = true;

    /**
     * @var list<MethodIdentifier>
     */
    public array $too_many_arguments_method_ids = [];

    public bool $can_memoize = false;

    /**
     * Whether a memoizable result may be changed by a later call that mutates its receiver, i.e.
     * whether it comes from a mutation-free method of a class that is not immutable
     */
    public bool $memoized_result_has_mutations = false;

    /**
     * Whether a method the call may run can return something else each time: no other one makes the call memoizable
     */
    public bool $has_unmemoizable_call = false;

    /**
     * Whether a method the call may run can have an effect
     */
    public bool $may_have_effect = false;

    /**
     * Whether the target of the call being analysed may have an effect: it may until its method is known not to
     */
    public bool $target_may_have_effect = true;

    /**
     * What was known of the properties the call writes before it, by var id
     *
     * @var array<string, ?Union>
     */
    public array $property_types_before_call = [];

    /**
     * What is known of the properties the call writes after it, for the types of the receiver analysed so far
     *
     * @var array<string, Union>
     */
    public array $property_types_after_call = [];

    /**
     * For how many types of the receiver the call writes each property
     *
     * @var array<string, int>
     */
    public array $property_writer_counts = [];

    /**
     * The properties the call writes for a type of the receiver that hides them from the calling code, or that runs the
     * method of a mixin, and that are to be read again after it, by var id
     *
     * @var array<string, true>
     */
    public array $properties_to_read_again = [];

    /**
     * The types of the receiver the purity of the call was analysed for, with their template types
     * and the generic receiver, if any
     *
     * @var list<array{ClassLikeStorage, array<string, array<string, Union>>, ?TGenericObject}>
     */
    public array $analysed_receiver_classes = [];

    /**
     * Sets aside the methods the earlier targets of the call found and missed, and how they return, so that those of
     * the next target can be told apart
     *
     * @return array{array<string, bool>, bool, array<string>, array<string>, array<string>, bool, bool, ?Union}
     * @psalm-external-mutation-free
     */
    public function startTarget(): array
    {
        $aside = [
            $this->existent_method_ids,
            $this->has_mixed_method_call,
            $this->non_existent_class_method_ids,
            $this->non_existent_interface_method_ids,
            $this->non_existent_magic_method_ids,
            $this->returns_by_ref,
            $this->returns_by_value,
            $this->undefined_magic_method_return_type,
        ];

        $this->existent_method_ids = [];
        $this->has_mixed_method_call = false;
        $this->non_existent_class_method_ids = [];
        $this->non_existent_interface_method_ids = [];
        $this->non_existent_magic_method_ids = [];
        $this->returns_by_ref = false;
        $this->returns_by_value = false;
        $this->undefined_magic_method_return_type = null;
        $this->target_may_have_effect = true;

        return $aside;
    }

    /**
     * Adds back what startTarget() set aside, without the methods the target missed when $drop_missing_methods is true
     *
     * @param array{array<string, bool>, bool, array<string>, array<string>, array<string>, bool, bool, ?Union} $aside
     * @psalm-external-mutation-free
     */
    public function endTarget(array $aside, bool $drop_missing_methods, Codebase $codebase): void
    {
        [
            $existent_method_ids,
            $has_mixed_method_call,
            $non_existent_class_method_ids,
            $non_existent_interface_method_ids,
            $non_existent_magic_method_ids,
            $returns_by_ref,
            $returns_by_value,
            $undefined_magic_method_return_type,
        ] = $aside;

        $this->may_have_effect = $this->may_have_effect || $this->target_may_have_effect;

        // the parts of an intersection are one object, which returns a reference if one of them does
        $this->returns_by_value = $returns_by_value || ($this->returns_by_value && !$this->returns_by_ref);
        $this->returns_by_ref = $returns_by_ref || $this->returns_by_ref;

        $this->existent_method_ids += $existent_method_ids;
        $this->has_mixed_method_call = $this->has_mixed_method_call || $has_mixed_method_call;

        if ($drop_missing_methods) {
            $this->non_existent_class_method_ids = $non_existent_class_method_ids;
            $this->non_existent_interface_method_ids = $non_existent_interface_method_ids;
            $this->non_existent_magic_method_ids = $non_existent_magic_method_ids;
            $this->undefined_magic_method_return_type = $undefined_magic_method_return_type;
        } else {
            $this->non_existent_class_method_ids = [
                ...$non_existent_class_method_ids,
                ...$this->non_existent_class_method_ids,
            ];
            $this->non_existent_interface_method_ids = [
                ...$non_existent_interface_method_ids,
                ...$this->non_existent_interface_method_ids,
            ];
            $this->non_existent_magic_method_ids = [
                ...$non_existent_magic_method_ids,
                ...$this->non_existent_magic_method_ids,
            ];

            if ($undefined_magic_method_return_type !== null) {
                $this->undefined_magic_method_return_type = Type::combineUnionTypes(
                    $undefined_magic_method_return_type,
                    $this->undefined_magic_method_return_type,
                    $codebase,
                );
            }
        }
    }
}
