<?php

declare(strict_types=1);

namespace Psalm\Storage;


/**
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class MethodStorage extends FunctionLikeStorage
{
    use UnserializeMemoryUsageSuppressionTrait;

    public ?MethodDetails $method_details = null;

    public int $visibility = 0;

    public ?bool $inherited_return_type = false;

    public ?string $defining_fqcln = null;

    /**
     * The properties of `$this` the body writes: true when it assigns the property itself, false when it only
     * writes items or properties of what it holds
     *
     * @var ?array<string, bool>
     */
    public ?array $this_property_mutations = null;

    /**
     * $method_details, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownMethodDetails(): MethodDetails
    {
        return $this->method_details ??= new MethodDetails();
    }

    /**
     * Writes a property of $method_details, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setMethodDetail(string $name, mixed $value): void
    {
        if ($this->method_details === null) {
            static $defaults = null;
            $defaults ??= new MethodDetails();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownMethodDetails()->{$name} = $value;
    }

    public function __clone()
    {
        parent::__clone();

        if ($this->method_details !== null) {
            $this->method_details = clone $this->method_details;
        }
    }
}
