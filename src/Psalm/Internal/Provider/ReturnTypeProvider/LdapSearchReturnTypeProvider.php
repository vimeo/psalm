<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Union;

/**
 * The search functions return an array of results only when they are given an array of connections
 *
 * @internal
 */
final class LdapSearchReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['ldap_list', 'ldap_read', 'ldap_search'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $source = $event->getStatementsSource();
        $ldap_type = null;

        foreach ($event->getCallArgs() as $i => $call_arg) {
            if (!$call_arg->unpack && ($call_arg->name === null ? $i === 0 : $call_arg->name->name === 'ldap')) {
                $ldap_type = $source->getNodeTypeProvider()->getType($call_arg->value);
                break;
            }
        }

        $one = false;
        $several = false;

        foreach ($ldap_type?->getAtomicTypes() ?? [] as $atomic_type) {
            if ($atomic_type instanceof TArray || $atomic_type instanceof TKeyedArray) {
                $several = true;
            } elseif ($atomic_type instanceof TNamedObject || $atomic_type instanceof TResource) {
                $one = true;
            } elseif (!$atomic_type instanceof TFalse && !$atomic_type instanceof TNull) {
                $one = true;
                $several = true;
            }
        }

        $codebase = $source->getCodebase();
        $result = $codebase->analysis_php_version_id >= 8_01_00 ? new TNamedObject('LDAP\Result') : new TResource();
        $types = [new TFalse()];

        if ($one || !$several) {
            $types[] = $result;
        }

        if ($several || !$one) {
            // false for each search that failed
            $types[] = Type::getListAtomic(new Union([$result, new TFalse()]));
        }

        return new Union($types, [
            'ignore_falsable_issues' => $codebase->config->ignore_internal_falsable_issues,
        ]);
    }
}
