<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\IssueBuffer;

use function basename;
use function sort;

/**
 * The initialisation pass of a class analyses the constructors of its ancestors with `$this` of its own class, and
 * MethodMutationMemo reuses what such an analysis gave for another class. In each case, the second sibling must not
 * reuse what the first one got: the issues are those of an analysis without the memo.
 */
final class MethodMutationMemoTest extends TestCase
{
    /**
     * @param array<string, string> $files
     * @param list<string> $issues
     */
    #[DataProvider('providerSiblings')]
    public function testSiblings(array $files, array $issues): void
    {
        $this->assertSame($issues, $this->analyzeFiles($files, false));
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     * @psalm-pure
     */
    public static function providerSiblings(): array
    {
        return [
            'reuse' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int $a;
                        protected string $s;

                        public function __construct() {
                            $this->a = 1;
                            $this->init();
                        }

                        private function init(): void {
                            $this->s = "s";
                        }
                    }

                    abstract class Middle extends Base {
                        protected int $m;

                        public function __construct() {
                            parent::__construct();
                            $this->m = 2;
                        }
                    }

                    final class First extends Middle {
                        private int $f;

                        public function __construct(int $f) {
                            parent::__construct();
                            $this->f = $f;
                        }
                    }

                    final class Second extends Middle {
                        private int $g;

                        public function __construct(int $g) {
                            parent::__construct();
                            $this->g = $g;
                        }
                    }'],
                [],
            ],
            'methodOverridden' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {}
                    }

                    final class First extends Base {
                        public function __construct() {
                            parent::__construct();
                        }

                        #[Override]
                        protected function init(): void {
                            $this->p = 1;
                        }
                    }

