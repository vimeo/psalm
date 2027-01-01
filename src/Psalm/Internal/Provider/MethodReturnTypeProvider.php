<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Provider\ReturnTypeProvider\ClosureReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DateTimeFormatReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DateTimeModifyReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DomNodeAppendChild;
use Psalm\Internal\Provider\ReturnTypeProvider\DomXPathQueryReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\GeneratorGetReturnReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ImagickPixelColorReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\PdoStatementReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ReflectionReferenceReturnTypeProvider;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\StatementsSource;
use Psalm\Type\Union;

use function is_subclass_of;
use function strtolower;

/**
 * @internal
 */
final class MethodReturnTypeProvider
{
    /** @use HookHandlersTrait<MethodReturnTypeProviderEvent, ?Union> */
    use HookHandlersTrait;

    public function __construct()
    {
        $this->registerClass(DomNodeAppendChild::class);
        $this->registerClass(DomXPathQueryReturnTypeProvider::class);
        $this->registerClass(ImagickPixelColorReturnTypeProvider::class);
        $this->registerClass(PdoStatementReturnTypeProvider::class);
        $this->registerClass(ClosureReturnTypeProvider::class);
        $this->registerClass(DateTimeFormatReturnTypeProvider::class);
        $this->registerClass(DateTimeModifyReturnTypeProvider::class);
        $this->registerClass(ReflectionReferenceReturnTypeProvider::class);
        $this->registerClass(GeneratorGetReturnReturnTypeProvider::class);
    }

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, MethodReturnTypeProviderInterface::class, true)) {
            $this->registerHandler($class::getClassLikeNames(), $class::getMethodReturnType(...));
        }
    }

    /**
     * @param non-empty-list<Union>|null $template_type_parameters
     */
    public function getReturnType(
        StatementsSource $statements_source,
        string $fq_classlike_name,
        string $method_name,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        CodeLocation $code_location,
        ?array $template_type_parameters = null,
        ?string $called_fq_classlike_name = null,
        ?string $called_method_name = null,
    ): ?Union {
        foreach ($this->handlers[strtolower($fq_classlike_name)] ?? [] as $class_handler) {
            $event = new MethodReturnTypeProviderEvent(
                $statements_source,
                $fq_classlike_name,
                strtolower($method_name),
                $stmt,
                $context,
                $code_location,
                $template_type_parameters,
                $called_fq_classlike_name,
                $called_method_name ? strtolower($called_method_name) : null,
            );
            $result = $class_handler($event);

            if ($result) {
                return $result;
            }
        }

        return null;
    }
}
