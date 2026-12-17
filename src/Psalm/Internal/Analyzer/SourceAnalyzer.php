<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;
use PhpParser\Node;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Psalm\NodeTypeProvider;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
abstract class SourceAnalyzer implements StatementsSource
{
    protected SourceAnalyzer $source;

    /** The file of the source, kept here rather than asked of each source up to the file */
    protected string $file_path;

    protected string $file_name;

    /** @psalm-mutation-free */
    #[Override]
    public function getAliases(): Aliases
    {
        return $this->source->getAliases();
    }

    /**
     * @psalm-mutation-free
     * @return array<lowercase-string, string>
     */
    #[Override]
    public function getAliasedClassesFlipped(): array
    {
        return $this->source->getAliasedClassesFlipped();
    }

    /**
     * @psalm-mutation-free
     * @return array<string, string>
     */
    #[Override]
    public function getAliasedClassesFlippedReplaceable(): array
    {
        return $this->source->getAliasedClassesFlippedReplaceable();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFQCLN(): ?string
    {
        return $this->source->getFQCLN();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getClassName(): ?string
    {
        return $this->source->getClassName();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getParentFQCLN(): ?string
    {
        return $this->source->getParentFQCLN();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFileName(): string
    {
        return $this->file_name;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFilePath(): string
    {
        return $this->file_path;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFileName(): string
    {
        return $this->source->getRootFileName();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFilePath(): string
    {
        return $this->source->getRootFilePath();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function setRootFilePath(string $file_path, string $file_name): void
    {
        $this->source->setRootFilePath($file_path, $file_name);
    }

    /** @psalm-mutation-free */
    #[Override]
    public function hasParentFilePath(string $file_path): bool
    {
        return $this->source->hasParentFilePath($file_path);
    }

    /** @psalm-mutation-free */
    #[Override]
    public function hasAlreadyRequiredFilePath(string $file_path): bool
    {
        return $this->source->hasAlreadyRequiredFilePath($file_path);
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRequireNesting(): int
    {
        return $this->source->getRequireNesting();
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getSource(): StatementsSource
    {
        return $this->source;
    }

    /**
     * Get a list of suppressed issues
     *
     * @psalm-mutation-free
     * @return array<string>
     */
    #[Override]
    public function getSuppressedIssues(): array
    {
        return $this->source->getSuppressedIssues();
    }

    /**
     * @param array<array-key, string> $new_issues
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function addSuppressedIssues(array $new_issues): void
    {
        $this->source->addSuppressedIssues($new_issues);
    }

    /**
     * @param array<array-key, string> $new_issues
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function removeSuppressedIssues(array $new_issues): void
    {
        $this->source->removeSuppressedIssues($new_issues);
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getNamespace(): ?string
    {
        return $this->source->getNamespace();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function isStatic(): bool
    {
        return $this->source->isStatic();
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getCodebase(): Codebase
    {
        return $this->source->getCodebase();
    }

    /**
     * @psalm-mutation-free
     */
    public function getProjectAnalyzer(): ProjectAnalyzer
    {
        return $this->source->getProjectAnalyzer();
    }

    /**
     * @psalm-mutation-free
     */
    public function getFileAnalyzer(): FileAnalyzer
    {
        return $this->source->getFileAnalyzer();
    }

    /**
     * @psalm-mutation-free
     * @return array<string, array<string, Union>>|null
     */
    #[Override]
    public function getTemplateTypeMap(): ?array
    {
        return $this->source->getTemplateTypeMap();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getNodeTypeProvider(): NodeTypeProvider
    {
        return $this->source->getNodeTypeProvider();
    }

    /**
     * Creating a closure of a function-like (`f(...)`, `$o->m(...)`, `A::m(...)`) counts as running it for the
     * `<capabilityRestrictions>`, as creating a closure does (see ClosureAnalyzer): the closure may run anywhere.
     * Called only when the config restricts capabilities.
     *
     * @param string $receiver_class for a method a subclass may override, the class of the object, see
     *     signalMutationOnlyInferred()
     */
    public function signalCallableCreation(
        FunctionLikeStorage $callee,
        Node\Expr $node,
        string $receiver_class = '',
    ): void {
        $function_like_analyzer = $this instanceof FunctionLikeAnalyzer ? $this : $this->getSource();

        if ($function_like_analyzer instanceof FunctionLikeAnalyzer) {
            $function_like_analyzer->addCreatedCallable($node);
        }

        if ($callee->has_mutations_annotation) {
            // what it declares is a use here, for the restrictions only: the level inferred is that of a closure
            // created, which is not called
            if ($function_like_analyzer instanceof FunctionLikeAnalyzer
                && $function_like_analyzer->track_mutations
                && $function_like_analyzer->watched_capabilities !== Capabilities::NONE
            ) {
                $function_like_analyzer->recordCapabilityUse(
                    $this,
                    $callee->capabilities,
                    Capabilities::NONE,
                    $callee,
                    null,
                    false,
                    null,
                    $node,
                    null,
                );
            }

            return;
        }

        $this->signalMutationOnlyInferred(
            Capabilities::NONE,
            node: $node,
            overridable_callee: $callee,
            receiver_class: $receiver_class,
        );
    }

    /**
     * @param CapabilitySet $mutation_level
     * @param ?Node $node the code that needs the capabilities, which the `<capabilityRestrictions>` report
     * @param ?FunctionLikeStorage $overridable_callee a callee a subclass may override or implement
     * @param CapabilitySet $assumed_capabilities what is assumed of the code, not known: the restrictions ignore it
     * @param ?string $receiver_class the class of the object $overridable_callee is called on, whose subclasses may
     *     run another method: '' when the object is of exactly that class
     */
    #[Override]
    public function signalMutationOnlyInferred(
        int $mutation_level,
        ?FunctionLikeStorage $storage = null,
        bool $callee_internal_mutations_ok = false,
        ?string $callee_id = null,
        ?Node $node = null,
        ?string $what = null,
        ?FunctionLikeStorage $overridable_callee = null,
        int $assumed_capabilities = Capabilities::NONE,
        ?string $receiver_class = null,
    ): void {
        $src = $this instanceof FunctionLikeAnalyzer
            ? $this
            : $this->getSource();
        if ($src instanceof FunctionLikeAnalyzer && $src->track_mutations) {
            if ($src->storage === $storage) {
                // direct recursion
                return;
            }
            if ($src->storage instanceof MethodStorage
                && (
                    // Allow constructors to mutate (override immutability)
                    $src->storage->cased_name === '__construct'
                    
                    // ???
                    || $src->storage->mutation_free_assumed
                )
            ) {
                $mutation_level &= ~(Capabilities::WRITE_THIS_PROPS | Capabilities::WRITE_REFS);

                if ($mutation_level === Capabilities::NONE) {
                    return;
                }
            }

            if ($src->watched_capabilities !== Capabilities::NONE) {
                $src->recordCapabilityUse(
                    $this,
                    $mutation_level,
                    $assumed_capabilities,
                    $overridable_callee ?? $storage,
                    $overridable_callee !== null ? $receiver_class ?? '*' : null,
                    $callee_internal_mutations_ok,
                    $callee_id,
                    $node,
                    $what,
                );
            }

            if ($src->tracking_param_defaults) {
                // as below: only unannotated project function-likes are resolved later
                $default_callee_id = $storage !== null
                    && !$storage->has_mutations_annotation
                    && $storage->location !== null
                    && $src->getCodebase()->config->isInProjectDirs($storage->location->file_path)
                        ? $callee_id ?? CodeUseGraph::functionLikeNodeForStorage($storage)
                        : null;

                if ($default_callee_id !== null) {
                    $src->param_default_callees[$default_callee_id]
                        = ($src->param_default_callees[$default_callee_id] ?? true) && $callee_internal_mutations_ok;
                } else {
                    $src->param_default_intrinsic_capabilities |= $mutation_level;
                }

                return;
            }

            // the level known at this point, used for the types of closures
            $src->inferred_capabilities |= $mutation_level;

            if (!$src->signalling_by_ref_capture) {
                $src->inferred_capabilities_beyond_captures |= $mutation_level;
            }

            if ($storage !== null
                && !$storage->has_mutations_annotation
                && $storage->location !== null
                && $src->getCodebase()->config->isInProjectDirs($storage->location->file_path)
            ) {
                $callee_id ??= CodeUseGraph::functionLikeNodeForStorage($storage);

                if ($callee_id !== null) {
                    // the callee's own level is only known once it has been analysed:
                    // resolved after analysis, which also handles (mutual) recursion
                    $src->deferred_callees[$callee_id]
                        = ($src->deferred_callees[$callee_id] ?? true) && $callee_internal_mutations_ok;

                    return;
                }
            }

            $src->intrinsic_capabilities |= $mutation_level;

            if ($src->storage instanceof MethodStorage
                && $src->storage->defining_fqcln !== null
            ) {
                $src->getCodebase()->analyzer->addMutableClass(
                    $src->storage->defining_fqcln,
                    $src->intrinsic_capabilities,
                );
            }
        }
    }

    /**
     * @param CapabilitySet $mutation_level
     * @param non-empty-string $msg
     * @param class-string<CodeIssue> $class
     * @param CapabilitySet|null $inferred_mutation_level
     * @param ?FunctionLikeStorage $overridable_callee a callee a subclass may override or implement
     * @param CapabilitySet $assumed_capabilities what is assumed of the code, not known: the restrictions ignore it
     * @param ?string $receiver_class the class of the object $overridable_callee is called on, whose subclasses may
     *     run another method: '' when the object is of exactly that class
     */
    #[Override]
    public function signalMutation(
        int $mutation_level,
        Context $context,
        string $msg,
        string $class,
        Node $node,
        ?int $inferred_mutation_level = null,
        bool $overrideMsg = false,
        ?FunctionLikeStorage $storage = null,
        bool $callee_internal_mutations_ok = false,
        ?string $callee_id = null,
        ?FunctionLikeStorage $overridable_callee = null,
        int $assumed_capabilities = Capabilities::NONE,
        ?string $receiver_class = null,
    ): void {
        if ($context->inside_attribute || $context->inside_type_only_call) {
            return;
        }

        $this->signalMutationOnlyInferred(
            $inferred_mutation_level ?? $mutation_level,
            $storage,
            $callee_internal_mutations_ok,
            $callee_id,
            $node,
            $msg,
            $overridable_callee,
            $assumed_capabilities,
            $receiver_class,
        );

        if (!Capabilities::allowsAnyOf($context->capabilities, $mutation_level)

            // the initialization scan shouldn't report this issue
            && !$context->collect_initializations
        ) {
            $msg = $overrideMsg ? $msg : $context->getImpureMessage(
                $msg,
                $mutation_level,
            );
            IssueBuffer::maybeAdd(
                /** @psalm-suppress UnsafeInstantiation */
                new $class(
                    $msg,
                    new CodeLocation($this, $node),
                ),
                $this->getSuppressedIssues(),
            );
        }
    }
}
