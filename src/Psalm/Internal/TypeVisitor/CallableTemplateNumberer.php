<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Names the templates of the callable types in a type by the number of binders around them (`@0`, `@1`, ...), which
 * no template written has: types differing only in the names of those templates get the same id, whatever the order
 * of the members of their unions
 *
 * @internal
 */
final class CallableTemplateNumberer extends MutableTypeVisitor
{
    private bool $numbered = false;

    /**
     * The values of the literal strings, in the order of the type
     *
     * @var list<string>
     */
    private array $literal_strings = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly int $level = 0,
        private readonly ?TypeNode $numbered_callable = null,
    ) {
    }

    /**
     * @psalm-capabilities read-props
     */
    public function hasNumbered(): bool
    {
        return $this->numbered;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public function getLiteralStrings(): array
    {
        return $this->literal_strings;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TLiteralString) {
            $this->literal_strings[] = $type->value;

            return null;
        }

        if ((!$type instanceof TCallable && !$type instanceof TClosure)
            || $type->templates === null
            || $type === $this->numbered_callable
        ) {
            return null;
        }

        $this->numbered = true;
        $level = $this->level;
        $names = [];

        foreach ($type->templates as $template) {
            $names[$template->name] = '@' . $level++;
        }

        $type = CallableTemplates::rename($this->codebase, $type, $names, CallableTemplates::OWNER)[0];

        // the templates of a callable inside are numbered from the level below this one's, whatever its siblings
        $inner = new self($this->codebase, $level, $type);
        $inner->traverse($type);
        $this->literal_strings = [...$this->literal_strings, ...$inner->literal_strings];

        return self::DONT_TRAVERSE_CHILDREN;
    }
}
