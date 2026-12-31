<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Codebase\Scanner;
use Psalm\Storage\FileStorage;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

use function strtolower;

/**
 * @internal
 */
final class TypeScanner extends TypeVisitor
{
    /**
     * @param array<string, mixed> $phantom_classes
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Scanner $scanner,
        private readonly ?FileStorage $file_storage,
        private readonly array $phantom_classes,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNamedObject) {
            if (!isset($this->phantom_classes[$type->value])
                && !isset($this->phantom_classes[strtolower($type->value)])
            ) {
                $this->queue($type->value, $type->from_docblock);
            }
        } elseif ($type instanceof TClassConstant) {
            $this->queue($type->fq_classlike_name, $type->from_docblock);
        } elseif ($type instanceof TLiteralClassString) {
            $this->queue($type->value, $type->from_docblock);
        }

        return null;
    }

    private function queue(string $fq_classlike_name, bool $from_docblock): void
    {
        $this->scanner->queueClassLikeForScanning(
            $fq_classlike_name,
            false,
            !$from_docblock,
            $this->phantom_classes,
        );

        if ($this->file_storage) {
            $this->file_storage->referenced_classlikes[strtolower($fq_classlike_name)] = $fq_classlike_name;
        }
    }
}
