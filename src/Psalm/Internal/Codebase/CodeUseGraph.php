<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Closure;
use LogicException;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_pop;
use function array_unique;
use function array_values;
use function hash;
use function ltrim;
use function str_contains;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * A directed graph of "uses" between code elements (classes, function-likes,
 * properties, class constants), used for dead code detection, for reference
 * lookups (language server, `--find-references-to`), for invalidating
 * cached analysis results in `--diff` mode, and to find the private methods
 * only running from the command line (see CliOutput::getCliOnlyMethods()).
 *
 * Every node is identified by a string of the form `<kind> <member>`.
 * An edge `A -> B` means "if A is alive, B is used by A".
 *
 * Usage is resolved by a reachability search from a set of root nodes
 * (the public API, top-level file code, free functions, which psalm never
 * reports as unused, and code outside of the project), so code that is only
 * referenced from other unused code (including cycles of otherwise
 * unreferenced code) is correctly reported as unused.
 *
 * @psalm-import-type MutationInfo from MutationLevelResolver
 * @psalm-import-type CapabilitySet from Capabilities
 * @internal
 */
final class CodeUseGraph
{
    public const PUBLIC_API = 'public-api';

    /** A regular use of the target: the target is used if the source is alive. */
    public const EDGE_USE = 'use';

    /**
     * A use from code that runs when a closure or a first-class callable is called, rather than where it is
     * created: like a regular use, but the target may run in any code the closure ends up in.
     */
    public const EDGE_ESCAPE = 'escape';

    /**
     * A write to a property: the property is not considered used (only
     * reads make a property used), but the edge is tracked for reference
     * lookups and cache invalidation.
     */
    public const EDGE_WRITE = 'write';

    /** From the "return value" node of a function-like to the function-like itself. */
    public const EDGE_RETURN = 'return';

    /** From a method to the class declaring it. */
    public const EDGE_METHOD = 'method';

    /** From the public API root node to a node. */
    public const EDGE_PUBLIC_API = 'public-api';

    /**
     * From an overridden parent or interface method (or its return value) to
     * the overriding method (or its return value): a call to the parent method
     * may end up in the overriding one, but only if the overriding class is
     * itself used, so these edges are only followed once the class of the
     * target is used.
     */
    public const EDGE_OVERRIDE = 'override';

    /**
     * From a class to a magic method PHP calls implicitly, without a call
     * Psalm can see (`__destruct`, `__serialize`, ...): the method is used
     * once its class is.
     */
    public const EDGE_IMPLICIT_CALL = 'implicit-call';

    /**
     * Edge types derived from the class storages rather than from the analysed
     * code: recomputed on every run instead of being cached.
     */
    public const STRUCTURAL_EDGES = [
        self::EDGE_PUBLIC_API => true,
        self::EDGE_OVERRIDE => true,
        self::EDGE_METHOD => true,
        self::EDGE_IMPLICIT_CALL => true,
    ];

    private const KIND_CLASS = 'class';
    private const KIND_FUNCTION_LIKE = 'func';
    private const KIND_RETURN = 'return';
    private const KIND_PROPERTY = 'property';
    private const KIND_CONSTANT = 'const';
    private const KIND_GLOBAL_CONSTANT = 'global-const';
    private const KIND_MISSING_METHOD = 'missing-method';
    private const KIND_MISSING_PROPERTY = 'missing-property';
    private const KIND_MISSING_CONSTANT = 'missing-constant';
    private const KIND_MISSING_CLASS = 'missing-class';
    private const KIND_USE_ALIAS = 'use-alias';
    private const KIND_FILE = 'file';

    /**
     * Node kinds whose member id (the part after the kind) is a class member id
     * in the same format used by the statement differ (`class::method`,
     * `class::$property`, `class::CONSTANT`, `use:Alias:filehash`).
     */
    private const MEMBER_KINDS = [
        self::KIND_FUNCTION_LIKE => true,
        self::KIND_RETURN => true,
        self::KIND_PROPERTY => true,
        self::KIND_CONSTANT => true,
        self::KIND_GLOBAL_CONSTANT => true,
        self::KIND_MISSING_METHOD => true,
        self::KIND_MISSING_PROPERTY => true,
        self::KIND_MISSING_CONSTANT => true,
        self::KIND_USE_ALIAS => true,
    ];

    /**
     * Forward edges: source node id => target node id => edge type
     *
     * @var array<string, array<string, string>>
     */
    private array $forward_edges = [];

    /**
     * Backward edges: target node id => source node id => edge type
     *
     * @var array<string, array<string, string>>
     */
    private array $backward_edges = [];

    /**
     * The file each source node was seen in, used to compute file-level
     * references in `--diff` mode and to prune stale edges.
     *
     * @var array<string, string>
     */
    private array $node_files = [];

    /**
     * Node id => location hash => location of the references to the node.
     * Only populated when $collect_locations is true.
     *
     * @var array<string, array<string, CodeLocation>>
     */
    private array $locations = [];

    /**
     * Source node => target node => location hash => true. This lets references
     * and their locations be removed together when a source is invalidated.
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $source_locations = [];

    /**
     * Target node => location hash => source node => true. A source location
     * can be shared by trait analyses, so it is retained until every source
     * that recorded it has been invalidated.
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $location_sources = [];

    /**
     * Set of used node ids, null until resolved.
     *
     * @var array<string, true>|null
     */
    private ?array $used = null;

    /**
     * Nodes that are not used, but are reachable from used code through a
     * potential call (e.g. a call with a dynamic method name). Disjoint from
     * $used, only meaningful once resolved.
     *
     * @var array<string, true>
     */
    private array $possibly_used = [];

    /**
     * Cached reverse index of $node_files (file => node ids), rebuilt on demand.
     *
     * @var array<string, array<string, true>>|null
     */
    private ?array $file_nodes = null;

    /**
     * Cached index of the nodes referencing any member of a class
     * (lowercase class name => node ids), rebuilt on demand.
     *
     * @var array<lowercase-string, array<string, true>>|null
     */
    private ?array $class_referencing_nodes = null;

