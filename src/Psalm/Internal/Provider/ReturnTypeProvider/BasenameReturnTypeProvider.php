<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

use function basename;

/**
 * @internal
 */
final class BasenameReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['basename'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $path_arg = null;
        $suffix_arg = null;
        foreach ($event->getCallArgs() as $i => $call_arg) {
            if ($call_arg->unpack) {
                return null;
            }

            $name = $call_arg->name->name ?? ($i === 0 ? 'path' : 'suffix');
            if ($name === 'path') {
                $path_arg = $call_arg;
            } elseif ($name === 'suffix') {
                $suffix_arg = $call_arg;
            }
        }

        if ($path_arg === null) {
            return null;
        }

        $statements_source = $event->getStatementsSource();

        // null when the suffix is not known
        $suffix = '';
        if ($suffix_arg !== null) {
            $suffix_type = $statements_source->getNodeTypeProvider()->getType($suffix_arg->value);
            $suffix = $suffix_type !== null && $suffix_type->isSingleStringLiteral()
                ? $suffix_type->getSingleStringLiteral()->value
                : null;
        }

        $evaled_path = IncludeAnalyzer::getPathTo(
            $path_arg->value,
            null,
            null,
            $statements_source->getFileName(),
            $statements_source->getCodebase()->config,
        );

        if ($evaled_path === null) {
            $union = $statements_source->getNodeTypeProvider()->getType($path_arg->value);
            $generic = false;
            $non_empty = false;
            if ($union !== null) {
                foreach ($union->getAtomicTypes() as $atomic) {
                    if ($atomic instanceof Type\Atomic\TNonFalsyString) {
                        continue;
                    }

                    if ($atomic instanceof Type\Atomic\TLiteralString) {
                        if ($atomic->value === '') {
                            $generic = true;
                            break;
                        }

                        if ($atomic->value === '0') {
                            $non_empty = true;
                            continue;
                        }

                        continue;
                    }

                    if ($atomic instanceof Type\Atomic\TNonEmptyString) {
                        $non_empty = true;
                        continue;
                    }

                    $generic = true;
                    break;
                }
            }

            if ($union === null || $generic) {
                return Type::getString();
            }

            // removing a suffix can leave '0'
            if ($non_empty || $suffix !== '') {
                return Type::getNonEmptyString();
            }

            return Type::getNonFalsyString();
        }

        if ($suffix === null) {
            return basename($evaled_path) === '' ? Type::getString('') : Type::getNonEmptyString();
        }

        return Type::getString(basename($evaled_path, $suffix));
    }
}
