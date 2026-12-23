<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser\Node\Expr\CallLike;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-immutable
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class HighOrderFunctionArgInfo
{
    public const TYPE_FIRST_CLASS_CALLABLE = 'first-class-callable';
    public const TYPE_CLASS_CALLABLE = 'class-callable';
    public const TYPE_STRING_CALLABLE = 'string-callable';
    public const TYPE_CALLABLE = 'callable';

    /**
     * @param self::TYPE_* $type
     * @param array<string, array<string, Union>> $template_types those the call infers
     * @param ?non-empty-lowercase-string $callable_id the function or the declaring method called
     * @param bool $is_analysed_alone whether the call doesn't help to analyse the argument: the constructor of the new
     *     object is inherited, and names the templates of the class or trait that declares it
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $type,
        private readonly Union $function_type,
        private readonly array $template_types,
        private readonly ?string $callable_id = null,
        public readonly bool $is_analysed_alone = false,
    ) {
    }

    /**
     * A call, for what it returns, or a first-class callable (`f(...)`), for what it names
     *
     * @param ?non-empty-lowercase-string $callable_id
     * @param CapabilitySet|null $capabilities those of the function, if its storage doesn't tell them
     * @psalm-mutation-free
     */
    public static function fromCall(
        CallLike $call,
        FunctionLikeStorage $storage,
        ?string $callable_id = null,
        ?int $capabilities = null,
    ): self {
        return $call->isFirstClassCallable()
            ? new self(
                self::TYPE_FIRST_CLASS_CALLABLE,
                new Union([
                    new TClosure(
                        $storage->params,
                        $storage->return_type,
                        $capabilities ?? $storage->getWorstCaseCapabilities(),
                        callable_id: $callable_id,
                    ),
                ]),
                $storage->template_types ?? [],
                $callable_id,
            )
            : new self(
                self::TYPE_CALLABLE,
                $storage->return_type ?? Type::getMixed(),
                $storage->template_types ?? [],
                $callable_id,
            );
    }

    /**
     * @psalm-mutation-free
     */
    public function getTemplates(): TemplateResult
    {
        return new TemplateResult($this->template_types, []);
    }

    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return ?non-empty-lowercase-string
     * @psalm-mutation-free
     */
    public function getCallableId(): ?string
    {
        return $this->callable_id;
    }

    /**
     * @psalm-mutation-free
     */
    public function getFunctionType(): Union
    {
        return $this->function_type;
    }
}
