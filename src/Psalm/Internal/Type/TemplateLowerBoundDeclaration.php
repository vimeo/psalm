<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Internal\Type\Comparator\LowerBoundProof;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\Union;

use function array_key_first;
use function reset;

/**
 * The declaration of a template's lower bound (`@template T super Cat`), as {@see TemplateDefaults} is of its default
 *
 * @internal
 */
final class TemplateLowerBoundDeclaration
{
    /**
     * Parses the lower bounds of a declaration's templates, and returns an issue for each one it drops: an empty or
     * invalid one, or one naming a template of the same declaration (`T super U`, `T super T`), which is not
     * supported. A template whose upper bound names a template of the same declaration can't have a lower bound
     * either. A lower bound may name the templates of the scope (a method's class).
     *
     * @param list<TemplateTag> $templates
     * @param array<string, non-empty-array<string, Union>> $template_types the templates of the declaration
     * @param array<string, array<string, Union>> $scope_template_types the templates the lower bounds may name
     * @param array<string, TypeAlias> $type_aliases
     * @return array{array<string, Union>, list<InvalidDocblock>}
     */
    public static function parse(
        array $templates,
        array $template_types,
        array $scope_template_types,
        Aliases $aliases,
        array $type_aliases,
        ?string $self_fqcln,
        ?string $parent_fqcln,
        CodeLocation $location,
        string $owner,
        TypeScanner $type_scanner,
    ): array {
        $lower_bounds = [];
        $issues = [];

        foreach ($templates as $template) {
            $template_name = $template->name;
            $type_map = $template_types[$template_name] ?? null;

            if ($template->lower_bound === null || $type_map === null) {
                continue;
            }

            $tag_location = $location->setCommentLine($template->line_number);
            $lower_bound = TemplateDefaults::parseTagType(
                ['lower bound', 'super'],
                $template_name,
                $template->lower_bound,
                $tag_location,
                $owner,
                $aliases,
                $scope_template_types,
                $type_aliases,
                $self_fqcln,
                $parent_fqcln,
                $type_scanner,
            );

            if ($lower_bound instanceof InvalidDocblock) {
                $issues[] = $lower_bound;

                continue;
            }

            $defining_id = array_key_first($type_map);

            foreach ([$lower_bound, reset($type_map)] as $i => $bound) {
                foreach (TemplateDefaults::getUsedTemplates($bound) as $used_template) {
                    if ($used_template->defining_class === $defining_id) {
                        $issues[] = new InvalidDocblock(
                            ($i === 0
                                ? 'Lower bound of template ' . $template_name
                                : 'Upper bound of template ' . $template_name . ', which has a lower bound,')
                                . ' references template ' . $used_template->param_name
                                . ' of the same declaration, which is not supported, in docblock for ' . $owner,
                            $tag_location,
                        );

                        continue 3;
                    }
                }
            }

            $lower_bounds[$template_name] = $lower_bound->setFromDocblock();
        }

        return [$lower_bounds, $issues];
    }

    /**
     * Reports the lower bounds of a declaration that are no valid types, name a class template where its variance
     * forbids it, or are outside the upper bound or the default of their template
     *
     * @param array<string> $suppressed_issues
     */
    public static function check(
        StatementsSource $source,
        ClassLikeStorage|FunctionLikeStorage $storage,
        ?string $self_class,
        ?string $parent_class,
        string $owner,
        array $suppressed_issues,
    ): void {
        if ($storage->location === null) {
            return;
        }

        $codebase = $source->getCodebase();

        $holder = $storage instanceof FunctionLikeStorage ? $storage->details : $storage;

        foreach ($holder?->type_template_lower_bounds ?? [] as $template_name => $lower_bound) {
            $type_checker = new TypeChecker(
                $source,
                $storage->location,
                $suppressed_issues,
                [],
                false,
                false,
                $storage instanceof MethodStorage ? TemplateVariance::Covariant : null,
            );

            if (!$type_checker->check($lower_bound)) {
                continue;
            }

            $limits = [
                'bound' => isset($storage->template_types[$template_name])
                    ? reset($storage->template_types[$template_name])
                    : null,
                'default' => $holder?->template_defaults[$template_name] ?? null,
            ];
            $lower_bound = TypeExpander::expandUnion($codebase, $lower_bound, $self_class, $self_class, $parent_class);

            foreach ($limits as $kind => $limit) {
                if ($limit === null) {
                    continue;
                }

                $limit = TypeExpander::expandUnion($codebase, $limit, $self_class, $self_class, $parent_class);

                if (!LowerBoundProof::isContainedBy($codebase, $lower_bound, $limit)) {
                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            'The lower bound ' . $lower_bound->getId() . ' of template ' . $template_name
                                . ' is not within its ' . $kind . ' ' . $limit->getId() . ' in docblock for ' . $owner,
                            $storage->location,
                        ),
                        $suppressed_issues,
                    );

                    break;
                }
            }
        }
    }
}
