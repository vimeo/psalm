<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\StorageByPatternResolver;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

use function str_contains;
use function strtolower;

/**
 * The class constants and enum cases a type names: `Foo::BAR`, `Foo::BAR_*`, and the cases of the enum of
 * `value-of<Suit>`
 *
 * @internal
 */
final class ClassConstantReferenceCollector extends TypeVisitor
{
    /**
     * The class, the name or pattern of the constants, whether they may be those of a subclass, and whether only enum
     * cases match
     *
     * @var list<array{string, string, bool, bool}>
     */
    private array $references = [];

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TClassConstant) {
            $this->references[] = [$type->fq_classlike_name, $type->const_name, $type->from_static, false];
        } elseif ($type instanceof TEnumCase) {
            $this->references[] = [$type->value, $type->case_name, false, true];
        } elseif ($type instanceof TValueOf) {
            foreach ($type->type->getAtomicTypes() as $atomic) {
                if ($atomic instanceof TNamedObject) {
                    $this->references[] = [$atomic->value, '*', $atomic->is_static, true];
                }
            }
        }

        return null;
    }

    /**
     * Records that the code of $context, or the class $self, uses the constants that the declared type names, and their
     * classes
     */
    public static function addReferences(
        Codebase $codebase,
        Union $type,
        ?string $self,
        ?string $parent,
        CodeLocation $location,
        ?Context $context,
    ): void {
        $collector = new self();
        $collector->traverse($type);

        $pattern_resolver = new StorageByPatternResolver();

        foreach ($collector->references as [$fq_class_name, $pattern, $may_be_a_subclass, $only_cases]) {
            $may_be_a_subclass = $may_be_a_subclass || strtolower($fq_class_name) === 'static';
            $fq_class_name = match (strtolower($fq_class_name)) {
                'self' => $self,
                'static' => $self,
                'parent' => $parent,
                default => $fq_class_name,
            };

            $class_storage = $fq_class_name === null ? null : $codebase->classlikes->getStorageFor($fq_class_name);

            if ($class_storage === null) {
                continue;
            }

            $class_name_lc = strtolower($class_storage->name);
            $codebase->addReferenceToClass($class_name_lc, $location, $context);

            // `static::TYPE_*` may name the constants of a subclass
            if ($may_be_a_subclass && !$class_storage->final && str_contains($pattern, '*')) {
                $codebase->analyzer->addMixedMemberName(
                    ClassLikes::ANY_CONSTANT . $class_name_lc . '::',
                    $context->calling_method_id ?? $location->file_path,
                );

                continue;
            }

            $named = $pattern_resolver->resolveEnums($class_storage, $pattern);

            if (!$only_cases) {
                $named += $pattern_resolver->resolveConstants($class_storage, $pattern);
            }

            foreach ($named as $const_name => $_) {
                $codebase->addReferenceToClassConstant($class_name_lc, (string) $const_name, $location, $context);
            }
        }
    }
}
