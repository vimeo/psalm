<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Plugin\ArgTypeInferer;
use Psalm\Plugin\DynamicTemplateProvider;
use Psalm\StatementsSource;

/**
 * @api
 */
final readonly class DynamicFunctionStorageProviderEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private ArgTypeInferer $arg_type_inferer,
        private DynamicTemplateProvider $template_provider,
        private StatementsSource $statement_source,
        private string $function_id,
        private PhpParser\Node\Expr\FuncCall $func_call,
        private Context $context,
        private CodeLocation $code_location,
    ) {
    }

    public function getArgTypeInferer(): ArgTypeInferer
    {
        return $this->arg_type_inferer;
    }

    public function getTemplateProvider(): DynamicTemplateProvider
    {
        return $this->template_provider;
    }

    public function getCodebase(): Codebase
    {
        return $this->statement_source->getCodebase();
    }

    public function getStatementSource(): StatementsSource
    {
        return $this->statement_source;
    }

    public function getFunctionId(): string
    {
        return $this->function_id;
    }

    /**
     * The arguments of an invocation; empty for a first-class callable, which calls nothing
     *
     * @return list<PhpParser\Node\Arg>
     * @psalm-mutation-free
     */
    public function getArgs(): array
    {
        return $this->func_call->isFirstClassCallable() ? [] : $this->func_call->getArgs();
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function getCodeLocation(): CodeLocation
    {
        return $this->code_location;
    }
}