    /**
     * The mutations performed by each analysed function-like and the
     * unannotated function-likes it calls, resolved by MutationLevelResolver.
     *
     * @var array<string, MutationInfo>
     */
    private array $mutation_info = [];

    /**
     * The node ids and class names of the mutation info merged from the workers and the cache, each kept once: they
     * are the keys of many arrays, which would otherwise each hold a copy
     *
     * @var array<string, string>
     */
    private array $interned = [];

    /**
     * The levels resolved from $mutation_info, see {@see self::getMutationLevels()}.
     *
     * @var array<string, CapabilitySet>|null
     */
    private ?array $mutation_levels = null;

    /** How many closures or first-class callables the code being analyzed is in (see enterEscapingCode()) */
    private int $escaping_code_depth = 0;

    /**
     * While edges aren't recorded, the nodes the edges to which still are: all CliOutput::getCliOnlyMethods() reads of
     * the graph
     *
     * @var array<string, true>|null
     */
    public ?array $recorded_targets = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public bool $collect_locations = false,
        /**
         * Whether edges (and their locations) are recorded. Only unused code detection, reference
         * lookups, the `--diff` file references and the taint analysis of what methods print read
         * them, not the mutation info.
         */
        public bool $record_edges = true,
    ) {
    }

    // Node ids

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-pure
     */
    public static function classNode(string $fq_class_name_lc): string
    {
        return self::KIND_CLASS . ' ' . $fq_class_name_lc;
    }

    /**
     * @param lowercase-string $function_id_lc a method id (`class::method`) or a function id
     * @psalm-pure
     */
    public static function functionLikeNode(string $function_id_lc): string
    {
        return self::KIND_FUNCTION_LIKE . ' ' . $function_id_lc;
    }

    /**
     * @param lowercase-string $function_id_lc
     * @psalm-pure
     */
    public static function functionLikeReturnNode(string $function_id_lc): string
    {
        return self::KIND_RETURN . ' ' . $function_id_lc;
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @param string $property_name the property name, without the leading `$`
     * @psalm-pure
     */
    public static function propertyNode(string $fq_class_name_lc, string $property_name): string
    {
        return self::KIND_PROPERTY . ' ' . $fq_class_name_lc . '::$' . $property_name;
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-pure
     */
    public static function classConstantNode(string $fq_class_name_lc, string $const_name): string
    {
        return self::KIND_CONSTANT . ' ' . $fq_class_name_lc . '::' . $const_name;
    }

    /**
     * A global or namespaced constant, whether declared or not.
     *
     * @psalm-pure
     */
    public static function constantNode(string $const_name): string
    {
        return self::KIND_GLOBAL_CONSTANT . ' ' . self::constantMemberId($const_name);
    }

    /**
     * The member id of a global or namespaced constant.
     *
     * The namespace of a constant is case-insensitive, its short name is not.
     *
     * @psalm-pure
     */
    public static function constantMemberId(string $const_name): string
    {
        $const_name = ltrim($const_name, '\\');
        $separator = strrpos($const_name, '\\');

        return $separator === false
            ? $const_name
            : strtolower(substr($const_name, 0, $separator)) . substr($const_name, $separator);
    }

    /**
     * @param lowercase-string $method_id_lc
     * @psalm-pure
     */
    public static function missingMethodNode(string $method_id_lc): string
    {
        return self::KIND_MISSING_METHOD . ' ' . $method_id_lc;
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @param string $property_name the property name, without the leading `$`
     * @psalm-pure
     */
    public static function missingPropertyNode(string $fq_class_name_lc, string $property_name): string
    {
        return self::KIND_MISSING_PROPERTY . ' ' . $fq_class_name_lc . '::$' . $property_name;
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-pure
     */
    public static function missingClassConstantNode(string $fq_class_name_lc, string $const_name): string
    {
        return self::KIND_MISSING_CONSTANT . ' ' . $fq_class_name_lc . '::' . $const_name;
    }

    /**
     * A class-like name that no class-like, class_alias() included, has
     *
     * @param lowercase-string $fq_class_name_lc
     * @psalm-pure
     */
    public static function missingClassNode(string $fq_class_name_lc): string
    {
        return self::KIND_MISSING_CLASS . ' ' . $fq_class_name_lc;
    }

    /**
     * The function-like node of a method or named function, from its storage.
     * Closures have no name: their node is derived from their closure id.
     *
     * @psalm-mutation-free
     */
    public static function functionLikeNodeForStorage(FunctionLikeStorage $storage): ?string
    {
        if ($storage instanceof MethodStorage) {
            if ($storage->defining_fqcln === null || $storage->cased_name === null) {
                return null;
            }

            return self::functionLikeNode(strtolower($storage->defining_fqcln . '::' . $storage->cased_name));
        }

        if ($storage->cased_name === null) {
            return null;
        }

        return self::functionLikeNode(strtolower($storage->cased_name));
    }

    /**
     * A node representing a `use` import alias in a given file: methods
     * referencing the alias get invalidated when the import changes.
     *
     * @psalm-pure
     */
    public static function useAliasNode(string $alias, string $file_path): string
    {
        return self::KIND_USE_ALIAS . ' use:' . $alias . ':' . hash('xxh3', $file_path);
    }

    /**
     * A node representing the top-level code of a file.
     *
     * @psalm-pure
     */
    public static function fileNode(string $file_path): string
    {
        return self::KIND_FILE . ' ' . $file_path;
    }

    /**
     * @psalm-pure
     */
    private static function getKind(string $node_id): string
    {
        $pos = strpos($node_id, ' ');

        return $pos === false ? $node_id : substr($node_id, 0, $pos);
    }

    /**
     * Returns the class member id (`class::member`) for nodes representing class
     * members, in the same format used by the statement differ, or null.
     *
     * @psalm-pure
     */
    public static function getMemberId(string $node_id): ?string
    {
        $pos = strpos($node_id, ' ');

        if ($pos === false) {
            return null;
        }

        if (!isset(self::MEMBER_KINDS[substr($node_id, 0, $pos)])) {
            return null;
        }

        return substr($node_id, $pos + 1);
    }

    /**
     * Returns the lowercase name of the class a node belongs to, or null for
     * nodes that don't belong to a class (files, free functions, roots).
     *
     * @return lowercase-string|null
     * @psalm-pure
     */
    public static function getOwnerClass(string $node_id): ?string
    {
        $pos = strpos($node_id, ' ');

        if ($pos === false) {
            return null;
        }

        $kind = substr($node_id, 0, $pos);
        $member = substr($node_id, $pos + 1);

        if ($kind === self::KIND_CLASS) {
            /** @var lowercase-string */
            return $member;
        }

        if ($kind === self::KIND_FILE || $kind === self::KIND_USE_ALIAS || !isset(self::MEMBER_KINDS[$kind])) {
            return null;
        }

        $separator = strpos($member, '::');

        if ($separator === false) {
            return null;
        }

        /** @var lowercase-string */
        return substr($member, 0, $separator);
    }

    /**
     * The lowercase id of the method or function of a function-like node, or null for other nodes
     *
     * @psalm-pure
     */
    public static function getFunctionLikeId(string $node_id): ?string
    {
        if (self::getKind($node_id) !== self::KIND_FUNCTION_LIKE) {
            return null;
        }

        return substr($node_id, strlen(self::KIND_FUNCTION_LIKE) + 1);
    }

    /**
     * The lowercase name of the class-like of a node of its class-level code, like an `extends` or the default of a
     * property, or null for other nodes
     *
     * @return lowercase-string|null
     * @psalm-pure
     */
    public static function getClassLevelNodeClass(string $node_id): ?string
    {
        if (self::getKind($node_id) !== self::KIND_CLASS) {
            return null;
        }

        /** @var lowercase-string */
        return substr($node_id, strlen(self::KIND_CLASS) + 1);
    }

    /**
     * Whether a node is a root of the usage search: a root is always alive.
     *
     * @param Closure[_](string): bool $is_external whether a node belongs to code outside of the project
     * @psalm-pure
     */
    private static function isRoot(string $node_id, Closure $is_external): bool
    {
        if ($node_id === self::PUBLIC_API) {
            return true;
        }

        $kind = self::getKind($node_id);

        if ($kind === self::KIND_FILE) {
            return true;
        }

        // Psalm never reports unused free functions, so they're entry points
        if ($kind === self::KIND_FUNCTION_LIKE && !str_contains($node_id, '::')) {
            return true;
        }

        return $is_external($node_id);
    }

    // Building

    /**
     * Records that $source_node uses $target_node.
     *
     * @psalm-external-mutation-free
     */
    public function addEdge(string $source_node, string $target_node, string $type = self::EDGE_USE): void
    {
        if (!$this->recordsEdgeTo($target_node) || $source_node === $target_node) {
            return;
        }

        if (isset($this->forward_edges[$source_node][$target_node])) {
            $existing_type = $this->forward_edges[$source_node][$target_node];

            // a write never downgrades a read, nor a use from a closure one from anywhere else
            if ($existing_type === $type
                || $type === self::EDGE_WRITE
                || ($type === self::EDGE_USE && $existing_type === self::EDGE_ESCAPE)
            ) {
                return;
            }
        }

        $this->forward_edges[$source_node][$target_node] = $type;
        $this->backward_edges[$target_node][$source_node] = $type;
        $this->used = null;
        $this->class_referencing_nodes = null;
    }

    /**
     * Whether any edges are recorded: all of them, or those CliOutput::getCliOnlyMethods() reads
     *
     * @psalm-mutation-free
     */
    public function recordsEdges(): bool
    {
        return $this->record_edges || $this->recorded_targets !== null;
    }

    /**
     * @psalm-mutation-free
     */
    private function recordsEdgeTo(string $target_node): bool
    {
        return $this->record_edges || isset($this->recorded_targets[$target_node]);
    }

    /**
     * Starts the analysis of code that runs when a closure or a first-class callable is called: until the matching
     * leaveEscapingCode(), the uses addReference() records are escapes (see EDGE_ESCAPE)
     *
     * @psalm-external-mutation-free
     */
    public function enterEscapingCode(): void
    {
        $this->escaping_code_depth++;
    }

    /** @psalm-external-mutation-free */
    public function leaveEscapingCode(): void
    {
        $this->escaping_code_depth--;
    }

    /**
     * Records a reference to $target_node from the code element described by
     * $context (the calling method or function, or the class for class-level
     * code), falling back to the top-level code of the file of $location
     * (or $file_path).
     *
     * Nothing is recorded if neither a usable context nor a file is known.
     *
     * @psalm-external-mutation-free
     */
    public function addReference(
        string $target_node,
        ?Context $context,
        ?CodeLocation $location = null,
        string $type = self::EDGE_USE,
        ?string $file_path = null,
    ): void {
        if (!$this->recordsEdgeTo($target_node)) {
            return;
        }

        $file_path = $location->file_path ?? $file_path;

        $calling_method_id = $context?->calling_method_id;
        $calling_function_id = $context?->calling_function_id;
        $self = $context?->self;

        if ($calling_method_id !== null) {
            $source_node = self::functionLikeNode($calling_method_id);
        } elseif ($calling_function_id !== null) {
            $source_node = self::functionLikeNode($calling_function_id);
        } elseif ($self !== null) {
            $source_node = self::classNode(strtolower($self));
        } elseif ($file_path !== null) {
            $source_node = self::fileNode($file_path);
        } else {
            return;
        }

        $this->addEdge(
            $source_node,
            $target_node,
            $type === self::EDGE_USE && $this->escaping_code_depth > 0 ? self::EDGE_ESCAPE : $type,
        );

        if ($file_path !== null) {
            $this->noteNodeFile($source_node, $file_path);
        }

        if ($location !== null && $this->collect_locations) {
            $location_hash = $location->getHash();
            $this->locations[$target_node][$location_hash] = $location;
            $this->source_locations[$source_node][$target_node][$location_hash] = true;
            $this->location_sources[$target_node][$location_hash][$source_node] = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function noteNodeFile(string $node_id, string $file_path): void
    {
        if (isset($this->node_files[$node_id])) {
            return;
        }

        $this->node_files[$node_id] = $file_path;

        if ($this->file_nodes !== null) {
            $this->file_nodes[$file_path][$node_id] = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function markAsPublicApi(string $node_id): void
    {
        $this->addEdge(self::PUBLIC_API, $node_id, self::EDGE_PUBLIC_API);
    }

    /**
     * Merges another graph (e.g. from a worker process) into this one.
     *
     * @psalm-external-mutation-free
     */
    public function addGraph(self $other): void
    {
        foreach ($other->forward_edges as $source_node => $targets) {
            foreach ($targets as $target_node => $type) {
                $this->addEdge($source_node, $target_node, $type);
            }
        }

        foreach ($other->node_files as $node_id => $file_path) {
            if (!isset($this->node_files[$node_id])) {
                $this->node_files[$node_id] = $file_path;

                if ($this->file_nodes !== null) {
                    $this->file_nodes[$file_path][$node_id] = true;
                }
            }
        }

        foreach ($other->source_locations as $source_node => $targets) {
            foreach ($targets as $target_node => $location_hashes) {
                foreach ($location_hashes as $location_hash => $_) {
                    $location = $other->locations[$target_node][$location_hash] ?? null;

                    if ($location === null) {
                        continue;
                    }

                    $this->locations[$target_node][$location_hash] = $location;
                    $this->source_locations[$source_node][$target_node][$location_hash] = true;
                    $this->location_sources[$target_node][$location_hash][$source_node] = true;
                }
            }
        }

        foreach ($other->mutation_info as $node_id => $info) {
            $this->addMutationInfo($this->intern($node_id), $this->internMutationInfo($info));
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function intern(string $string): string
    {
        return $this->interned[$string] ??= $string;
    }

    /**
     * @template T
     * @param array<string, T> $map
     * @return array<string, T>
     * @psalm-external-mutation-free
     */
    private function internKeys(array $map): array
    {
        $interned = [];

        foreach ($map as $key => $value) {
            $interned[$this->intern($key)] = $value;
        }

        return $interned;
    }

    /**
     * @param MutationInfo $info
     * @return MutationInfo
     * @psalm-external-mutation-free
     */
    private function internMutationInfo(array $info): array
    {
        $info['callees'] = $this->internKeys($info['callees']);
        $info['default_callees'] = $this->internKeys($info['default_callees']);

        if ($info['class'] !== null) {
            $info['class'] = $this->intern($info['class']);
        }

        if (!isset($info['restriction'])) {
            return $info;
        }

        $restriction = $info['restriction'];

        if (isset($restriction['enclosing'])) {
            $restriction['enclosing'] = $this->intern($restriction['enclosing']);
        }

        if (isset($restriction['virtual'])) {
            $restriction['virtual'] = $this->internKeys($restriction['virtual']);
        }

        if (isset($restriction['this_callees'])) {
            $restriction['this_callees'] = $this->internKeys($restriction['this_callees']);
        }

        if (isset($restriction['callee_sites'])) {
            $restriction['callee_sites'] = $this->internKeys($restriction['callee_sites']);
        }

        if (isset($restriction['global_receiver_sites'])) {
            $restriction['global_receiver_sites'] = $this->internKeys($restriction['global_receiver_sites']);
        }

        $info['restriction'] = $restriction;

        return $info;
    }

    /**
     * Moves the offsets the capability restrictions recorded for the function-likes of a file that changed, as the
     * issues of the methods that are not analysed again move (see Analyzer::shiftFileOffsets())
     *
     * @param array<int, array{int, int, int, int}> $diff_map
     * @psalm-external-mutation-free
     */
    public function shiftCapabilityRestrictionOffsets(string $file_path, array $diff_map): void
    {
        foreach ($this->mutation_info as $node_id => $info) {
            if (!isset($info['restriction']) || $info['file'] !== $file_path) {
                continue;
            }

            $restriction = $info['restriction'];

            if (isset($restriction['span'])) {
                $restriction['span'] = self::shiftSite($diff_map, $restriction['span']);
            }

            foreach ($restriction['uses'] ?? [] as $capability => [$start, $what]) {
                $restriction['uses'][$capability] = [$start + self::getOffsetShift($diff_map, $start), $what];
            }

            foreach ($restriction['callee_sites'] ?? [] as $callee_id => $site) {
                $restriction['callee_sites'][$callee_id] = self::shiftSite($diff_map, $site);
            }

            foreach ($restriction['global_receiver_sites'] ?? [] as $callee_id => $site) {
                $restriction['global_receiver_sites'][$callee_id] = self::shiftSite($diff_map, $site);
            }

            foreach ($restriction['receivers'] ?? [] as $receiver => $site) {
                $restriction['receivers'][$receiver] = self::shiftSite($diff_map, $site);
            }

            if (isset($restriction['suppressed'])) {
                $suppressed = [];

                foreach ($restriction['suppressed'] as $site => $suppressions) {
                    $suppressed[self::shiftSite($diff_map, $site)] = $suppressions;
                }

                $restriction['suppressed'] = $suppressed;
            }

            if (isset($restriction['unsuppressed'])) {
                $unsuppressed = [];

                foreach ($restriction['unsuppressed'] as $follow_up => $later_site) {
                    $unsuppressed[$follow_up] = self::shiftSite($diff_map, $later_site);
                }

                $restriction['unsuppressed'] = $unsuppressed;
            }

            $this->mutation_info[$node_id]['restriction'] = $restriction;
        }
    }

    /**
     * @param array<int, array{int, int, int, int}> $diff_map
     * @psalm-pure
     */
    private static function shiftSite(array $diff_map, int $site): int
    {
        return CapabilityRestrictionResolver::shiftSite(
            $site,
            self::getOffsetShift($diff_map, CapabilityRestrictionResolver::unpackSite($site)[0]),
        );
    }

    /**
     * @param array<int, array{int, int, int, int}> $diff_map
     * @psalm-pure
     */
    private static function getOffsetShift(array $diff_map, int $offset): int
    {
        foreach ($diff_map as [$from, $to, $file_offset]) {
            if ($offset >= $from && $offset <= $to) {
                return $file_offset;
            }
        }

        return 0;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function clear(): void
    {
        $this->forward_edges = [];
        $this->backward_edges = [];
        $this->node_files = [];
        $this->locations = [];
        $this->source_locations = [];
        $this->location_sources = [];
        $this->mutation_info = [];
        $this->mutation_levels = null;
        $this->used = null;
        $this->file_nodes = null;
        $this->class_referencing_nodes = null;
    }

    // Mutation levels

    /**
     * Records the mutations performed by an analysed function-like.
     *
     * @param MutationInfo $info
     * @psalm-external-mutation-free
     */
    public function addMutationInfo(string $node_id, array $info): void
    {
        $existing = $this->mutation_info[$node_id] ?? null;

        if ($existing !== null && $existing['fresh'] && !$info['fresh']) {
            return;
        }

        $this->mutation_info[$node_id] = $existing !== null && $existing['fresh']
            ? self::mergeMutationInfo($existing, $info)
            : $info;
        $this->mutation_levels = null;

        if (!$this->record_edges) {
            // stale info is pruned by file, which addReference() notes only while edges are recorded
            $this->noteNodeFile($node_id, $info['file']);
        }
    }

    /**
     * Two analyses of one function-like in the same run, e.g. of a trait method, analysed once per class using it,
     * whose methods its calls on `$this` may reach. Annotating it must suit all of them.
     *
     * @param MutationInfo $a
     * @param MutationInfo $b
     * @return MutationInfo
     * @psalm-pure
     */
    private static function mergeMutationInfo(array $a, array $b): array
    {
        $wildcards = $a['wildcards'] ?? null;

        foreach ($b['wildcards'] ?? [] as $param => $paths) {
            $wildcards[$param] = array_values(array_unique([...$wildcards[$param] ?? [], ...$paths]));
        }

        $restriction = [];

        if (isset($a['restriction'], $b['restriction'])) {
            $ra = $a['restriction'];
            $rb = $b['restriction'];
            // what is empty is left out, as when it is recorded
            $restriction = ['restriction' => array_filter([
                'checked' => $ra['checked'] ?? false,
                'span' => $ra['span'] ?? null,
                'declared' => $ra['declared'] ?? false,
                'enclosing' => $ra['enclosing'] ?? null,
                'uses' => ($ra['uses'] ?? []) + ($rb['uses'] ?? []),
                'virtual' => self::mergeCallees($ra['virtual'] ?? [], $rb['virtual'] ?? []),
                'receivers' => ($ra['receivers'] ?? []) + ($rb['receivers'] ?? []),
                'this_callees' => ($ra['this_callees'] ?? []) + ($rb['this_callees'] ?? []),
                'callee_sites' => ($ra['callee_sites'] ?? []) + ($rb['callee_sites'] ?? []),
                'global_receiver_sites' => ($ra['global_receiver_sites'] ?? []) + ($rb['global_receiver_sites'] ?? []),
                'suppressed' => ($ra['suppressed'] ?? []) + ($rb['suppressed'] ?? []),
                'unsuppressed' => ($ra['unsuppressed'] ?? []) + ($rb['unsuppressed'] ?? []),
            ])];
        }

        $levels = [];

        if (isset($a['intrinsic'], $b['intrinsic'])) {
            $levels = [
                'intrinsic' => $a['intrinsic'] | $b['intrinsic'],
                'allowed' => ($a['allowed'] ?? Capabilities::ALL) & ($b['allowed'] ?? Capabilities::ALL),
                'default_intrinsic' => ($a['default_intrinsic'] ?? Capabilities::NONE)
                    | ($b['default_intrinsic'] ?? Capabilities::NONE),
                'report' => ($a['report'] ?? false) && ($b['report'] ?? false),
            ];
        }

        return [
            'callees' => self::mergeCallees($a['callees'], $b['callees']),
            'default_callees' => self::mergeCallees($a['default_callees'], $b['default_callees']),
        ] + $levels + $restriction + ($wildcards !== null ? ['wildcards' => $wildcards] : []) + $a;
    }

    /**
     * @param array<string, bool> $a callee => whether its mutations of its own instance stay there
     * @param array<string, bool> $b
     * @return array<string, bool>
     * @psalm-pure
     */
    private static function mergeCallees(array $a, array $b): array
    {
        foreach ($b as $callee_id => $internal_mutations_ok) {
            $a[$callee_id] = $internal_mutations_ok && ($a[$callee_id] ?? true);
        }

        return $a;
    }

    /**
     * @return array<string, MutationInfo>
     * @psalm-mutation-free
     */
    public function getMutationInfo(): array
    {
        return $this->mutation_info;
    }

    /**
     * The final mutation level of every function-like with mutation info, resolved once
     * the whole codebase has been analysed and cached until the mutation info changes.
     *
     * @return array<string, CapabilitySet> node id => bitmask of {@see Capabilities} constants
     * @psalm-external-mutation-free
     */
    public function getMutationLevels(): array
    {
        return $this->mutation_levels ??= MutationLevelResolver::resolveLevels($this->mutation_info);
    }

    /**
     * Marks the mutation info of a function-like as coming from a previous
     * run, so that its issues are not reported again.
     *
     * @psalm-external-mutation-free
     */
    public function markMutationInfoStale(string $node_id): void
    {
        if (isset($this->mutation_info[$node_id])) {
            $this->mutation_info[$node_id]['fresh'] = false;
        }
    }

    // Resolution

    /**
     * Computes the set of used nodes: everything reachable from a root node
     * through non-write edges. Iterative, so cycles and deep graphs are fine.
     *
     * Then computes the set of possibly used nodes: what used code may reach
     * through the given potential calls, such as calls with a dynamic method
     * name, and isn't used otherwise. A method only reachable this way is not
     * used, as nothing is known to call it, but what it references shouldn't
     * be reported as definitely unused either.
     *
     * Must be called before isUsed(), and again after the graph changes.
     *
     * @param Closure[_](string): bool $is_external whether a node (with outgoing
     *        edges) belongs to code outside of the project, e.g. a vendor class
     *        or a caller made up by a plugin: such code is never reported as
     *        unused, so what it references is used.
     * @param array<string, array<string, array<string, true>>> $potential_calls
     *        source node => receiver class node => possible callee nodes. The
     *        callees are only reached once both the source and the receiver
     *        class are reached.
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function resolve(Closure $is_external, array $potential_calls = []): void
    {
        $used = [self::PUBLIC_API => true];
        $queue = [self::PUBLIC_API];

        foreach ($this->forward_edges as $node_id => $_) {
            if (!isset($used[$node_id]) && self::isRoot($node_id, $is_external)) {
                $used[$node_id] = true;
                $queue[] = $node_id;
            }
        }

        $deferred = [];

        $this->reach($used, [], $queue, $deferred, $is_external, []);

        $possibly_used = [];

        if ($potential_calls !== []) {
            // only the used nodes making potential calls have something new to reach
            $this->reach(
                $possibly_used,
                $used,
                array_keys(array_intersect_key($potential_calls, $used)),
                $deferred,
                $is_external,
                $potential_calls,
            );
        }

        $this->used = $used;
        $this->possibly_used = $possibly_used;
    }

    /**
     * Adds to $reached everything reachable from the queued nodes that isn't
     * in $known already.
     *
     * @param array<string, true> $reached
     * @param array<string, true> $known nodes reached by a previous pass
     * @param list<string> $queue
     * @param array<string, array<string, true>> $deferred nodes waiting for
     *        the class node they're keyed by to be reached, kept across passes
     * @param Closure[_](string): bool $is_external
     * @param array<string, array<string, array<string, true>>> $potential_calls
     * @psalm-capabilities read-props|write-refs
     */
    private function reach(
        array &$reached,
        array $known,
        array $queue,
        array &$deferred,
        Closure $is_external,
        array $potential_calls,
    ): void {
        while ($queue) {
            $node_id = array_pop($queue);

            /** @var array<string, true> */
            $targets = [];

            foreach ($potential_calls[$node_id] ?? [] as $class_node => $callees) {
                if (isset($known[$class_node]) || isset($reached[$class_node])) {
                    $targets += $callees;
                } else {
                    $deferred[$class_node] = ($deferred[$class_node] ?? []) + $callees;
                }
            }

            foreach ($this->forward_edges[$node_id] ?? [] as $target_node => $type) {
                if ($type === self::EDGE_WRITE || isset($known[$target_node]) || isset($reached[$target_node])) {
                    continue;
                }

                if ($type === self::EDGE_OVERRIDE) {
                    $owner_class = self::getOwnerClass($target_node);

                    // An override edge is normally only followed once the
                    // overriding class is known to be used, since a call to the
                    // parent only reaches the override when that class is
                    // actually instantiated. When the parent is external,
                    // though, external code holding the parent type can invoke
                    // the override on an instance it constructs itself, which
                    // Psalm cannot see — so the override (e.g. a plugin entry
                    // point implementing a vendor interface) must be treated as
                    // reachable regardless of any in-project instantiation.
                    if ($owner_class !== null && !$is_external($node_id)) {
                        $owner_node = self::classNode($owner_class);

                        if (!isset($known[$owner_node]) && !isset($reached[$owner_node])) {
                            $deferred[$owner_node][$target_node] = true;
                            continue;
                        }
                    }
                }

                $targets[$target_node] = true;
            }

            foreach ($targets as $target_node => $_) {
                if (isset($known[$target_node]) || isset($reached[$target_node])) {
                    continue;
                }

                $reached[$target_node] = true;
                $queue[] = $target_node;

                // a class that is now reached releases what was waiting for it
                foreach ($deferred[$target_node] ?? [] as $deferred_node => $_true) {
                    if (!isset($known[$deferred_node]) && !isset($reached[$deferred_node])) {
                        $reached[$deferred_node] = true;
                        $queue[] = $deferred_node;
                    }
                }

                unset($deferred[$target_node]);
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function isUsed(string $node_id): bool
    {
        if ($this->used === null) {
            throw new LogicException('The graph must be resolved before checking usage');
        }

        return isset($this->used[$node_id]);
    }

    /**
     * Whether a node is not used, but reachable from used code through a
     * potential call given to resolve().
     *
     * @psalm-mutation-free
     */
    public function isPossiblyUsed(string $node_id): bool
    {
        if ($this->used === null) {
            throw new LogicException('The graph must be resolved before checking usage');
        }

        return isset($this->possibly_used[$node_id]);
    }

    /**
     * Whether a node is referenced by other used or possibly used code, as
     * opposed to being merely alive as an entry point or through its own members.
     *
     * @psalm-mutation-free
     */
    public function isReferenced(string $node_id): bool
    {
        if ($this->used === null) {
            throw new LogicException('The graph must be resolved before checking usage');
        }

        foreach ($this->backward_edges[$node_id] ?? [] as $source_node => $type) {
            if (($type === self::EDGE_USE || $type === self::EDGE_ESCAPE || $type === self::EDGE_WRITE)
                && (isset($this->used[$source_node]) || isset($this->possibly_used[$source_node]))
                && self::getOwnerClass($source_node) !== self::getOwnerClass($node_id)
            ) {
                return true;
            }
        }

        return false;
    }

    // Queries

    /**
     * The nodes the nodes of $through reach, but that the rest of the code
     * doesn't: what is used from the entry points that $is_entry_point accepts
     * without going through a node of $through, or from a closure. Unlike
     * resolve(), this follows every use edge as soon as its source is reached,
     * and $potential_calls only from the rest of the code: a dynamic name in a
     * node of $through may call anything.
     *
     * @param array<string, true> $through
     * @param Closure[pure](string): bool $is_entry_point
     * @param array<string, array<string, array<string, true>>> $potential_calls as in resolve()
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getOnlyReachableThrough(array $through, Closure $is_entry_point, array $potential_calls): array
    {
        $outside = [];
        foreach ($this->forward_edges as $node_id => $_) {
            if (!isset($through[$node_id]) && $is_entry_point($node_id)) {
                $outside[$node_id] = true;
            }
        }

        foreach ($potential_calls as $node_id => $_) {
            if (!isset($through[$node_id]) && $is_entry_point($node_id)) {
                $outside[$node_id] = true;
            }
        }

        // a closure may be called anywhere
        foreach ($this->forward_edges as $targets) {
            foreach ($targets as $target_node => $type) {
                if ($type === self::EDGE_ESCAPE) {
                    $outside[$target_node] = true;
                }
            }
        }

        return array_diff_key(
            $this->reachAll($through, [], []),
            $this->reachAll($outside, $through, $potential_calls),
            $through,
        );
    }

    /**
     * Everything $from reaches through use edges, without going on from the nodes of $stop
     *
     * @param array<string, true> $from
     * @param array<string, true> $stop
     * @param array<string, array<string, array<string, true>>> $potential_calls
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private function reachAll(array $from, array $stop, array $potential_calls): array
    {
        $reached = $from;
        $queue = array_keys($from);

        while (($node_id = array_pop($queue)) !== null) {
            if (isset($stop[$node_id])) {
                continue;
            }

            $targets = [];
            foreach ($this->forward_edges[$node_id] ?? [] as $target_node => $type) {
                if ($type !== self::EDGE_WRITE) {
                    $targets[$target_node] = true;
                }
            }

            foreach ($potential_calls[$node_id] ?? [] as $callees) {
                $targets += $callees;
            }

            foreach ($targets as $target_node => $_) {
                if (!isset($reached[$target_node])) {
                    $reached[$target_node] = true;
                    $queue[] = $target_node;
                }
            }
        }

        return $reached;
    }

    /**
     * Returns the nodes referencing $node_id, optionally only through edges
     * of the given type (an escape is a use too).
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getReferencingNodes(string $node_id, ?string $type = null): array
    {
        $references = [];

        foreach ($this->backward_edges[$node_id] ?? [] as $source_node => $edge_type) {
            if ($type === null
                || $edge_type === $type
                || ($type === self::EDGE_USE && $edge_type === self::EDGE_ESCAPE)
            ) {
                $references[$source_node] = true;
            }
        }

        return $references;
    }

    /**
     * Returns only references made by code that is reachable from an entry point.
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getUsedReferencingNodes(string $node_id, ?string $type = null): array
    {
        if ($this->used === null) {
            throw new LogicException('The graph must be resolved before checking usage');
        }

        return array_intersect_key($this->getReferencingNodes($node_id, $type), $this->used);
    }

    /**
     * Returns only references made by code that is possibly used.
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getPossiblyUsedReferencingNodes(string $node_id, ?string $type = null): array
    {
        if ($this->used === null) {
            throw new LogicException('The graph must be resolved before checking usage');
        }

        return array_intersect_key($this->getReferencingNodes($node_id, $type), $this->possibly_used);
    }

    /**
     * @return array<string, CodeLocation>
     * @psalm-mutation-free
     */
    public function getReferenceLocations(string $node_id): array
    {
        return $this->locations[$node_id] ?? [];
    }

    /**
     * Target node id => referencing node id => true
     *
     * @return array<string, array<string, true>>
     * @psalm-mutation-free
     */
    public function getAllReferences(): array
    {
        $result = [];

        foreach ($this->backward_edges as $target_node => $sources) {
            foreach ($sources as $source_node => $_) {
                $result[$target_node][$source_node] = true;
            }
        }

        return $result;
    }

    /**
     * Returns, for each referenced class member id (in the statement differ
     * format), the ids of the function-likes referencing it. Used to find the
     * methods to re-analyse when a member changes.
     *
     * @return array<string, array<string, true>>
     * @psalm-mutation-free
     */
    public function getFunctionLikeReferencesToMembers(): array
    {
        $result = [];

        foreach ($this->backward_edges as $target_node => $sources) {
            $member_id = self::getMemberId($target_node);

            if ($member_id === null) {
                continue;
            }

            foreach ($sources as $source_node => $type) {
                if (($type === self::EDGE_USE || $type === self::EDGE_ESCAPE || $type === self::EDGE_WRITE)
                    && self::getKind($source_node) === self::KIND_FUNCTION_LIKE
                ) {
                    $result[$member_id][substr($source_node, 5)] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Returns the nodes referencing the given class or any of its members.
     * The file of a node is given by getNodeFile(); when unknown, it is the
     * file of the node's owner class, if any (see getOwnerClass()).
     *
     * @param lowercase-string $fq_class_name_lc
     * @return array<string, true>
     * @psalm-external-mutation-free
     */
    public function getNodesReferencingClass(string $fq_class_name_lc): array
    {
        if ($this->class_referencing_nodes === null) {
            $this->class_referencing_nodes = [];

            foreach ($this->backward_edges as $target_node => $sources) {
                $owner = self::getOwnerClass($target_node);

                if ($owner === null) {
                    continue;
                }

                foreach ($sources as $source_node => $_) {
                    $this->class_referencing_nodes[$owner][$source_node] = true;
                }
            }
        }

        return $this->class_referencing_nodes[$fq_class_name_lc] ?? [];
    }

    /**
     * Returns the file a node was seen in, if known.
     *
     * @psalm-mutation-free
     */
    public function getNodeFile(string $node_id): ?string
    {
        if (self::getKind($node_id) === self::KIND_FILE) {
            return substr($node_id, 5);
        }

        return $this->node_files[$node_id] ?? null;
    }

    // Invalidation (--diff mode)

    /**
     * Removes all the references made by a node, e.g. because the code it
     * represents is about to be re-analysed or was deleted.
     *
     * @psalm-external-mutation-free
     */
    public function removeReferencesFrom(string $node_id): void
    {
        foreach ($this->source_locations[$node_id] ?? [] as $target_node => $location_hashes) {
            foreach ($location_hashes as $location_hash => $_) {
                unset($this->location_sources[$target_node][$location_hash][$node_id]);

                if (!$this->location_sources[$target_node][$location_hash]) {
                    unset(
                        $this->location_sources[$target_node][$location_hash],
                        $this->locations[$target_node][$location_hash],
                    );
                }
            }

            if (!$this->location_sources[$target_node]) {
                unset($this->location_sources[$target_node], $this->locations[$target_node]);
            }
        }

        unset($this->source_locations[$node_id]);

        foreach ($this->forward_edges[$node_id] ?? [] as $target_node => $_) {
            unset($this->backward_edges[$target_node][$node_id]);

            if (!$this->backward_edges[$target_node]) {
                unset($this->backward_edges[$target_node]);
            }
        }

        if ($this->file_nodes !== null && isset($this->node_files[$node_id])) {
            $node_file = $this->node_files[$node_id];

            unset($this->file_nodes[$node_file][$node_id]);

            if (!($this->file_nodes[$node_file] ?? [])) {
                unset($this->file_nodes[$node_file]);
            }
        }

        unset(
            $this->forward_edges[$node_id],
            $this->node_files[$node_id],
            $this->mutation_info[$node_id],
        );
        $this->mutation_levels = null;
        $this->used = null;
        $this->class_referencing_nodes = null;
    }

    /**
     * Removes all the edges of the given types.
     *
     * @param array<string, true> $types
     * @psalm-external-mutation-free
     */
    public function removeEdgesOfTypes(array $types): void
    {
        foreach ($this->forward_edges as $source_node => $targets) {
            foreach ($targets as $target_node => $type) {
                if (!isset($types[$type])) {
                    continue;
                }

                unset(
                    $this->forward_edges[$source_node][$target_node],
                    $this->backward_edges[$target_node][$source_node],
                );

                if (!$this->backward_edges[$target_node]) {
                    unset($this->backward_edges[$target_node]);
                }
            }

            if (!$this->forward_edges[$source_node]) {
                unset($this->forward_edges[$source_node]);
            }
        }

        $this->used = null;
        $this->class_referencing_nodes = null;
    }

    /**
     * Removes all the references made by the nodes seen in a file, except the
     * nodes in $keep_nodes.
     *
     * @param array<string, true> $keep_nodes
     * @psalm-external-mutation-free
     */
    public function removeReferencesFromFile(string $file_path, array $keep_nodes = []): void
    {
        $this->removeReferencesFrom(self::fileNode($file_path));

        if ($this->file_nodes === null) {
            $this->file_nodes = [];

            foreach ($this->node_files as $node_id => $node_file) {
                $this->file_nodes[$node_file][$node_id] = true;
            }
        }

        foreach ($this->file_nodes[$file_path] ?? [] as $node_id => $_) {
            if (!isset($keep_nodes[$node_id])) {
                $this->removeReferencesFrom($node_id);
            }
        }
    }

    // Caching

    /**
     * @return array{
     *     edges: array<string, array<string, string>>,
     *     node_files: array<string, string>,
     *     mutation_info: array<string, MutationInfo>,
     *     edges_recorded: bool
     * }
     * @psalm-mutation-free
     */
    public function getCacheData(): array
    {
        $edges = [];

        // the edges to the recorded targets only are no use to a later run
        foreach ($this->record_edges ? $this->forward_edges : [] as $source_node => $targets) {
            foreach ($targets as $target_node => $type) {
                if (!isset(self::STRUCTURAL_EDGES[$type])) {
                    $edges[$source_node][$target_node] = $type;
                }
            }
        }

        $mutation_info = $this->mutation_info;

        foreach ($mutation_info as $node_id => $_) {
            $mutation_info[$node_id]['fresh'] = false;
        }

        return [
            'edges' => $edges,
            'node_files' => $this->node_files,
            'mutation_info' => $mutation_info,
            'edges_recorded' => $this->record_edges,
        ];
    }

    /**
     * Merges cached data produced by getCacheData() into the graph.
     *
     * @param array{
     *     edges: array<string, array<string, string>>,
     *     node_files: array<string, string>,
     *     mutation_info?: array<string, MutationInfo>,
     *     edges_recorded?: bool
     * } $data
     * @psalm-external-mutation-free
     */
    public function loadCacheData(array $data): void
    {
        if ($this->record_edges) {
            if ($this->forward_edges === []) {
                // cached edges are already deduplicated and never self-referencing
                $this->forward_edges = $data['edges'];

                foreach ($data['edges'] as $source_node => $targets) {
                    foreach ($targets as $target_node => $type) {
                        $this->backward_edges[$target_node][$source_node] = $type;
                    }
                }

                $this->used = null;
                $this->class_referencing_nodes = null;
            } else {
                foreach ($data['edges'] as $source_node => $targets) {
                    foreach ($targets as $target_node => $type) {
                        $this->addEdge($source_node, $target_node, $type);
                    }
                }
            }
        }

        foreach ($data['node_files'] as $node_id => $file_path) {
            if (!isset($this->node_files[$node_id])) {
                $this->node_files[$node_id] = $file_path;

                if ($this->file_nodes !== null) {
                    $this->file_nodes[$file_path][$node_id] = true;
                }
            }
        }

        foreach ($data['mutation_info'] ?? [] as $node_id => $info) {
            if (!isset($this->mutation_info[$node_id])) {
                $this->mutation_info[$this->intern($node_id)] = $this->internMutationInfo($info);
            }
        }

        $this->mutation_levels = null;
    }
}
