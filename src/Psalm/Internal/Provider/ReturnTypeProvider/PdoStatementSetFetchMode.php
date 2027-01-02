<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\MethodParamsProviderEvent;
use Psalm\Plugin\EventHandler\MethodParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

/**
 * @internal
 */
final class PdoStatementSetFetchMode implements MethodParamsProviderInterface
{
    // the bits of the mode itself, the others are flags
    private const FETCH_MODE_MASK = 0xF;
    // PDO::FETCH_CLASSTYPE, whose value changed in PHP 8.5
    private const FETCH_CLASSTYPE_FLAGS = 262_144 | 128;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['PDOStatement'];
    }

    /**
     * @return ?array<int, FunctionLikeParameter>
     */
    #[Override]
    public static function getMethodParams(MethodParamsProviderEvent $event): ?array
    {
        $statements_source = $event->getStatementsSource();
        $method_name_lowercase = $event->getMethodNameLowercase();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return null;
        }

        if ($method_name_lowercase === 'setfetchmode') {
            $context = $event->getContext();
            $call_args = $event->getCallArgs();

            if (!$context
                || $call_args === null
                || $call_args === []
                || ExpressionAnalyzer::analyze(
                    $statements_source,
                    $call_args[0]->value,
                    $context,
                ) === false
            ) {
                return null;
            }

            if (($first_call_arg_type = $statements_source->node_data->getType($call_args[0]->value))
                && $first_call_arg_type->isSingleIntLiteral()
            ) {
                $params = [
                    new FunctionLikeParameter(
                        'mode',
                        false,
                        Type::getInt(),
                        Type::getInt(),
                        null,
                        null,
                        false,
                    ),
                ];

                $value = $first_call_arg_type->getSingleIntLiteral()->value;

                switch ($value & self::FETCH_MODE_MASK) {
                    case 7: // PDO::FETCH_COLUMN
                        $params[] = new FunctionLikeParameter(
                            'colno',
                            false,
                            Type::getInt(),
                            Type::getInt(),
                            null,
                            null,
                            false,
                        );
                        break;

                    case 8: // PDO::FETCH_CLASS
                        // the class name comes from the first column
                        if (($value & self::FETCH_CLASSTYPE_FLAGS) !== 0) {
                            break;
                        }

                        $params[] = new FunctionLikeParameter(
                            'classname',
                            false,
                            Type::getClassString(),
                            Type::getClassString(),
                            null,
                            null,
                            false,
                        );

                        $params[] = new FunctionLikeParameter(
                            'ctorargs',
                            false,
                            new Union([Type::getArrayAtomic(), new TNull()]),
                            new Union([Type::getArrayAtomic(), new TNull()]),
                            null,
                            null,
                            true,
                        );
                        break;

                    case 9: // PDO::FETCH_INTO
                        $params[] = new FunctionLikeParameter(
                            'object',
                            false,
                            Type::getObject(),
                            Type::getObject(),
                            null,
                            null,
                            false,
                        );
                        break;
                }

                return $params;
            }
        }

        return null;
    }
}
