<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Issue\RestrictedCapability;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;

use function array_filter;
use function array_keys;
use function array_values;
use function implode;
use function ksort;
use function min;
use function sort;
use function str_ends_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function usort;

/**
 * Checks the calls of the code the `<capabilityRestrictions>` of the config restrict, once the whole codebase has been
 * analysed: a function-like without a purity annotation in a restricted file may not call code that uses a capability
 * the restriction forbids. Its own uses are reported during its analysis, see
 * FunctionLikeAnalyzer::recordCapabilityUse().
 *
 * A function-like of a restricted file answers for what its file forbids: its callers are not charged for it again.
 *
 * Everything is read from the mutation info of the code use graph, which is cached with it, so a run that analyses
 * only a callee again finds the same issues as a run that analyses everything. The issues are added after the issues
 * of the run went to the cache, and never come from it.
 *
 * @psalm-import-type CapabilitySet from Capabilities
 * @psalm-import-type MutationInfo from MutationLevelResolver
 * @internal
 */
final class CapabilityRestrictionResolver
{
    private const INTERNAL_MUTATIONS_OK = 1;
    private const VIRTUAL = 2;

    /** The bits of a packed call site that hold its length */
    private const SITE_LENGTH_BITS = 24;

    /** @var array<string, string> */
    private array $contents = [];

    /**
     * What methods write of their own object, through the methods they call on it: global state when the object is,
     * see findUses()
     *
     * @var array<string, array{string, string, bool}|false>
     */
    private array $instance_uses = [];

    /**
     * @param array<string, MutationInfo> $infos
     * @param array<string, array<string, list<lowercase-string>>> $overriders method => the methods that run in its
     *     place => the classes they run for
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly array $infos,
        private readonly array $overriders,
    ) {
    }

    public static function resolve(Codebase $codebase): void
    {
        $config = $codebase->config;
        $infos = $codebase->code_use_graph->getMutationInfo();

        /** @var array<string, CapabilitySet> what the file of each function-like forbids, when it does */
        $forbidden = [];

        /** @var array<string, array<string, int>> callee => caller => flags */
        $callers = [];

        /** @var array<string, array<string, int>> callee => caller calling it on `$this` => flags */
        $this_callers = [];

        foreach ($infos as $node => $info) {
            if (!isset($info['restriction'])) {
                continue;
            }

            $file_forbidden = $config->getForbiddenCapabilities($info['file']);

            if ($file_forbidden !== Capabilities::NONE) {
                $forbidden[$node] = $file_forbidden;
            }

            // one with a declaration is charged what it declares, not what it calls
            if ($info['restriction']['declared'] ?? false) {
                continue;
            }

            foreach (self::getEdges($info) as $callee => $flags) {
                $callers[$callee][$node] = $flags;

                if (isset($info['restriction']['this_callees'][$callee])) {
                    $this_callers[$callee][$node] = $flags;
                }
            }
        }

        if ($forbidden === []) {
            return;
        }

        [$overridden, $overriders] = self::getOverrides($codebase, $infos);

        $resolver = new self($codebase, $infos, $overriders);

        /** @var array<string, array{string, string}> a call on global state of a method that writes its object */
        $handoffs = [];

        if (($config->restricted_capabilities & Capabilities::WRITE_GLOBALS) !== Capabilities::NONE) {
            $resolver->instance_uses = $resolver->findUses(
                [],
                $this_callers,
                $overridden,
                Capabilities::WRITE_THIS_PROPS,
            );
            $handoffs = $resolver->findHandoffs();
        }

        /** @var array<int, array<string, array{string, string, bool}|false>> */
        $uses = [];

        // the lowest bit of the capabilities left, one by one
        for ($left = $config->restricted_capabilities; $left !== 0; $left &= $left - 1) {
            $capability = $left & -$left;
            $uses[$capability] = $resolver->findUses(
                $forbidden,
                $callers,
                $overridden,
                $capability,
                ($capability & Capabilities::WRITE_GLOBALS) !== 0 ? $handoffs : [],
            );
        }

        ksort($forbidden);

