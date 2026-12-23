<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use Psalm\FileManipulation;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\Scanner\DocblockParser;

use function preg_replace;
use function rtrim;
use function str_contains;
use function str_replace;
use function strlen;

/**
 * @internal
 */
final class ParamReplacementVisitor extends PhpParser\NodeVisitorAbstract
{
    /** @var list<FileManipulation> */
    private array $replacements = [];

    private bool $new_name_replaced = false;

    private bool $new_new_name_used = false;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $old_name,
        private readonly string $new_name,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\Expr\Variable) {
            if ($node->name === $this->old_name) {
                $this->replacements[] = new FileManipulation(
                    (int) $node->getAttribute('startFilePos') + 1,
                    (int) $node->getAttribute('endFilePos') + 1,
                    $this->new_name,
                );
            } elseif ($node->name === $this->new_name) {
                if ($this->new_new_name_used) {
                    $this->replacements = [];
                    return self::STOP_TRAVERSAL;
                }

                $this->replacements[] = new FileManipulation(
                    (int) $node->getAttribute('startFilePos') + 1,
                    (int) $node->getAttribute('endFilePos') + 1,
                    $this->new_name . '_new',
                );

                $this->new_name_replaced = true;
            } elseif ($node->name === $this->new_name . '_new') {
                if ($this->new_name_replaced) {
                    $this->replacements = [];
                    return self::STOP_TRAVERSAL;
                }

                $this->new_new_name_used = true;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassMethod
            && ($docblock = $node->getDocComment())
        ) {
            $parsed_docblock = DocblockParser::parse(
                $docblock->getText(),
                $docblock->getStartFilePos(),
            );

            $replaced = false;

            foreach (['param', 'psalm-param', 'phpstan-param', 'phan-param'] as $tag_name) {
                $param_tag = FunctionDocblockManipulator::findParamTag($parsed_docblock, $tag_name, $this->old_name);

                if ($param_tag !== null) {
                    $parsed_docblock->tags[$tag_name][$param_tag['offset']] = (string) preg_replace(
                        '/\$' . $this->old_name . '(?![\w\x80-\xff])/',
                        '$' . $this->new_name,
                        $parsed_docblock->tags[$tag_name][$param_tag['offset']],
                    );
                    $replaced = true;
                }
            }

            if ($replaced) {
                $new_docblock = rtrim($parsed_docblock->render($parsed_docblock->first_line_padding));

                $this->replacements[] = new FileManipulation(
                    $docblock->getStartFilePos(),
                    $docblock->getStartFilePos() + strlen($docblock->getText()),
                    str_contains($docblock->getText(), "\r\n")
                        ? str_replace("\n", "\r\n", $new_docblock)
                        : $new_docblock,
                    false,
                    false,
                );
            }
        }

        return null;
    }

    /**
     * @return list<FileManipulation>
     */
    public function getReplacements(): array
    {
        return $this->replacements;
    }
}
