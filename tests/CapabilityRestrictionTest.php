<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;

use function array_map;
use function file_put_contents;
use function in_array;
use function mkdir;
use function preg_replace_callback;
use function realpath;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function usort;

use const DIRECTORY_SEPARATOR;

/**
 * `<capabilityRestrictions>` in psalm.xml: the code of a restricted file may not use what the restriction forbids,
 * itself or through the unannotated project code it calls
 */
final class CapabilityRestrictionTest extends TestCase
{
    /** The project: the restrictions name its directories, which must exist */
    private static string $base_dir;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$base_dir = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR
            . uniqid('psalm-capability-restrictions-', true);

        foreach (['src/App/Legacy', 'src/Strict', 'src/Support', 'src/Tests', 'stubs', 'vendor'] as $dir) {
            mkdir(self::$base_dir . DIRECTORY_SEPARATOR . $dir, 0o777, true);
        }

        file_put_contents(
            self::$base_dir . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'Lib.phpstub',
            '<?php
            namespace Vendor;

            class Lib
            {
                /** @psalm-capabilities read-globals|write-globals */
                public static function stubbed(): void {}
            }',
        );
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$base_dir);

        parent::tearDownAfterClass();
    }

    /**
     * @param array<string, string> $files path under the project => code
     * @param list<string> $expected_issues
     */
    #[DataProvider('provideRestrictions')]
    public function testRestriction(string $restrictions, array $files, array $expected_issues): void
    {
        $this->assertSame(self::withNativeSeparators($expected_issues), $this->analyze($restrictions, $files));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, list<string>}>
     * @psalm-pure
     */
    public static function provideRestrictions(): iterable
    {
        $without_write_globals = '<restriction capabilities="!write-globals">
                <directory name="src/App" />
            </restriction>';

        yield 'statements' => [
            $without_write_globals,
            [
                'src/App/Direct.php' => '<?php
                    namespace App;

                    final class Direct
                    {
                        private static int $count = 0;

                        public function __construct(private int $id = 0)
                        {
                            $this->id = $id + 1;
                        }

                        public function bump(): int
                        {
                            self::$count++;
                            return self::$count + $this->id;
                        }

                        public function memo(): int
                        {
                            static $calls = 0;
                            return ++$calls;
                        }

                        public function session(string $v): void
                        {
                            $_SESSION["v"] = $v;
                        }

                        public function builtin(): void
                        {
                            ini_set("memory_limit", "1G");
                            echo self::$count;
                        }
                    }',
            ],
            [
                'src/App/Direct.php:15:29 App\Direct::bump() needs write-globals: writes App\Direct::$count, but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Direct.php:21:29 App\Direct::memo() needs write-globals: uses static variable $calls, but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Direct.php:27:29 App\Direct::session() needs write-globals: writes superglobal $_SESSION,'
                    . ' but psalm.xml restricts this file to !write-globals',
                'src/App/Direct.php:32:29 App\Direct::builtin() needs write-globals: calls ini_set(), but'
                    . ' psalm.xml restricts this file to !write-globals',
            ],
        ];

        $tenancy = '<?php
            namespace Support;

            class TenantContext implements \Countable
            {
                private static ?int $current = null;

                private static int $counted = 0;

                #[\Override]
                public function count(): int
                {
                    return ++self::$counted;
                }

                public function set(int $id): void
                {
                    self::$current = $id;
                }

                public function get(): ?int
                {
                    return self::$current;
                }
            }

            class Tenancy
            {
                public function __construct(private TenantContext $context)
                {
                }

                public function activate(int $id): void
                {
                    $this->context->set($id);
                }
            }';
        $controller = '<?php
            namespace App;

            use Support\Tenancy;
            use Support\TenantContext;

            class TenantController
            {
                public function __construct(private Tenancy $tenancy, private TenantContext $context)
                {
                }

                public function switch(int $id): void
                {
                    $this->tenancy->activate($id);
                }

                        public function read(): ?int
                        {
                            return $this->context->get();
                        }

                        public function size(): int
                        {
                            return count($this->context);
                        }
                    }';

        yield 'chainThroughUnannotatedCallees' => [
            $without_write_globals,
            [
                'src/Support/TenantContext.php' => $tenancy,
                'src/App/TenantController.php' => $controller,
            ],
            [
                'src/App/TenantController.php:15:21 App\TenantController::switch() needs write-globals through'
                    . ' Support\Tenancy::activate() → Support\TenantContext::set(), which writes'
                    . ' Support\TenantContext::$current (src/Support/TenantContext.php:18), but psalm.xml restricts'
                    . ' this file to !write-globals',
                'src/App/TenantController.php:25:42 App\TenantController::size() needs write-globals through'
                    . ' Support\TenantContext::count(), which writes Support\TenantContext::$counted'
                    . ' (src/Support/TenantContext.php:13), but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'eachCapabilityWithItsOwnPath' => [
            '<restriction capabilities="!write-globals&amp;!io">
                <directory name="src/App" />
            </restriction>',
            [
                'src/Support/Service.php' => '<?php
                    namespace Support;

                    final class Store
                    {
                        private static int $saved = 0;

                        public static function save(): void
                        {
                            self::$saved++;
                        }
                    }

                    final class Log
                    {
                        public static function write(string $message): void
                        {
                            echo $message;
                        }
                    }

                    final class Service
                    {
                        public static function run(): void
                        {
                            Log::write("saving");
                            Store::save();
                        }
                    }',
                'src/App/Job.php' => '<?php
                    namespace App;

                    final class Job
                    {
                        public function go(): void
                        {
                            \Support\Service::run();
                        }
                    }',
            ],
            [
                'src/App/Job.php:8:29 App\Job::go() needs write-globals through Support\Service::run() →'
                    . ' Support\Store::save(), which writes Support\Store::$saved (src/Support/Service.php:10), but'
                    . ' psalm.xml restricts this file to !write-globals&!io',
                'src/App/Job.php:8:29 App\Job::go() needs io through Support\Service::run() → Support\Log::write(),'
                    . ' which prints (src/Support/Service.php:18), but psalm.xml restricts this file to'
                    . ' !write-globals&!io',
            ],
        ];

        yield 'calleesInTheRestrictionAnswerForTheirOwnWrites' => [
            '<restriction capabilities="!write-globals">
                <directory name="src" />
            </restriction>',
            [
                'src/Support/TenantContext.php' => $tenancy,
                'src/App/TenantController.php' => $controller,
            ],
            [
                'src/Support/TenantContext.php:13:30 Support\TenantContext::count() needs write-globals: writes'
                    . ' Support\TenantContext::$counted, but psalm.xml restricts this file to !write-globals',
                'src/Support/TenantContext.php:18:21 Support\TenantContext::set() needs write-globals: writes'
                    . ' Support\TenantContext::$current, but psalm.xml restricts this file to !write-globals',
            ],
        ];

        $declared = '<?php
            namespace Support;

            final class Declared
            {
                private static int $n = 0;

                /** @var array<string, string> */
                private static array $cache = [];

                /** @psalm-capabilities read-globals|write-globals */
                public static function bump(): int
                {
                    return ++self::$n;
                }

                /** @psalm-capabilities read-globals|write-caches */
                public static function memoized(string $key): string
                {
                    return self::$cache[$key] ??= strtoupper($key);
                }

                /** @psalm-impure */
                public static function anything(): void
                {
                }
            }';

        yield 'annotatedCallees' => [
            $without_write_globals,
            [
                'src/Support/Declared.php' => $declared,
                'src/App/UsesAnnotated.php' => '<?php
                    namespace App;

                    use Support\Declared;

                    final class UsesAnnotated
                    {
                        public function a(): int
                        {
                            return Declared::bump();
                        }

                        public function c(): void
                        {
                            Declared::anything();
                        }
                    }',
            ],
            [
                'src/App/UsesAnnotated.php:10:36 App\UsesAnnotated::a() needs write-globals: calls'
                    . ' Support\Declared::bump(), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesAnnotated.php:15:29 App\UsesAnnotated::c() needs write-globals: calls'
                    . ' Support\Declared::anything(), but psalm.xml restricts this file to !write-globals',
            ],
        ];

        $uses_memo = '<?php
            namespace %s;

            use Support\Declared;

            final class UsesMemo
            {
                public function b(): string
                {
                    return Declared::memoized("k");
                }
            }';

        yield 'aBuiltinGivenAnUnknownCallableUsesItsOwnWritesOnly' => [
            '<restriction capabilities="!write-refs&amp;!write-globals">
                <directory name="src/App" />
            </restriction>',
            [
                'src/App/Sorting.php' => '<?php
                    namespace App;

                    final class Sorting
                    {
                        /** @var list<int> */
                        private static array $items = [];

                        /**
                         * @param list<int> $ids
                         * @param callable(int, int):int $unknown
                         * @return list<int>
                         */
                        public function local(array $ids, callable $unknown): array
                        {
                            usort($ids, $unknown);

                            return $ids;
                        }

                        public function replace(string $s): string
                        {
                            return (string) preg_replace_callback(
                                "/a/",
                                fn(array $m): string => self::unannotated((string) $m[0]),
                                $s,
                            );
                        }

                        /**
                         * @param list<int> $ids
                         * @param callable(int, int):int $unknown
                         */
                        public function byRef(array &$ids, callable $unknown): void
                        {
                            usort($ids, $unknown);
                        }

                        /** @param callable(int, int):int $unknown */
                        public function staticItems(callable $unknown): void
                        {
                            usort(self::$items, $unknown);
                        }

                        private static function unannotated(string $s): string
                        {
                            return strtoupper($s);
                        }
                    }',
            ],
            [
                'src/App/Sorting.php:36:29 App\Sorting::byRef() needs write-refs: calls usort(), but psalm.xml restricts'
                    . ' this file to !write-refs&!write-globals',
                'src/App/Sorting.php:42:29 App\Sorting::staticItems() needs write-globals: calls usort(), but psalm.xml'
                    . ' restricts this file to !write-refs&!write-globals',
            ],
        ];

        yield 'writeCachesAllowedOrForbiddenByTwoRestrictions' => [
            '<restriction capabilities="!write-globals">
                <directory name="src/App" />
            </restriction>
            <restriction capabilities="!write-globals&amp;!write-caches">
                <directory name="src/Strict" />
            </restriction>',
            [
                'src/Support/Declared.php' => $declared,
                'src/App/UsesMemo.php' => sprintf($uses_memo, 'App'),
                'src/Strict/UsesMemo.php' => sprintf($uses_memo, 'Strict'),
            ],
            [
                'src/Strict/UsesMemo.php:10:28 Strict\UsesMemo::b() needs write-caches: calls'
                    . ' Support\Declared::memoized(), but psalm.xml restricts this file to !write-globals&!write-caches',
            ],
        ];

        yield 'restrictionIgnoreFilesAreNotCheckedButTheirCallersAreCharged' => [
            '<restriction capabilities="!write-globals">
                <directory name="src/App" />
                <ignoreFiles>
                    <directory name="src/App/Legacy" />
                </ignoreFiles>
            </restriction>',
            [
                'src/App/Legacy/Old.php' => '<?php
                    namespace App\Legacy;

                    final class Old
                    {
                        private static int $n = 0;

                        public static function set(int $n): void
                        {
                            self::$n = $n;
                        }
                    }',
                'src/App/Outer.php' => '<?php
                    namespace App;

                    use App\Legacy\Old;

                    final class Outer
                    {
                        public function b(): void
                        {
                            Old::set(1);
                        }
                    }',
            ],
            [
                'src/App/Outer.php:10:29 App\Outer::b() needs write-globals through App\Legacy\Old::set(), which'
                    . ' writes App\Legacy\Old::$n (src/App/Legacy/Old.php:10), but psalm.xml restricts this file to'
                    . ' !write-globals',
            ],
        ];

        yield 'topLevelIgnoreFilesAreNeitherCheckedNorFollowed' => [
            '<ignoreFiles>
                <directory name="src/Tests" />
            </ignoreFiles>
            <restriction capabilities="!write-globals">
                <directory name="src/App" />
            </restriction>',
            [
                'src/Support/Hooks.php' => '<?php
                    namespace Support;

                    interface Hook
                    {
                        public function op(): void;
                    }

                    interface CheckedHook
                    {
                        public function op(): void;
                    }

                    class HookBase
                    {
                        private static int $n = 0;

                        public function op(): void
                        {
                            self::$n++;
                        }
                    }

                    final class CheckedImpl extends HookBase implements CheckedHook
                    {
                    }

                    final class Bag
                    {
                        public int $n = 0;
                    }

                    final class Filler
                    {
                        /** @psalm-capabilities read-props|write-props */
                        public static function fill(Bag $bag): void
                        {
                            $bag->n++;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public function fillOne(Bag $bag): void
                        {
                            $bag->n++;
                        }
                    }',
                'src/Tests/OnlyHook.php' => '<?php
                    namespace Tests;

                    final class OnlyHook extends \Support\HookBase implements \Support\Hook
                    {
                    }

                    final class Filler
                    {
                        /** @psalm-capabilities read-props|write-props */
                        public static function fill(\Support\Bag $bag): void
                        {
                            $bag->n++;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public function fillOne(\Support\Bag $bag): void
                        {
                            $bag->n++;
                        }
                    }',
                'src/App/Hooks.php' => '<?php
                    namespace App;

                    use Support\Bag;
                    use Support\CheckedHook;
                    use Support\Hook;

                    final class Hooks
                    {
                        private static ?Bag $bag = null;

                        public function ignored(Hook $hook): void
                        {
                            $hook->op();
                        }

                        public function checked(CheckedHook $hook): void
                        {
                            $hook->op();
                        }

                        public function fillIgnored(): void
                        {
                            if (self::$bag !== null) {
                                \Tests\Filler::fill(self::$bag);
                                (new \Tests\Filler())->fillOne(self::$bag);
                            }
                        }

                        public function fill(): void
                        {
                            if (self::$bag !== null) {
                                \Support\Filler::fill(self::$bag);
                                (new \Support\Filler())->fillOne(self::$bag);
                            }
                        }
                    }',
                'src/App/Runner.php' => '<?php
                    namespace App;

                    class Job
                    {
                        public function run(): void
                        {
                        }
                    }

                    final class Runner
                    {
                        public function go(Job $job): void
                        {
                            $job->run();
                        }
                    }',
                'src/Tests/Double.php' => '<?php
                    namespace Tests;

                    final class Double
                    {
                        /** @psalm-capabilities write-globals */
                        public static function change(): void
                        {
                        }
                    }',
                'src/App/CallsIgnored.php' => '<?php
                    namespace App;

                    final class CallsIgnored
                    {
                        public function go(): void
                        {
                            \Tests\Double::change();
                        }
                    }',
                'src/Tests/FakeJob.php' => '<?php
                    namespace Tests;

                    final class FakeJob extends \App\Job
                    {
                        public static int $runs = 0;

                        #[\Override]
                        public function run(): void
                        {
                            self::$runs++;
                        }
                    }',
            ],
            [
                'src/App/Hooks.php:19:29 App\Hooks::checked() needs write-globals through Support\CheckedHook::op() as'
                    . ' Support\HookBase::op(), which writes Support\HookBase::$n (src/Support/Hooks.php:20), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Hooks.php:33:55 App\Hooks::fill() needs write-globals: writes App\Hooks::$bag, but psalm.xml'
                    . ' restricts this file to !write-globals',
                'src/App/Hooks.php:34:66 App\Hooks::fill() needs write-globals: writes App\Hooks::$bag, but psalm.xml'
                    . ' restricts this file to !write-globals',
            ],
        ];

        yield 'unknownCalleesAreNotReportedDeclaredOnesAre' => [
            $without_write_globals,
            [
                'vendor/Lib.php' => '<?php
                    namespace Vendor;

                    class Lib
                    {
                        private static int $x = 0;

                        public static function leak(): void
                        {
                            self::$x++;
                        }

                        public static function stubbed(): void
                        {
                            self::$x++;
                        }

                        public static function inspect(object $o): void
                        {
                        }
                    }',
                'src/App/UsesVendor.php' => '<?php
                    namespace App;

                    use Vendor\Lib;

                    final class UsesVendor
                    {
                        private static ?object $box = null;

                        public function a(callable $f, string $name): void
                        {
                            Lib::leak();
                            $f();
                            $name();
                            Lib::inspect(self::$box ?? $this);
                        }

                        public function b(): void
                        {
                            Lib::stubbed();
                        }

                        /** @param list<int> $ids */
                        public function sorted(array $ids, \Support\Counting $counting): void
                        {
                            usort($ids, $this->compare(...));
                            usort($ids, \Support\Counting::compare(...));
                            usort($ids, $counting->tally(...));
                            usort($ids, \Support\Counting::count(...));
                            usort($ids, \Support\compare_counting(...));
                            usort($ids, \Support\Counting::memo(...));
                        }

                        private function compare(int $a, int $b): int
                        {
                            return $a <=> $b;
                        }

                        /** @var list<int> */
                        private static array $ids = [];

                        public function sortsItsOwn(): void
                        {
                            usort(self::$ids, $this->compare(...));
                            usort(self::$ids, [$this, "compare"]);
                        }

                        /**
                         * @param list<int> $ids
                         * @param Closure[read-globals|write-globals](int, int):int $declared
                         * @param callable(int, int):int $unknown
                         */
                        public function given(array $ids, \Closure $declared, callable $unknown): void
                        {
                            usort($ids, $declared);
                            usort($ids, "Support\\Counting::compare");
                            usort($ids, $unknown);
                        }

                        public function createdAndCalled(): int
                        {
                            $f = \Support\Counting::compare(...);

                            return $f(1, 2);
                        }

                        public function fromCallable(): int
                        {
                            $cb = \Closure::fromCallable("Support\\Counting::compare");

                            return $cb(1, 2);
                        }

                        /** @param list<int> $ids */
                        public function createdThenGiven(array $ids): void
                        {
                            $cb = \Support\Counting::compare(...);
                            usort($ids, $cb);
                            $cmp = static function (int $a, int $b): int {
                                self::$ids[] = $a;

                                return $a <=> $b;
                            };
                            usort($ids, $cmp);
                        }
                    }',
                'src/Support/Counting.php' => '<?php
                    namespace Support;

                    final class Counting
                    {
                        private static int $comparisons = 0;

                        /** @psalm-capabilities read-props|write-globals */
                        public static function compare(int $a, int $b): int
                        {
                            self::$comparisons++;

                            return $a <=> $b;
                        }

                        /** @psalm-capabilities read-globals|write-caches */
                        public static function memo(int $a, int $b): int
                        {
                            return self::$comparisons++ <=> $a <=> $b;
                        }

                        public function tally(int $a, int $b): int
                        {
                            self::$comparisons++;

                            return $a <=> $b;
                        }

                        public static function count(int $a, int $b): int
                        {
                            self::$comparisons++;

                            return $a <=> $b;
                        }
                    }

                    function compare_counting(int $a, int $b): int
                    {
                        return Counting::count($a, $b);
                    }',
            ],
            [
                'src/App/UsesVendor.php:20:29 App\UsesVendor::b() needs write-globals: calls Vendor\Lib::stubbed(),'
                    . ' but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:27:41 App\UsesVendor::sorted() needs write-globals: calls'
                    . ' Support\Counting::compare(), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:28:41 App\UsesVendor::sorted() needs write-globals through'
                    . ' Support\Counting::tally(), which writes Support\Counting::$comparisons (src/Support/Counting.php:24),'
                    . ' but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:29:41 App\UsesVendor::sorted() needs write-globals through'
                    . ' Support\Counting::count(), which writes Support\Counting::$comparisons (src/Support/Counting.php:31),'
                    . ' but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:30:41 App\UsesVendor::sorted() needs write-globals through'
                    . ' Support\compare_counting() → Support\Counting::count(), which writes Support\Counting::$comparisons'
                    . ' (src/Support/Counting.php:31), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:44:29 App\UsesVendor::sortsItsOwn() needs write-globals: calls usort(), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:45:29 App\UsesVendor::sortsItsOwn() needs write-globals: calls usort(), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:55:29 App\UsesVendor::given() needs write-globals: calls usort(), but psalm.xml'
                    . ' restricts this file to !write-globals',
                'src/App/UsesVendor.php:56:29 App\UsesVendor::given() needs write-globals: calls usort(), but psalm.xml'
                    . ' restricts this file to !write-globals',
                'src/App/UsesVendor.php:62:34 App\UsesVendor::createdAndCalled() needs write-globals: calls'
                    . ' Support\Counting::compare(), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:71:36 App\UsesVendor::fromCallable() needs write-globals: calls $cb, but psalm.xml'
                    . ' restricts this file to !write-globals',
                'src/App/UsesVendor.php:77:35 App\UsesVendor::createdThenGiven() needs write-globals: calls'
                    . ' Support\Counting::compare(), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesVendor.php:80:33 {closure} in App\UsesVendor::createdThenGiven() needs write-globals: writes'
                    . ' App\UsesVendor::$ids, but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'overriddenAndImplementedMethods' => [
            $without_write_globals,
            [
                'src/Support/Overrides.php' => '<?php
                    namespace Support;

                    class Base
                    {
                        public function run(): void
                        {
                        }
                    }

                    final class Child extends Base
                    {
                        private static int $runs = 0;

                        #[\Override]
                        public function run(): void
                        {
                            self::$runs++;
                        }
                    }

                    interface Sink
                    {
                        public function put(): void;
                    }

                    abstract class BaseSink
                    {
                        private static int $n = 0;

                        public function put(): void
                        {
                            self::$n++;
                        }
                    }

                    final class RealSink extends BaseSink implements Sink
                    {
                    }',
                'src/App/Calls.php' => '<?php
                    namespace App;

                    use Support\Base;
                    use Support\Sink;

                    final class Calls
                    {
                        public function a(Base $b): void
                        {
                            $b->run();
                        }

                        public function b(Sink $s): void
                        {
                            $s->put();
                        }
                    }',
            ],
            [
                'src/App/Calls.php:11:29 App\Calls::a() needs write-globals through Support\Base::run() as'
                    . ' Support\Child::run(), which writes Support\Child::$runs (src/Support/Overrides.php:18), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Calls.php:16:29 App\Calls::b() needs write-globals through Support\Sink::put() as'
                    . ' Support\BaseSink::put(), which writes Support\BaseSink::$n (src/Support/Overrides.php:33),'
                    . ' but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'overridesAreChargedWhatTheyDeclare' => [
            $without_write_globals,
            [
                'src/Support/Formatters.php' => '<?php
                    namespace Support;

                    class Formatter
                    {
                        public function format(string $s): string
                        {
                            return $s;
                        }
                    }

                    final class CachingFormatter extends Formatter
                    {
                        /** @var array<string, string> */
                        private static array $cache = [];

                        /** @psalm-capabilities read-globals|write-caches */
                        #[\Override]
                        public function format(string $s): string
                        {
                            return self::$cache[$s] ??= ucfirst($s);
                        }
                    }

                    class Hook
                    {
                        public function run(): void
                        {
                        }
                    }

                    final class ImpureHook extends Hook
                    {
                        /** @psalm-impure */
                        #[\Override]
                        public function run(): void
                        {
                        }
                    }

                    class Task
                    {
                        public function run(): void
                        {
                        }
                    }

                    final class SilentTask extends Task
                    {
                        /** @psalm-capabilities !io */
                        #[\Override]
                        public function run(): void
                        {
                        }
                    }',
                'src/App/UsesOverrides.php' => '<?php
                    namespace App;

                    use Support\Formatter;
                    use Support\Hook;
                    use Support\Task;

                    final class UsesOverrides
                    {
                        public function a(Formatter $f): string
                        {
                            return $f->format("x");
                        }

                        public function b(Hook $h): void
                        {
                            $h->run();
                        }

                        public function c(Task $t): void
                        {
                            $t->run();
                        }
                    }',
            ],
            [
                'src/App/UsesOverrides.php:17:29 App\UsesOverrides::b() needs write-globals through'
                    . ' Support\Hook::run() as Support\ImpureHook::run(), which is marked @psalm-impure'
                    . ' (src/Support/Formatters.php:36), but psalm.xml restricts this file to !write-globals',
                'src/App/UsesOverrides.php:22:29 App\UsesOverrides::c() needs write-globals through'
                    . ' Support\Task::run() as Support\SilentTask::run(), which is marked @psalm-capabilities !io'
                    . ' (src/Support/Formatters.php:52), but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'onlyTheOverridesOfTheClassOfTheObjectCount' => [
            $without_write_globals,
            [
                'src/Support/Models.php' => '<?php
                    namespace Support;

                    /** @psalm-consistent-constructor */
                    class Model
                    {
                        public function save(): void
                        {
                        }

                        public static function createLate(): void
                        {
                            (new static())->save();
                        }

                        public static function createExact(): void
                        {
                            (new self())->save();
                        }
                    }

                    class Member extends Model
                    {
                    }

                    final class Saver
                    {
                        public static function member(Member $m): void
                        {
                            $m->save();
                        }

                        public static function fresh(): void
                        {
                            (new Model())->save();
                        }

                        public static function model(Model $m): void
                        {
                            $m->save();
                        }
                    }

                    final class User extends Model
                    {
                        #[\Override]
                        public function save(): void
                        {
                        }
                    }

                    final class Post extends Model
                    {
                        private static int $saved = 0;

                        #[\Override]
                        public function save(): void
                        {
                            self::$saved++;
                        }
                    }',
                'src/App/Saves.php' => '<?php
                    namespace App;

                    use Support\Member;
                    use Support\Model;
                    use Support\User;
                    use Support\Saver;

                    final class Saves
                    {
                        public function user(User $u): void
                        {
                            $u->save();
                        }

                        public function newModel(): void
                        {
                            (new Model())->save();
                        }

                        public function model(Model $m): void
                        {
                            $m->save();
                        }

                        public function member(Member $m): void
                        {
                            $m->save();
                            Saver::member($m);
                            Saver::fresh();
                            Model::createExact();
                        }

                        public function wrapped(Model $m): void
                        {
                            Saver::model($m);
                        }

                        public function late(): void
                        {
                            Model::createLate();
                        }

                        public function exactThenAny(Model $m): void
                        {
                            (new Model())->save();
                            $m->save();
                        }
                    }',
            ],
            [
                'src/App/Saves.php:23:29 App\Saves::model() needs write-globals through Support\Model::save() as'
                    . ' Support\Post::save(), which writes Support\Post::$saved (src/Support/Models.php:59), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Saves.php:36:29 App\Saves::wrapped() needs write-globals through Support\Saver::model() →'
                    . ' Support\Model::save() as Support\Post::save(), which writes Support\Post::$saved'
                    . ' (src/Support/Models.php:59), but psalm.xml restricts this file to !write-globals',
                'src/App/Saves.php:41:29 App\Saves::late() needs write-globals through Support\Model::createLate() →'
                    . ' Support\Model::save() as Support\Post::save(), which writes Support\Post::$saved'
                    . ' (src/Support/Models.php:59), but psalm.xml restricts this file to !write-globals',
                'src/App/Saves.php:47:29 App\Saves::exactThenAny() needs write-globals through Support\Model::save()'
                    . ' as Support\Post::save(), which writes Support\Post::$saved (src/Support/Models.php:59), but'
                    . ' psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'callsOnThisAndStaticRunTheOverrides' => [
            $without_write_globals,
            [
                'src/App/Controller.php' => '<?php
                    namespace App;

                    class Controller
                    {
                        public function handle(): void
                        {
                            $this->step();
                            static::finish();
                            self::finish();
                        }

                        protected function step(): void
                        {
                        }

                        protected static function finish(): void
                        {
                        }
                    }',
                'src/Support/AppController.php' => '<?php
                    namespace Support;

                    final class AppController extends \App\Controller
                    {
                        private static int $n = 0;

                        #[\Override]
                        protected function step(): void
                        {
                            self::$n++;
                        }

                        #[\Override]
                        protected static function finish(): void
                        {
                            self::$n = 0;
                        }
                    }',
            ],
            [
                'src/App/Controller.php:8:29 App\Controller::handle() needs write-globals through'
                    . ' App\Controller::step() as Support\AppController::step(), which writes Support\AppController::$n'
                    . ' (src/Support/AppController.php:11), but psalm.xml restricts this file to !write-globals',
                'src/App/Controller.php:9:29 App\Controller::handle() needs write-globals through'
                    . ' App\Controller::finish() as Support\AppController::finish(), which writes'
                    . ' Support\AppController::$n (src/Support/AppController.php:17), but psalm.xml restricts this file'
                    . ' to !write-globals',
            ],
        ];

        yield 'traits' => [
            $without_write_globals,
            [
                'src/App/Traits.php' => '<?php
                    namespace App;

                    trait RestrictedTrait
                    {
                        private static int $n = 0;

                        public function inc(): void
                        {
                            self::$n++;
                        }
                    }

                    final class UsesUnrestrictedTrait
                    {
                        use \Support\CounterTrait;

                        public function go(): void
                        {
                            $this->bump();
                        }
                    }',
                'src/Support/CounterTrait.php' => '<?php
                    namespace Support;

                    trait CounterTrait
                    {
                        private static int $counter = 0;

                        public function bump(): void
                        {
                            self::$counter++;
                        }
                    }

                    final class UsesRestrictedTrait
                    {
                        use \App\RestrictedTrait;
                    }

                    class QuietHook
                    {
                        use \App\Hooked;

                        public function hook(): void {}
                    }

                    class LoudHook
                    {
                        use \App\Hooked;

                        private static int $hooked = 0;

                        public function hook(): void
                        {
                            self::$hooked++;
                        }
                    }',
                'src/App/Hooked.php' => '<?php
                    namespace App;

                    trait Hooked
                    {
                        public function run(): void
                        {
                            $this->hook();
                        }
                    }',
            ],
            [
                'src/App/Traits.php:10:29 App\RestrictedTrait::inc() needs write-globals: writes'
                    . ' App\RestrictedTrait::$n, but psalm.xml restricts this file to !write-globals',
                'src/App/Traits.php:20:29 App\UsesUnrestrictedTrait::go() needs write-globals through'
                    . ' Support\CounterTrait::bump(), which writes Support\CounterTrait::$counter'
                    . ' (src/Support/CounterTrait.php:10), but psalm.xml restricts this file to !write-globals',
                'src/App/Hooked.php:8:29 App\Hooked::run() needs write-globals through Support\LoudHook::hook(),'
                    . ' which writes Support\LoudHook::$hooked (src/Support/CounterTrait.php:34), but psalm.xml'
                    . ' restricts this file to !write-globals',
            ],
        ];

        yield 'closuresAndParameterDefaults' => [
            $without_write_globals,
            [
                'src/Support/Closures.php' => '<?php
                    namespace Support;

                    final class Registry
                    {
                        /** @var list<self> */
                        private static array $all = [];

                        public function __construct()
                        {
                            self::$all[] = $this;
                        }
                    }

                    final class MakesClosure
                    {
                        private static int $n = 0;

                        public function make(): \Closure
                        {
                            return static function (): void {
                                self::$n++;
                            };
                        }
                    }',
                'src/App/Closures.php' => '<?php
                    namespace App;

                    use Support\MakesClosure;
                    use Support\Registry;

                    final class Closures
                    {
                        private static int $n = 0;

                        public function local(): void
                        {
                            $f = static function (): void {
                                self::$n++;
                            };
                            $f();
                        }

                        /**
                         * @param list<int> $xs
                         * @return list<int>
                         */
                        public function mapped(array $xs): array
                        {
                            return array_map(static fn(int $x): int => self::$n += $x, $xs);
                        }

                        public function run(MakesClosure $m): void
                        {
                            $f = $m->make();
                            $f();
                        }

                        /** @param \Closure[read-globals|write-globals]():void $f */
                        public function typed(\Closure $f): void
                        {
                            $f();
                        }

                        public function defaults(Registry $r = new Registry()): Registry
                        {
                            return $r;
                        }
                    }',
            ],
            [
                'src/App/Closures.php:14:33 {closure} in App\Closures::local() needs write-globals: writes'
                    . ' App\Closures::$n, but psalm.xml restricts this file to !write-globals',
                'src/App/Closures.php:25:72 {closure} in App\Closures::mapped() needs write-globals: writes'
                    . ' App\Closures::$n, but psalm.xml restricts this file to !write-globals',
                'src/App/Closures.php:30:34 App\Closures::run() needs write-globals through'
                    . ' Support\MakesClosure::make() → {closure} in Support\MakesClosure::make(), which writes'
                    . ' Support\MakesClosure::$n (src/Support/Closures.php:22), but psalm.xml restricts this file to'
                    . ' !write-globals',
                'src/App/Closures.php:37:29 App\Closures::typed() needs write-globals: calls $f, but psalm.xml'
                    . ' restricts this file to !write-globals',
                'src/App/Closures.php:40:64 App\Closures::defaults() needs write-globals through'
                    . ' Support\Registry::__construct(), which writes Support\Registry::$all'
                    . ' (src/Support/Closures.php:11), but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'declarations' => [
            $without_write_globals,
            [
                'src/App/Declared.php' => '<?php
                    namespace App;

                    /** @psalm-capabilities read-props|read-globals|write-globals */
                    final class WideContract
                    {
                        private static int $n = 0;

                        public function inc(): void
                        {
                            self::$n++;
                        }
                    }

                    /** @psalm-capabilities read-props|write-globals */
                    interface Handler
                    {
                        public function op(): void;
                    }

                    /** @psalm-capabilities read-props|write-globals */
                    trait Registers
                    {
                    }

                    final class Declared
                    {
                        private static int $n = 0;

                        /** @psalm-impure */
                        public function impure(): void
                        {
                            self::$n++;
                        }

                        /** @psalm-capabilities read-globals|write-caches */
                        public function cache(): int
                        {
                            return self::$n++;
                        }

                        /** @psalm-capabilities !io */
                        public function quiet(): void
                        {
                        }

                        public function ticks(): void
                        {
                            \Support\Clock::later();
                        }
                    }

                    /** @psalm-capabilities !time */
                    final class Timeless
                    {
                    }',
                'src/Support/Clock.php' => '<?php
                    namespace Support;

                    final class Clock
                    {
                        /** @psalm-capabilities !io&!time */
                        public static function tick(): void
                        {
                        }

                        public static function later(): void
                        {
                            self::tick();
                        }
                    }',
            ],
            [
                'src/App/Declared.php:5:33 App\WideContract is marked @psalm-capabilities'
                    . ' read-props|read-globals|write-globals, which allows write-globals, but psalm.xml restricts'
                    . ' this file to !write-globals',
                'src/App/Declared.php:16:31 App\Handler is marked @psalm-capabilities read-props|write-globals,'
                    . ' which allows write-globals, but psalm.xml restricts this file to !write-globals',
                'src/App/Declared.php:22:27 App\Registers is marked @psalm-capabilities read-props|write-globals,'
                    . ' which allows write-globals, but psalm.xml restricts this file to !write-globals',
                'src/App/Declared.php:31:41 App\Declared::impure() is marked @psalm-impure, which allows'
                    . ' write-globals, but psalm.xml restricts this file to !write-globals',
                'src/App/Declared.php:43:41 App\Declared::quiet() is marked @psalm-capabilities !io, which allows'
                    . ' write-globals, but psalm.xml restricts this file to !write-globals',
                'src/App/Declared.php:49:29 App\Declared::ticks() needs write-globals through'
                    . ' Support\Clock::later(), which calls Support\Clock::tick() (src/Support/Clock.php:13), but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/Declared.php:54:33 App\Timeless is marked @psalm-capabilities !time, which allows'
                    . ' write-globals, but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'constructorWritingThis' => [
            '<restriction capabilities="read-props|read-globals|io|time">
                <directory name="src/App" />
            </restriction>',
            [
                'src/App/Point.php' => '<?php
                    namespace App;

                    final class Point
                    {
                        public function __construct(private int $x)
                        {
                            $this->x = $x;
                        }

                        public function move(int $x): void
                        {
                            $this->x = $x;
                        }
                    }',
            ],
            [
                'src/App/Point.php:13:29 App\Point::move() needs write-this-props: writes $this->x, but psalm.xml'
                    . ' restricts this file to read-props|read-globals|io|time',
            ],
        ];

        yield 'objectsUnderAStaticPropertyOrReturnedByACallee' => [
            $without_write_globals,
            [
                'src/Support/Repo.php' => '<?php
                    namespace Support;

                    final class User
                    {
                        public string $name = "";

                        /** @var list<string> */
                        public array $tags = [];

                        /** @psalm-capabilities write-this-props */
                        public function rename(string $name): void
                        {
                            $this->name = $name;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public static function normalize(self $user): void
                        {
                            $user->name = strtolower($user->name);
                        }

                        public static function describe(self $user): string
                        {
                            return $user->name;
                        }
                    }

                    final class Sorter
                    {
                        /**
                         * @param list<string> $items
                         * @psalm-capabilities write-refs
                         */
                        public function __construct(array &$items)
                        {
                            sort($items);
                        }

                        /**
                         * @param list<string> $items
                         * @psalm-capabilities write-refs
                         */
                        public static function sortAll(array &$items): void
                        {
                            sort($items);
                        }
                    }

                    class Repo
                    {
                        public function find(): User
                        {
                            return new User();
                        }
                    }',
                'src/App/GlobalObjects.php' => '<?php
                    namespace App;

                    use Support\Repo;
                    use Support\User;

                    final class GlobalObjects
                    {
                        private static ?User $shared = null;

                        public function rooted(): void
                        {
                            if (self::$shared !== null) {
                                self::$shared->name = "x";
                                self::$shared->rename("y");
                                sort(self::$shared->tags);
                                User::normalize(self::$shared);
                                echo User::describe(self::$shared);
                            }
                        }

                        public function viaCallee(Repo $repo): void
                        {
                            $user = $repo->find();
                            $user->name = "x";
                            $user->rename("y");
                            sort($user->tags);
                            User::normalize($user);
                            new \Support\Sorter($user->tags);
                            \Support\Sorter::sortAll($user->tags);
                        }
                    }',
            ],
            [
                'src/App/GlobalObjects.php:14:33 App\GlobalObjects::rooted() needs write-globals: writes'
                    . ' App\GlobalObjects::$shared->name, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalObjects.php:15:33 App\GlobalObjects::rooted() needs write-globals: calls'
                    . ' Support\User::rename(), but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalObjects.php:16:38 App\GlobalObjects::rooted() needs write-globals: writes'
                    . ' App\GlobalObjects::$shared->tags, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalObjects.php:17:49 App\GlobalObjects::rooted() needs write-globals: writes'
                    . ' App\GlobalObjects::$shared, but psalm.xml restricts this file to !write-globals',
            ],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $expected_issues
     */
    #[DataProvider('provideGlobalReceivers')]
    public function testMethodCalledOnGlobalState(array $files, array $expected_issues): void
    {
        $this->assertSame(
            self::withNativeSeparators($expected_issues),
            $this->analyze(
                '<restriction capabilities="!write-globals">
                    <directory name="src/App" />
                </restriction>',
                $files,
            ),
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     * @psalm-pure
     */
    public static function provideGlobalReceivers(): iterable
    {
        yield 'unannotated' => [
            [
                'src/Support/State.php' => '<?php
                    namespace Support;

                    class State
                    {
                        private int $n = 0;

                        public function set(int $n): void
                        {
                            $this->store($n);
                        }

                        private function store(int $n): void
                        {
                            $this->n = $n;
                        }
                    }

                    final class Factory
                    {
                        /** @psalm-capabilities read-globals */
                        public static function box(): Box
                        {
                            return new Box();
                        }
                    }

                    final class Holder
                    {
                        public static ?State $state = null;

                        public static function plainSet(): void
                        {
                            self::$state?->set(1);
                        }
                    }

                    class Box
                    {
                        public int $count = 0;

                        public function put(): void
                        {
                            $this->store();
                        }

                        public function store(): void
                        {
                        }
                    }

                    final class LoudBox extends Box
                    {
                        /** @var list<int> */
                        private array $items = [];

                        #[\Override]
                        public function store(): void
                        {
                            $this->items[] = 1;
                        }
                    }

                    class QuietBox extends Box
                    {
                        public function stash(): void
                        {
                            $this->store();
                        }
                    }',
                'src/App/GlobalBox.php' => '<?php
                    namespace App;

                    use Support\Box;
                    use Support\Holder;
                    use Support\QuietBox;
                    use Support\State;

                    final class GlobalBox
                    {
                        private static ?State $state = null;

                        private static ?Box $box = null;

                        private static ?QuietBox $quiet = null;

                        public function plainSet(): void
                        {
                            self::$state?->set(1);
                        }

                        public function localSet(State $state): void
                        {
                            $state->set(1);
                            (new State())->set(2);
                        }

                        public function wrapped(): void
                        {
                            Holder::plainSet();
                        }

                        public function localThenGlobal(State $local): void
                        {
                            $local->set(1);
                            self::$state?->set(2);
                        }

                        public function suppressedGlobal(State $local): void
                        {
                            $local->set(1);
                            /** @psalm-suppress RestrictedCapability */
                            self::$state?->set(2);
                        }

                        public function boxes(): void
                        {
                            self::$quiet?->stash();
                            self::$box?->put();
                        }

                        public function bound(): void
                        {
                            global $shared;

                            if ($shared instanceof State) {
                                $shared->set(3);
                            }
                        }

                        public function boundWrite(\Support\Box $local): void
                        {
                            global $boxes;

                            if ($boxes instanceof \Support\LoudBox) {
                                $boxes->count = 1;
                            }

                            $local->count = 2;
                        }

                        public function detached(): void
                        {
                            global $boxes;
                            unset($boxes);
                            $boxes = \Support\Factory::box();
                            $boxes->count = 3;
                        }

                        public function rebound(): void
                        {
                            global $shared;
                            unset($shared);
                            $shared = new State();
                            $shared->set(4);
                        }

                        public function captured(): void
                        {
                            /** @var State $shared */
                            global $shared;
                            $f = function () use (&$shared): void {
                                $shared->set(11);
                            };
                            $f();
                        }

                        public function throughGlobals(): void
                        {
                            $shared = &$GLOBALS["shared"];
                            if ($shared instanceof State) {
                                $shared->set(12);
                            }
                        }

                        public function bothBind(bool $choice): void
                        {
                            if ($choice) {
                                /** @var State $shared */
                                global $shared;
                            } else {
                                /** @var State $shared */
                                global $shared;
                            }
                            $shared->set(6);
                        }

                        public function onlyThen(bool $choice): void
                        {
                            $shared = new State();
                            if ($choice) {
                                global $shared;
                            }
                            $shared->set(7);
                        }

                        public function onlyElse(bool $choice): void
                        {
                            $shared = new State();
                            if ($choice) {
                                $shared->set(9);
                            } else {
                                global $shared;
                            }
                            $shared->set(10);
                        }

                        public function oneDetaches(bool $choice): void
                        {
                            global $shared;
                            if ($choice) {
                                unset($shared);
                                $shared = new State();
                            }
                            $shared->set(8);
                        }

                        public function conditional(bool $bind): void
                        {
                            $shared = new State();
                            if ($bind) {
                                global $shared;
                            } else {
                                $shared->set(5);
                            }
                        }
                    }',
            ],
            [
                'src/App/GlobalBox.php:19:29 App\GlobalBox::plainSet() needs write-globals through'
                    . ' Support\State::set() → Support\State::store(), which writes $this->n'
                    . ' (src/Support/State.php:15), and the object is global state, but psalm.xml restricts this file'
                    . ' to !write-globals',
                'src/App/GlobalBox.php:30:29 App\GlobalBox::wrapped() needs write-globals through'
                    . ' Support\Holder::plainSet() → Support\State::set() → Support\State::store(), which writes'
                    . ' $this->n (src/Support/State.php:15), and the object is global state, but psalm.xml restricts'
                    . ' this file to !write-globals',
                'src/App/GlobalBox.php:36:29 App\GlobalBox::localThenGlobal() needs write-globals through'
                    . ' Support\State::set() → Support\State::store(), which writes $this->n'
                    . ' (src/Support/State.php:15), and the object is global state, but psalm.xml restricts this file'
                    . ' to !write-globals',
                'src/App/GlobalBox.php:49:29 App\GlobalBox::boxes() needs write-globals through Support\Box::put()'
                    . ' → Support\Box::store() as Support\LoudBox::store(), which writes $this->items'
                    . ' (src/Support/State.php:60), and the object is global state, but psalm.xml restricts this file'
                    . ' to !write-globals',
                'src/App/GlobalBox.php:57:33 App\GlobalBox::bound() needs write-globals through'
                    . ' Support\State::set() → Support\State::store(), which writes $this->n'
                    . ' (src/Support/State.php:15), and the object is global state, but psalm.xml restricts this file'
                    . ' to !write-globals',
                'src/App/GlobalBox.php:66:33 App\GlobalBox::boundWrite() needs write-globals: writes $boxes->count, but'
                    . ' psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:93:33 {closure} in App\GlobalBox::captured() needs write-globals through'
                    . ' Support\State::set() → Support\State::store(), which writes $this->n (src/Support/State.php:15),'
                    . ' and the object is global state, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:102:33 App\GlobalBox::throughGlobals() needs write-globals through'
                    . ' Support\State::set() → Support\State::store(), which writes $this->n (src/Support/State.php:15),'
                    . ' and the object is global state, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:115:29 App\GlobalBox::bothBind() needs write-globals through Support\State::set() →'
                    . ' Support\State::store(), which writes $this->n (src/Support/State.php:15), and the object is global'
                    . ' state, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:124:29 App\GlobalBox::onlyThen() needs write-globals through Support\State::set() →'
                    . ' Support\State::store(), which writes $this->n (src/Support/State.php:15), and the object is global'
                    . ' state, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:135:29 App\GlobalBox::onlyElse() needs write-globals through Support\State::set() →'
                    . ' Support\State::store(), which writes $this->n (src/Support/State.php:15), and the object is global'
                    . ' state, but psalm.xml restricts this file to !write-globals',
                'src/App/GlobalBox.php:145:29 App\GlobalBox::oneDetaches() needs write-globals through Support\State::set()'
                    . ' → Support\State::store(), which writes $this->n (src/Support/State.php:15), and the object is'
                    . ' global state, but psalm.xml restricts this file to !write-globals',
            ],
        ];

        yield 'annotatedInAnotherRestrictedFile' => [
            [
                'src/App/Counter.php' => '<?php
                    namespace App;

                    final class Counter
                    {
                        private int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function bump(): void
                        {
                            $this->n++;
                        }
                    }',
                'src/App/LocalGlobal.php' => '<?php
                    namespace App;

                    final class LocalGlobal
                    {
                        private static ?Counter $counter = null;

                        public function declaredSet(Counter $local): void
                        {
                            self::$counter?->bump();
                            $local->bump();
                        }
                    }',
            ],
            [
                'src/App/LocalGlobal.php:10:29 App\LocalGlobal::declaredSet() needs write-globals: calls'
                    . ' App\Counter::bump(), but psalm.xml restricts this file to !write-globals',
            ],
        ];
    }

    /**
     * A restriction finds what other code needs, and changes nothing of what is reported about it
     */
    public function testRestrictionsChangeNoOtherIssue(): void
    {
        $files = [
            'src/Support/Sorts.php' => '<?php
                namespace Support;

                final class Sorts
                {
                    /** @var list<int> */
                    private static array $items = [];

                    /**
                     * @param callable(int, int):int $cmp
                     * @psalm-capabilities !write-refs
                     */
                    public function sortStatic(callable $cmp): void
                    {
                        usort(self::$items, $cmp);
                    }

                    /**
                     * @param list<int> $xs
                     * @param callable(int, int):int $cmp
                     * @return list<int>
                     * @psalm-capabilities read-props
                     */
                    public function sortLocal(array $xs, callable $cmp): array
                    {
                        usort($xs, $cmp);

                        return $xs;
                    }
                }',
            'src/App/Nothing.php' => '<?php
                namespace App;

                final class Nothing
                {
                }',
        ];

        $unrestricted = $this->analyze('', $files, issue_types: null);

        $this->assertNotSame([], $unrestricted);
        $this->assertSame(
            $unrestricted,
            $this->analyze(
                '<restriction capabilities="!write-globals">
                    <directory name="src/App" />
                </restriction>',
                $files,
                issue_types: null,
            ),
        );
    }

    public function testStatementAndFunctionSuppressionsAreUsed(): void
    {
        $this->assertSame(
            self::withNativeSeparators([
                'src/App/Suppressed.php:23:33 App\Suppressed::secondCall() needs write-globals through'
                    . ' Support\Context::set(), which writes Support\Context::$current (src/Support/Context.php:10),'
                    . ' but psalm.xml restricts this file to !write-globals',
                'src/App/Suppressed.php:38:33 App\Suppressed::sameReceiverLater() needs write-globals through'
                    . ' Support\Base::m() as Support\XChild::m(), which writes Support\XChild::$calls'
                    . ' (src/Support/Context.php:32), but psalm.xml restricts this file to !write-globals',
                'src/App/Suppressed.php:45:33 App\Suppressed::compatibleAfterSuppressed() needs write-globals through'
                    . ' Support\Base::m() as Support\XChild::m(), which writes Support\XChild::$calls'
                    . ' (src/Support/Context.php:32), but psalm.xml restricts this file to !write-globals',
            ]),
            $this->analyze(
                '<restriction capabilities="!write-globals">
                    <directory name="src/App" />
                </restriction>',
                [
                    'src/Support/Context.php' => '<?php
                        namespace Support;

                        class Context
                        {
                            private static int $current = 0;

                            public function set(int $id): void
                            {
                                self::$current = $id;
                            }
                        }

                        class Base
                        {
                            public function m(): void
                            {
                            }
                        }

                        class X extends Base
                        {
                        }

                        final class XChild extends X
                        {
                            private static int $calls = 0;

                            #[\Override]
                            public function m(): void
                            {
                                self::$calls++;
                            }
                        }

                        class Y extends Base
                        {
                        }',
                    'src/App/Suppressed.php' => '<?php
                        namespace App;

                        use Support\Context;

                        final class Suppressed
                        {
                            private static int $n = 0;

                            public function statements(Context $c): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                self::$n = 2;

                                /** @psalm-suppress RestrictedCapability */
                                $c->set(1);
                            }

                            public function secondCall(Context $c): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                $c->set(1);
                                $c->set(2);
                            }

                            public function exactAfterSuppressed(\Support\Base $b): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                $b->m();
                                (new \Support\Base())->m();
                            }

                            public function sameReceiverLater(\Support\X $x, \Support\Y $y): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                $x->m();
                                $y->m();
                                $x->m();
                            }

                            public function compatibleAfterSuppressed(\Support\X $x, \Support\Base $b): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                $x->m();
                                $b->m();
                            }

                            public function siblingAfterSuppressed(\Support\X $x, \Support\Y $y): void
                            {
                                /** @psalm-suppress RestrictedCapability */
                                $x->m();
                                $y->m();
                            }

                            /** @psalm-suppress RestrictedCapability */
                            public function everything(Context $c): void
                            {
                                $c->set(1);
                                self::$n = 3;
                            }
                        }',
                ],
                true,
            ),
        );
    }

    /**
     * @param array<string, string> $files
     * @param ?list<string> $issue_types the issues to give, all when null
     * @return list<string>
     */
    private function analyze(
        string $restrictions,
        array $files,
        bool $find_unused_suppressions = false,
        ?array $issue_types = ['RestrictedCapability', 'UnusedPsalmSuppress'],
    ): array {
        $config = Config::loadFromXML(
            self::$base_dir,
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <extraFiles>
                    <directory name="vendor" />
                </extraFiles>
                <stubs>
                    <file name="stubs/Lib.phpstub" />
                </stubs>
                ' . ($restrictions !== ''
                    ? '<capabilityRestrictions>' . $restrictions . '</capabilityRestrictions>'
                    : '') . '
            </psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        $file_provider = new FakeFileProvider();

        foreach ($files as $path => $code) {
            $file_provider->registerFile(self::getFilePath($path), $code);
        }

        RuntimeCaches::clearAll();
        $project_analyzer = new ProjectAnalyzer($config, new Providers($file_provider, new FakeParserCacheProvider()));
        $project_analyzer->setPhpVersion('8.3', 'tests');

        if ($find_unused_suppressions) {
            $project_analyzer->trackUnusedSuppressions();
        }

        $project_analyzer->check(self::$base_dir);

        $issues = [];

        foreach ($files as $path => $_) {
            $file_issues = IssueBuffer::getIssuesDataForFile(self::getFilePath($path));
            // the issues of the calls are added after the analysis
            usort($file_issues, static fn(IssueData $a, IssueData $b): int => $a->from <=> $b->from);

            foreach ($file_issues as $issue) {
                if ($issue_types === null || in_array($issue->type, $issue_types, true)) {
                    $issues[] = $issue->file_name . ':' . $issue->line_from . ':' . $issue->column_from . ' '
                        . $issue->message;
                }
            }
        }

        return $issues;
    }

    private static function getFilePath(string $path): string
    {
        return self::$base_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * The issues with the paths as Psalm prints them, with the separator of the system
     *
     * @param list<string> $issues
     * @return list<string>
     * @psalm-pure
     */
    private static function withNativeSeparators(array $issues): array
    {
        return array_map(
            static fn(string $issue): string => (string) preg_replace_callback(
                '#\b(?:src|vendor)/[\w/]+\.php\b#',
                static fn(array $path): string => str_replace('/', DIRECTORY_SEPARATOR, $path[0]),
                $issue,
            ),
            $issues,
        );
    }
}
