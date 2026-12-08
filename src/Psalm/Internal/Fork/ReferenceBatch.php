<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Generator;
use Psalm\Internal\Provider\FileReferenceProvider;

/**
 * Method dependencies and parameter uses a worker found since its last flush.
 *
 * @internal
 */
final class ReferenceBatch
{
    private const MAX_REFERENCES = 1024;

    /**
     * @param array<string, array<string, bool>> $dependencies
     * @param array<string, array<int, array<string, bool>>> $parameter_uses
     */
    private function __construct(
        private readonly array $dependencies,
        private readonly array $parameter_uses,
    ) {
    }

    /** @return Generator<int, self, mixed, void> */
    public static function collect(FileReferenceProvider $provider): Generator
    {
        $dependencies = [];
        $parameter_uses = [];
        $count = 0;

        foreach ($provider->getAllMethodDependencies() as $member => $callers) {
            foreach ($callers as $caller => $referenced) {
                $dependencies[$member][$caller] = $referenced;
                if (++$count === self::MAX_REFERENCES) {
                    yield new self($dependencies, []);
                    $dependencies = [];
                    $count = 0;
                }
            }
        }

        foreach ($provider->getAllMethodParamUses() as $method => $parameters) {
            foreach ($parameters as $offset => $callers) {
                foreach ($callers as $caller => $referenced) {
                    $parameter_uses[$method][$offset][$caller] = $referenced;
                    if (++$count === self::MAX_REFERENCES) {
                        yield new self($dependencies, $parameter_uses);
                        $dependencies = [];
                        $parameter_uses = [];
                        $count = 0;
                    }
                }
            }
        }

        if ($count !== 0) {
            yield new self($dependencies, $parameter_uses);
        }
    }

    public function mergeInto(FileReferenceProvider $provider): void
    {
        $provider->addMethodDependencies($this->dependencies);
        $provider->addMethodParamUses($this->parameter_uses);
    }
}
