<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Union;

/**
 * What the scan and the plugins gave a class-like of the members it also inherits. The populator gives them back before
 * it populates the class-like again: a stub may since have changed what it inherits.
 *
 * @internal
 */
final class OwnMembers
{
    /**
     * What the class-like had once populated, when a stub declares it again: what has changed since is its own too
     */
    public ?self $populated = null;

    /**
     * @param array<string, ClassConstantStorage> $constants
     * @param array<lowercase-string, array<string, MethodIdentifier>> $overridden_method_ids
     * @param array<string, string> $declaring_property_ids
     * @param array<string, string> $appearing_property_ids
     * @param array<string, array<string>> $overridden_property_ids
     * @param array<string, Union> $pseudo_property_get_types
     * @param array<string, Union> $pseudo_property_set_types
     * @param array<string, array<string, Union>>|null $template_extended_params
     * @psalm-mutation-free
     */
    private function __construct(
        public array $constants,
        private readonly array $overridden_method_ids,
        private readonly array $declaring_property_ids,
        private readonly array $appearing_property_ids,
        private readonly array $overridden_property_ids,
        private readonly array $pseudo_property_get_types,
        private readonly array $pseudo_property_set_types,
        private readonly ?array $template_extended_params,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public static function of(ClassLikeStorage $storage): self
    {
        return new self(
            $storage->constants,
            $storage->overridden_method_ids,
            $storage->declaring_property_ids,
            $storage->appearing_property_ids,
            $storage->overridden_property_ids,
            $storage->pseudo_property_get_types,
            $storage->pseudo_property_set_types,
            $storage->template_extended_params,
        );
    }

    /**
     * Whether a class-like that a stub declares again only has the constant because it inherited it
     *
     * @psalm-mutation-free
     */
    public function isInheritedConstant(string $name, ClassConstantStorage $constant): bool
    {
        return !isset($this->constants[$name]) && ($this->populated->constants[$name] ?? null) === $constant;
    }

    public function giveBackTo(ClassLikeStorage $storage): void
    {
        $populated = $this->populated;

        $storage->constants = self::getOwn($this->constants, $populated?->constants, $storage->constants);
        $storage->overridden_method_ids = self::getOwn(
            $this->overridden_method_ids,
            $populated?->overridden_method_ids,
            $storage->overridden_method_ids,
        );
        $storage->declaring_property_ids = self::getOwn(
            $this->declaring_property_ids,
            $populated?->declaring_property_ids,
            $storage->declaring_property_ids,
        );
        $storage->appearing_property_ids = self::getOwn(
            $this->appearing_property_ids,
            $populated?->appearing_property_ids,
            $storage->appearing_property_ids,
        );
        $storage->overridden_property_ids = self::getOwn(
            $this->overridden_property_ids,
            $populated?->overridden_property_ids,
            $storage->overridden_property_ids,
        );
        $storage->pseudo_property_get_types = self::getOwn(
            $this->pseudo_property_get_types,
            $populated?->pseudo_property_get_types,
            $storage->pseudo_property_get_types,
        );
        $storage->pseudo_property_set_types = self::getOwn(
            $this->pseudo_property_set_types,
            $populated?->pseudo_property_set_types,
            $storage->pseudo_property_set_types,
        );
        $storage->template_extended_params = self::getOwn(
            $this->template_extended_params ?? [],
            $populated !== null ? $populated->template_extended_params ?? [] : null,
            $storage->template_extended_params ?? [],
        ) ?: $this->template_extended_params;
    }

    /**
     * @template K of string
     * @template T
     * @param array<K, T> $own
     * @param array<K, T>|null $populated
     * @param array<K, T> $members
     * @return array<K, T>
     * @psalm-pure
     */
    private static function getOwn(array $own, ?array $populated, array $members): array
    {
        if ($populated === null) {
            return $own;
        }

        foreach ($members as $name => $member) {
            if (($populated[$name] ?? null) !== $member) {
                $own[$name] = $member;
            }
        }

        return $own;
    }
}
