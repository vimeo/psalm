<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

/**
 * @api
 * @psalm-mutable
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class DynamicFunctionStorage
{
    /**
     * Required param list for a function.
     *
     * @var list<FunctionLikeParameter>
     */
    public array $params = [];

    /**
     * A function return type. Maybe null.
     * That means we can infer it in {@see FunctionReturnTypeProviderInterface} hook.
     */
    public ?Union $return_type = null;

    /**
     * A function can have template args or return type.
     * Plugin hook must fill all used templates here.
     *
     * @var list<TTemplateParam>
     */
    public array $templates = [];

    /**
     * Determines how a function can be called with named arguments.
     */
    public ?NamedArguments $named_arguments = null;

    /**
     * Function purity.
     *
     * @var CapabilitySet
     */
    public int $capabilities = Capabilities::ALL;

    /**
     * Determines if a function can be called with a various number of arguments.
     */
    public bool $variadic = false;

    /**
     * @internal
     * @psalm-capabilities read-props
     */
    public function toFunctionStorage(string $function_cased_name): FunctionStorage
    {
        $storage = new FunctionStorage();
        $storage->cased_name = $function_cased_name;
        $storage->setParams($this->params);
        $storage->return_type = $this->return_type;
        $storage->setDetail('named_arguments', $this->named_arguments);
        $storage->capabilities = $this->capabilities;
        $storage->setFlag(FunctionLikeStorage::VARIADIC, $this->variadic);

        if ($this->templates !== []) {
            $storage->template_types = [];

            foreach ($this->templates as $template) {
                $storage->template_types[$template->param_name] = [
                    $template->defining_class => $template->as,
                ];
            }
        }

        return $storage;
    }
}