                    final class Second extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }'],
                [
                    'PropertyNotSetInConstructor somefile.php:23 Property Second::$p is not defined in constructor of Second or in any methods called in the constructor',
                    'PropertyNotSetInConstructor somefile.php:3 Property Base::$p is not defined in constructor of Base or in any methods called in the constructor',
                ],
            ],
            'staticMethodOverridden' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int|string $p;

                        public function __construct() {
                            $this->p = static::make();
                        }

                        public static function make(): int|string {
                            return 1;
                        }
                    }

                    final class First extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }

                        #[Override]
                        public static function make(): int {
                            return 1;
                        }
                    }

                    final class Second extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }

                        #[Override]
                        public static function make(): string {
                            return "s";
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:33 $this->i with declared type \'int\' cannot be assigned type \'string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:19 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:33 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                ],
            ],
            'constantOverridden' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        public const V = 1;

                        protected int $p;

                        public function __construct() {
                            $this->p = $this->self()::V;
                        }

                        protected function self(): static {
                            return $this;
                        }
                    }

                    final class First extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    final class Second extends Base {
                        public const V = "s";

                        public function __construct() {
                            parent::__construct();
                        }
                    }'],
                [
                    'InvalidClassConstantType somefile.php:23 The type "\'s\'" for Second::V does not satisfy the type "1" inherited from Base::V',
                    'InvalidPropertyAssignmentValue somefile.php:8 $this->p with declared type \'int\' cannot be assigned type \'\'s\'\'',
                    'MissingClassConstType somefile.php:3 Class constant "Base::V" should have a declared type.',
                    'MixedAssignment somefile.php:8 Unable to determine the type that $this->p is being assigned to',
                ],
            ],
            'issueNamingTheClassOfThis' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->p = 1;
                            $this->dyn = 1;
                        }
                    }

                    final class First extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    final class Second extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }'],
                [
                    'UndefinedThisPropertyAssignment somefile.php:7 Instance property Base::$dyn is not defined',
                    'UndefinedThisPropertyAssignment somefile.php:7 Instance property First::$dyn is not defined',
                    'UndefinedThisPropertyAssignment somefile.php:7 Instance property Second::$dyn is not defined',
                ],
            ],
            'pseudoProperty' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->p = $this->magic;
                        }

                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @property int $magic */
                    final class First extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    /** @property string $magic */
                    final class Second extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:6 $this->p with declared type \'int\' cannot be assigned type \'string\'',
                    'MixedAssignment somefile.php:6 Unable to determine the type that $this->p is being assigned to',
                    'UndefinedThisPropertyFetch somefile.php:6 Instance property Base::$magic is not defined',
                ],
            ],
            'mixin' => [
                ['somefile.php' => '<?php
                    final class IntHolder {
                        public int $magic = 1;
                    }

                    final class StringHolder {
                        public string $magic = "s";
                    }

                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->p = $this->magic;
                        }

                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @mixin IntHolder */
                    final class First extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    /** @mixin StringHolder */
                    final class Second extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:14 $this->p with declared type \'int\' cannot be assigned type \'string\'',
                    'MixedAssignment somefile.php:14 Unable to determine the type that $this->p is being assigned to',
                    'UndefinedThisPropertyFetch somefile.php:14 Instance property Base::$magic is not defined',
                ],
            ],
            'thisAsAValue' => [
                ['somefile.php' => '<?php
                    interface Marker {}

                    final class Kind {
                        /** @return ($o is Marker ? int : string) */
                        public static function of(object $o): int|string {
                            return $o instanceof Marker ? 1 : "s";
                        }
                    }

                    abstract class Base {
                        protected int|string $p;

                        public function __construct() {
                            $this->p = Kind::of($this);
                        }
                    }

                    final class First extends Base implements Marker {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }

                    final class Second extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:33 $this->i with declared type \'int\' cannot be assigned type \'string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:24 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:33 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                ],
            ],
            'classOfThis' => [
                ['somefile.php' => '<?php
                    interface Marker {}

                    final class Kind {
                        /**
                         * @param class-string $class
                         * @return ($class is class-string<Marker> ? int : string)
                         */
                        public static function of(string $class): int|string {
                            return is_a($class, Marker::class, true) ? 1 : "s";
                        }
                    }

                    abstract class Base {
                        protected int|string $p;

                        public function __construct() {
                            $this->p = Kind::of($this::class);
                        }
                    }

                    final class First extends Base implements Marker {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }

                    final class Second extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:36 $this->i with declared type \'int\' cannot be assigned type \'string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:27 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:36 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                ],
            ],
            'thisReturnedByACall' => [
                ['somefile.php' => '<?php
                    interface Marker {}

                    final class Kind {
                        /** @return ($o is Marker ? int : string) */
                        public static function of(object $o): int|string {
                            return $o instanceof Marker ? 1 : "s";
                        }
                    }

                    abstract class Base {
                        protected int|string $p;

                        public function __construct() {
                            $this->p = Kind::of($this->identity());
                        }

                        protected function identity(): static {
                            return $this;
                        }
                    }

                    final class First extends Base implements Marker {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }

                    final class Second extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->p;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:37 $this->i with declared type \'int\' cannot be assigned type \'string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:28 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:37 $this->i with declared type \'int\' cannot be assigned possibly different type \'int|string\'',
                ],
            ],
            'assertionOfAnInterface' => [
                ['somefile.php' => '<?php
                    interface Strings {
                        /** @psalm-assert-if-true string $this->x */
                        public function ready(): bool;
                    }

                    interface Ints {
                        /** @psalm-assert-if-true int $this->x */
                        public function ready(): bool;
                    }

                    abstract class Base {
                        protected mixed $x = null;

                        public function __construct() {
                            if (!$this->ready()) {
                                throw new RuntimeException();
                            }
                        }

                        public function ready(): bool {
                            return true;
                        }
                    }

                    final class First extends Base implements Strings {
                        private string $s;

                        public function __construct() {
                            parent::__construct();
                            $this->s = $this->x;
                        }
                    }

                    final class Second extends Base implements Ints {
                        private string $s;

                        public function __construct() {
                            parent::__construct();
                            $this->s = $this->x;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:40 $this->s with declared type \'string\' cannot be assigned type \'int\'',
                    'MixedAssignment somefile.php:31 Unable to determine the type that $this->s is being assigned to',
                    'MixedAssignment somefile.php:40 Unable to determine the type that $this->s is being assigned to',
                ],
            ],
            'arrayOfAKnownSize' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        /** @var non-empty-array<int> */
                        protected array $items = [1];
                        protected int $n = 0;

                        public function __construct() {
                            $this->n = count($this->items);
                        }
                    }

                    final class First extends Base {
                        private int $q;

                        public function __construct() {
                            if (count($this->items) !== 2) {
                                throw new RuntimeException();
                            }
                            parent::__construct();
                            $this->q = 1;
                        }
                    }

                    final class Second extends Base {
                        private int $q;

                        public function __construct() {
                            if (count($this->items) !== 3) {
                                throw new RuntimeException();
                            }
                            parent::__construct();

                            if ($this->n === 3) {
                                $this->q = 1;
                            }
                        }
                    }'],
                [],
            ],
            'templateArguments' => [
                ['somefile.php' => '<?php
                    /** @template T */
                    abstract class Base {
                        protected mixed $x = null;

                        public function __construct() {
                            $this->x = $this->get();
                        }

                        /** @return T */
                        protected function get(): mixed {
                            throw new LogicException();
                        }
                    }

                    /** @extends Base<int> */
                    final class First extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->x;
                        }
                    }

                    /** @extends Base<string> */
                    final class Second extends Base {
                        private int $i;

                        public function __construct() {
                            parent::__construct();
                            $this->i = $this->x;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:32 $this->i with declared type \'int\' cannot be assigned type \'string\'',
                    'MixedAssignment somefile.php:22 Unable to determine the type that $this->i is being assigned to',
                    'MixedAssignment somefile.php:32 Unable to determine the type that $this->i is being assigned to',
                ],
            ],
            'typeNamingTheClassOfThis' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected ?Base $copy = null;

                        public function __construct() {
                            $this->copy = $this->self();
                        }

                        protected function self(): static {
                            return $this;
                        }
                    }

                    final class First extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();

                            if ($this->copy instanceof First) {
                                $this->q = 1;
                            }
                        }
                    }

                    final class Second extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();

                            if ($this->copy instanceof Second) {
                                $this->q = 1;
                            }
                        }
                    }'],
                [],
            ],
            'propertySetBeforeTheCall' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int|string $v = 0;
                        protected int|string $w;

                        public function __construct() {
                            $this->w = $this->v;
                        }
                    }

                    final class First extends Base {
                        private string $s;

                        public function __construct() {
                            $this->v = "a";
                            parent::__construct();
                            $this->s = $this->w;
                        }
                    }

                    final class Second extends Base {
                        private string $s;

                        public function __construct() {
                            $this->v = 1;
                            parent::__construct();
                            $this->s = $this->w;
                        }
                    }'],
                [
                    'InvalidPropertyAssignmentValue somefile.php:27 $this->s with declared type \'string\' cannot be assigned type \'1\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:17 $this->s with declared type \'string\' cannot be assigned possibly different type \'int|string\'',
                    'PossiblyInvalidPropertyAssignmentValue somefile.php:27 $this->s with declared type \'string\' cannot be assigned possibly different type \'int|string\'',
                ],
            ],
            'propertyAnAssertionNames' => [
                ['somefile.php' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            if ($this->ready()) {
                                $this->p = 1;
                            }
                        }

                        /** @psalm-assert-if-true string $this->x */
                        abstract protected function ready(): bool;
                    }

                    abstract class Middle extends Base {
                        #[Override]
                        protected function ready(): bool {
                            return true;
                        }
                    }

                    final class First extends Middle {
                        private ?string $x;

                        public function __construct() {
                            $this->x = "s";
                            parent::__construct();
                        }
                    }

                    final class Second extends Middle {
                        private ?string $x;

                        public function __construct() {
                            $this->x = null;
                            parent::__construct();
                        }
                    }'],
                [
                    'PropertyNotSetInConstructor somefile.php:3 Property Base::$p is not defined in constructor of Base or in any methods called in the constructor',
                    'PropertyNotSetInConstructor somefile.php:31 Property Second::$p is not defined in constructor of Second or in any private or final methods called in the constructor',
                ],
            ],
            'functionOfTheRootFile' => [
                [
                    'base.php' => '<?php
                        abstract class Base {
                            protected int $p;

                            public function __construct() {
                                $this->p = helper();
                            }
                        }',
                    'first.php' => '<?php
                        function helper(): int {
                            return 1;
                        }

                        final class First extends Base {
                            public function __construct() {
                                parent::__construct();
                            }
                        }',
                    'second.php' => '<?php
                        function helper(): string {
                            return "s";
                        }

                        final class Second extends Base {
                            public function __construct() {
                                parent::__construct();
                            }
                        }',
                ],
                [
                    'InvalidPropertyAssignmentValue base.php:6 $this->p with declared type \'int\' cannot be assigned type \'string\'',
                    'MixedAssignment base.php:6 Unable to determine the type that $this->p is being assigned to',
                    'UndefinedFunction base.php:6 Function helper does not exist, consider enabling the allFunctionsGlobal config option if scanning legacy codebases',
                ],
            ],
        ];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_analyzer->setPhpVersion('8.3', 'tests');
    }

    public function testCodeUseGraphGetsTheEdgesOfEachSibling(): void
    {
        $this->analyzeFiles(['somefile.php' => '<?php
            abstract class Base {
                protected int $p;

                public function __construct() {
                    $this->init();
                }

                private function init(): void {
                    $this->p = 1;
                }
            }

            final class First extends Base {
                public function __construct() {
                    parent::__construct();
                }
            }

            final class Second extends Base {
                public function __construct() {
                    parent::__construct();
                }
            }'], true);

        $graph = $this->project_analyzer->getCodebase()->code_use_graph;

        foreach (['first', 'second'] as $class_name) {
            $this->assertArrayHasKey(
                CodeUseGraph::functionLikeNode($class_name . '::__construct'),
                $graph->getReferencingNodes(CodeUseGraph::functionLikeNode('base::init')),
            );
        }
    }

    /**
     * @param array<string, string> $files
     * @return list<string> the issues, as "type file:line message"
     */
    private function analyzeFiles(array $files, bool $record_edges): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_paths = [];

        foreach ($files as $file_name => $code) {
            $file_path = self::$src_dir_path . $file_name;
            $this->addFile($file_path, $code);
            $file_paths[$file_path] = $file_path;
        }

        // all scanned at once: scanning again clears the memo
        $codebase->addFilesToAnalyze($file_paths);

        $codebase->code_use_graph->record_edges = $record_edges;

        foreach ($files as $file_name => $_) {
            $this->analyzeFile(self::$src_dir_path . $file_name, new Context());
        }

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ' ' . basename($issue->file_path) . ':' . $issue->line_from . ' '
                    . $issue->message;
            }
        }

        sort($issues);

        return $issues;
    }
}