        foreach ($forbidden as $node => $file_forbidden) {
            $resolver->checkCalls($node, $file_forbidden, $forbidden, $uses);
        }
    }

    /**
     * The function-likes that call a method on global state that writes its own object, which writes global state:
     * the method called and the one that writes
     *
     * @return array<string, array{string, string}>
     * @psalm-mutation-free
     */
    private function findHandoffs(): array
    {
        $handoffs = [];

        foreach ($this->infos as $node => $info) {
            $restriction = $info['restriction'] ?? null;

            if ($restriction === null || ($restriction['declared'] ?? false)) {
                continue;
            }

            foreach ($restriction['global_receiver_sites'] ?? [] as $callee => $_) {
                foreach ($this->getCandidates($restriction, $callee, self::VIRTUAL) as $candidate => $_site) {
                    if (isset($this->instance_uses[$candidate])) {
                        $handoffs[$node] ??= [$candidate, $callee];

                        break;
                    }
                }
            }
        }

        return $handoffs;
    }

    /**
     * Reports the calls of a restricted function-like without an annotation that reach a use of what its file forbids
     *
     * @param CapabilitySet $file_forbidden
     * @param array<string, CapabilitySet> $forbidden
     * @param array<int, array<string, array{string, string, bool}|false>> $uses
     */
    private function checkCalls(
        string $node,
        int $file_forbidden,
        array $forbidden,
        array $uses,
    ): void {
        $info = $this->infos[$node];
        $restriction = $info['restriction'] ?? null;

        if ($restriction === null || !($restriction['checked'] ?? false)) {
            return;
        }

        $edges = self::getEdges($info);
        ksort($edges);

        /** @var list<array{int, int, CapabilitySet, string, array<array-key, string>}> */
        $issues = [];

        foreach ($edges as $callee => $flags) {
            $candidates = $this->getCandidates($restriction, $callee, $flags);
            $callee_site = isset($restriction['callee_sites'][$callee])
                ? [[$restriction['callee_sites'][$callee], 'c ' . $callee]]
                : null;

            /** @var array<string, array{CapabilitySet, ?non-empty-list<array{int, string}>}> explanation => what, where */
            $explained = [];

            foreach ($uses as $capability => $capability_uses) {
                if (($file_forbidden & $capability) === 0
                    || (($flags & self::INTERNAL_MUTATIONS_OK) !== 0
                        && ($capability & Capabilities::RECEIVER_LOCAL) !== 0)
                ) {
                    continue;
                }

                foreach ($candidates as $candidate => $site) {
                    if (isset($capability_uses[$candidate])
                        && (($forbidden[$candidate] ?? Capabilities::NONE) & $capability) === 0
                    ) {
                        $explanation = $this->explain($capability_uses, $capability, $callee, $candidate);
                        $explained[$explanation] = [
                            ($explained[$explanation][0] ?? Capabilities::NONE) | ($file_forbidden & $capability),
                            $site ?? $callee_site,
                        ];

                        break;
                    }
                }
            }

            // a method called on global state writes it when it writes its own object; the caller answers for that
            $global_site = $restriction['global_receiver_sites'][$callee] ?? null;

            if ($global_site !== null && ($file_forbidden & Capabilities::WRITE_GLOBALS) !== Capabilities::NONE) {
                foreach ($candidates as $candidate => $_) {
                    if (isset($this->instance_uses[$candidate])) {
                        $explanation = $this->explain(
                            $this->instance_uses,
                            Capabilities::WRITE_THIS_PROPS,
                            $callee,
                            $candidate,
                        ) . ', and the object is global state';
                        $explained[$explanation] = [
                            $file_forbidden & Capabilities::WRITE_GLOBALS,
                            [[$global_site, 'g ' . $callee]],
                        ];

                        break;
                    }
                }
            }

            foreach ($explained as $explanation => [$used, $site]) {
                if ($site === null) {
                    [$start, $end] = self::unpackSite($restriction['span'] ?? 0);
                    $issues[] = [
                        $start,
                        $end,
                        $used,
                        $explanation,
                        $info['suppressed_issues'],
                    ];

                    continue;
                }

                foreach (self::getReportSites($site, $restriction) as $call_site) {
                    [$start, $end] = self::unpackSite($call_site);
                    $issues[] = [
                        $start,
                        $end,
                        $used,
                        $explanation,
                        $restriction['suppressed'][$call_site] ?? $info['suppressed_issues'],
                    ];
                }
            }
        }

        usort($issues, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $file_path = $info['file'];
        $name = $this->getName($node);
        $written = $this->codebase->config->describeCapabilityRestriction($file_path);

        foreach ($issues as [$start, $end, $used, $explanation, $suppressed_issues]) {
            IssueBuffer::maybeAdd(
                new RestrictedCapability(
                    self::getMessage($name, $used, $explanation, $written),
                    new Raw(
                        $this->getContents($file_path),
                        $file_path,
                        $this->codebase->config->shortenFileName($file_path),
                        $start,
                        $end,
                    ),
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * The methods that may run where a function-like calls another: the one called, and for a method an object may
     * override, the overrides and implementations of the classes the object may be of, each with the call that may
     * run it and the key of its kind (null for the one called)
     *
     * @param array{receivers?: array<string, int>, ...} $restriction
     * @return array<string, ?non-empty-list<array{int, string}>>
     * @psalm-mutation-free
     */
    private function getCandidates(array $restriction, string $callee, int $flags): array
    {
        $candidates = [$callee => null];

        if (($flags & self::VIRTUAL) === 0) {
            return $candidates;
        }

        foreach ($this->overriders[$callee] ?? [] as $method => $_) {
            $site = $this->getDispatchSite($restriction['receivers'] ?? [], $callee, $method);

            if ($site !== null) {
                $candidates[$method] ??= $site;
            }
        }

        return $candidates;
    }

    /**
     * Where a call of a method may run an override or implementation of it: the first call on each kind of object that
     * may be of a class it runs for, with its key among the receivers (see FunctionLikeAnalyzer::$unsuppressed_sites)
     *
     * @param array<string, int> $receivers the classes of the objects the methods of a function-like are called on,
     *     see FunctionLikeAnalyzer::$receiver_classes
     * @return ?non-empty-list<array{int, string}>
     * @psalm-mutation-free
     */
    private function getDispatchSite(array $receivers, string $method, string $overrider): ?array
    {
        $provider = $this->codebase->classlike_storage_provider;
        $suffix = ' ' . $method;
        $sites = [];

        // an object of exactly its class ('') runs no other method
        foreach ($receivers as $receiver_method => $site) {
            if (!str_ends_with($receiver_method, $suffix)) {
                continue;
            }

            $receiver = substr($receiver_method, 0, -strlen($suffix));

            foreach ($this->overriders[$method][$overrider] ?? [] as $class) {
                if ($receiver === '*'
                    || $class === $receiver
                    || ($provider->has($class)
                        && (isset($provider->get($class)->parent_classes[$receiver])
                            || isset($provider->get($class)->class_implements[$receiver])))
                ) {
                    $sites[] = [$site, 'r ' . $receiver_method];

                    break;
                }
            }
        }

        return $sites !== [] ? $sites : null;
    }

    /**
     * The calls an issue is reported at: the first one a suppression covers, for the suppression to be used, and the
     * first one none covers, among the first calls of each kind and those after them (see
     * FunctionLikeAnalyzer::$unsuppressed_sites)
     *
     * @param non-empty-list<array{int, string}> $sites
     * @param array{suppressed?: array<int, array<array-key, string>>, unsuppressed?: array<string, int>, ...}
     *     $restriction
     * @return list<int>
     * @psalm-pure
     */
    private static function getReportSites(array $sites, array $restriction): array
    {
        $suppressed = null;
        $unsuppressed = null;

        foreach ($sites as [$site, $key]) {
            if (isset($restriction['suppressed'][$site])) {
                $suppressed = min($suppressed ?? $site, $site);
                $site = $restriction['unsuppressed'][$key] ?? null;

                if ($site === null) {
                    continue;
                }
            }

            $unsuppressed = min($unsuppressed ?? $site, $site);
        }

        return array_values(array_filter([$suppressed, $unsuppressed], static fn(?int $site): bool => $site !== null));
    }

    /**
     * The message of a RestrictedCapability issue: `<subject> <verb> <capabilities><how>`, and the restriction
     *
     * @param CapabilitySet $capabilities
     * @psalm-pure
     */
    public static function getMessage(
        string $subject,
        int $capabilities,
        string $how,
        string $restriction,
        string $verb = 'needs',
    ): string {
        // write-globals without write-caches is what forbidding write-globals forbids
        if (($capabilities & Capabilities::WRITE_OTHER_GLOBALS) !== 0) {
            $capabilities |= Capabilities::WRITE_GLOBALS;
        }

        return $subject . ' ' . $verb . ' ' . Capabilities::toString($capabilities) . $how
            . ', but psalm.xml restricts this file to ' . $restriction;
    }

    /**
     * @psalm-pure
     */
    public static function getFunctionLikeName(?string $class, string $cased_name): string
    {
        return ($class !== null ? $class . '::' : '') . $cased_name . ($cased_name === '{closure}' ? '' : '()');
    }

    /**
     * The offsets of a call, in one int
     *
     * @psalm-pure
     */
    public static function packSite(int $start, int $end): int
    {
        return ($start << self::SITE_LENGTH_BITS) | min($end - $start, (1 << self::SITE_LENGTH_BITS) - 1);
    }

    /**
     * @return array{int, int}
     * @psalm-pure
     */
    public static function unpackSite(int $site): array
    {
        $start = $site >> self::SITE_LENGTH_BITS;

        return [$start, $start + ($site & ((1 << self::SITE_LENGTH_BITS) - 1))];
    }

    /**
     * @psalm-pure
     */
    public static function shiftSite(int $site, int $offset): int
    {
        return $site + ($offset << self::SITE_LENGTH_BITS);
    }

    /**
     * The function-likes known to use a capability, each with the function-like it calls that uses it, the method it
     * names there, which that one may override, and whether it calls it on global state, which the method writes as
     * its own object (see findHandoffs()); or false when it uses it itself. Those nearest to a use are found first,
     * and by name among them, so that the explanations are the shortest ones and don't depend on the order of the
     * analysis.
     *
     * @param array<string, CapabilitySet> $forbidden
     * @param array<string, array<string, int>> $callers
     * @param array<string, array<string, true>> $overridden
     * @param array<string, array{string, string}> $handoffs
     * @return array<string, array{string, string, bool}|false>
     * @psalm-mutation-free
     */
    private function findUses(
        array $forbidden,
        array $callers,
        array $overridden,
        int $capability,
        array $handoffs = [],
    ): array {
        $uses = [];
        $nodes = [];

        foreach ($this->infos as $node => $info) {
            if (isset($info['restriction']['uses'][$capability])) {
                $uses[$node] = false;
                $nodes[] = $node;
            }
        }

        foreach ($handoffs as $node => [$writer, $callee]) {
            if (!isset($uses[$node])) {
                $uses[$node] = [$writer, $callee, true];
                $nodes[] = $node;
            }
        }

        sort($nodes);

        $receiver_local = ($capability & Capabilities::RECEIVER_LOCAL) !== 0;

        while ($nodes) {
            $found = [];

            foreach ($nodes as $node) {
                // a function-like of a restricted file answers for it there
                if ((($forbidden[$node] ?? Capabilities::NONE) & $capability) !== 0) {
                    continue;
                }

                foreach ($callers[$node] ?? [] as $caller => $flags) {
                    if (!isset($uses[$caller])
                        && !($receiver_local && ($flags & self::INTERNAL_MUTATIONS_OK) !== 0)
                    ) {
                        $uses[$caller] = [$node, $node, false];
                        $found[$caller] = true;
                    }
                }

                foreach ($overridden[$node] ?? [] as $overridden_node => $_) {
                    foreach ($callers[$overridden_node] ?? [] as $caller => $flags) {
                        if (!isset($uses[$caller])
                            && ($flags & self::VIRTUAL) !== 0
                            && !($receiver_local && ($flags & self::INTERNAL_MUTATIONS_OK) !== 0)
                            && $this->getDispatchSite(
                                $this->infos[$caller]['restriction']['receivers'] ?? [],
                                $overridden_node,
                                $node,
                            ) !== null
                        ) {
                            $uses[$caller] = [$node, $overridden_node, false];
                            $found[$caller] = true;
                        }
                    }
                }
            }

            ksort($found);
            $nodes = array_keys($found);
        }

        return $uses;
    }

    /**
     * Which method runs in place of which, from the classes of the project: the class storages of every run have them,
     * the code of the classes that are not analysed again included
     *
     * @param array<string, MutationInfo> $infos
     * @return array{array<string, array<string, true>>, array<string, array<string, list<lowercase-string>>>} method
     *     => the methods it overrides or implements, and method => the methods that run in its place => for which
     *     classes
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getOverrides(Codebase $codebase, array $infos): array
    {
        $config = $codebase->config;
        $overridden = [];
        $overriders = [];

        foreach ($codebase->classlike_storage_provider::getAll() as $storage) {
            if ($storage->abstract
                || $storage->is_interface
                || $storage->is_trait
                || $storage->location === null
                || !$config->isInProjectDirs($storage->location->file_path)
                // its objects don't exist where the restricted code runs, whatever methods it inherits
                || !$config->followsCapabilitiesInPath($storage->location->file_path)
            ) {
                continue;
            }

            foreach ($storage->overridden_method_ids as $method_name => $overridden_method_ids) {
                $declaring_method_id = $storage->declaring_method_ids[$method_name] ?? null;

                if ($declaring_method_id === null) {
                    continue;
                }

                $method_node = CodeUseGraph::functionLikeNode(strtolower((string) $declaring_method_id));

                // only analysed code can use a capability
                if (!isset($infos[$method_node]['restriction'])) {
                    continue;
                }

                foreach ($overridden_method_ids as $overridden_method_id) {
                    $overridden_node = CodeUseGraph::functionLikeNode(strtolower((string) $overridden_method_id));

                    if ($overridden_node !== $method_node) {
                        $overridden[$method_node][$overridden_node] = true;
                        $overriders[$overridden_node][$method_node][] = strtolower($storage->name);
                    }
                }
            }
        }

        foreach (array_keys($overriders) as $overridden_node) {
            ksort($overriders[$overridden_node]);
        }

        return [$overridden, $overriders];
    }

    /**
     * @param MutationInfo $info
     * @return array<string, int> callee => flags
     * @psalm-pure
     */
    private static function getEdges(array $info): array
    {
        $edges = [];
        $virtual = $info['restriction']['virtual'] ?? [];

        foreach ([$info['callees'], $info['default_callees'], $virtual] as $callees) {
            foreach ($callees as $callee => $internal_mutations_ok) {
                $edges[$callee] = (($edges[$callee] ?? self::INTERNAL_MUTATIONS_OK)
                        & ($internal_mutations_ok ? self::INTERNAL_MUTATIONS_OK : 0))
                    | (isset($virtual[$callee]) ? self::VIRTUAL : 0);
            }
        }

        return $edges;
    }

    /**
     * ` through A::f() → B::g(), which writes B::$x (src/B.php:10)`
     *
     * @param array<string, array{string, string, bool}|false> $uses
     */
    private function explain(array $uses, int $capability, string $called, string $node): string
    {
        $path = [];
        $global_object = false;

        while (true) {
            $path[] = $this->getName($called) . ($node !== $called ? ' as ' . $this->getName($node) : '');
            $use = $uses[$node] ?? false;

            if ($use === false) {
                break;
            }

            [$node, $called, $handoff] = $use;

            if ($handoff) {
                // the method writes its own object, which is global state where it is called
                $uses = $this->instance_uses;
                $capability = Capabilities::WRITE_THIS_PROPS;
                $global_object = true;
            }
        }

        $explanation = ' through ' . implode(' → ', $path);
        $info = $this->infos[$node] ?? null;

        if (isset($info['restriction']['uses'][$capability])) {
            [$start, $what] = $info['restriction']['uses'][$capability];
            $file_path = $info['file'];

            $explanation .= ', which ' . $what . ' (' . $this->codebase->config->shortenFileName($file_path) . ':'
                . (substr_count(substr($this->getContents($file_path), 0, $start), "\n") + 1) . ')';
        }

        return $global_object ? $explanation . ', and the object is global state' : $explanation;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getName(string $node): string
    {
        $info = $this->infos[$node] ?? null;

        if ($info !== null) {
            $enclosing = $info['restriction']['enclosing'] ?? null;

            return $enclosing !== null
                ? '{closure} in ' . $this->getName($enclosing)
                : self::getFunctionLikeName($info['class'], $info['cased_name']);
        }

        // an abstract method or one of an interface: what is called, not what runs
        $method_id = substr($node, (int) strpos($node, ' ') + 1);
        $separator = strpos($method_id, '::');

        if ($separator !== false) {
            $class = substr($method_id, 0, $separator);
            $method = substr($method_id, $separator + 2);

            if ($this->codebase->classlike_storage_provider->has($class)) {
                $class_storage = $this->codebase->classlike_storage_provider->get($class);

                return self::getFunctionLikeName(
                    $class_storage->name,
                    $class_storage->methods[$method]->cased_name ?? $method,
                );
            }
        }

        return $method_id . '()';
    }

    private function getContents(string $file_path): string
    {
        return $this->contents[$file_path] ??= $this->codebase->file_provider->getContents($file_path);
    }
}
