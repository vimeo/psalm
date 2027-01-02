<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Perf\Collector;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\PropertyTypeProviderEvent;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Union;

use function array_column;
use function array_map;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class TypeAlgebraTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testInstanceofOnAUnionOfClassesKeepsAPropertyAProviderOfTheClassDoesNotType(): void
    {
        $this->project_analyzer->getCodebase()->properties->property_type_provider->registerClosure(
            'ManyToMany',
            static fn(PropertyTypeProviderEvent $event): ?Union => $event->getPropertyName() === 'mappedBy'
                ? Type::getString()
                : null,
        );

        $this->testValidCode(
            '<?php
                abstract class Owning {
                    public ?string $inversedBy = null;
                    public ?string $mappedBy = null;
                }
                final class OneToOne extends Owning {}
                final class ManyToMany extends Owning {}

                function narrowed(OneToOne|ManyToMany $assoc): string {
                    if ($assoc->inversedBy !== null) {
                        if ($assoc instanceof OneToOne) {
                            return $assoc->inversedBy;
                        }
                    }
                    return "";
                }',
            [],
            [],
            '8.0',
        );
    }

    public function testOffsetOfAPropertyAssignedInTheIfIsKnownAfterIt(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class Channels {
                    /** @var array<string, object> */
                    protected array $channels = [];

                    /** @param mixed $channel */
                    public function get($channel): object {
                        if (!isset($this->channels[$channel])) {
                            $this->channels[$channel] = new stdClass();
                        }

                        return $this->channels[$channel];
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // the offset is mixed where it is tested and assigned, not again where it is read after the if
        self::assertSame(
            ['MixedArrayOffset', 'MixedArrayOffset', 'MixedPropertyTypeCoercion'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testIssuesShowAComparisonWithoutWhatItComparesWith(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param list<int> $ids */
                function f(?string $id, array $ids): void {
                    if (!in_array($id, $ids, true)) {
                        echo "not in";
                    }
                }

                /**
                 * @param mixed $x
                 * @psalm-assert "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one" $x
                 */
                function assertOne($x): void {}

                function g(int $x): void {
                    assertOne($x);
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'Operand of type true is always truthy',
                'Type null|string for $id is never in-array-int',
                'Type int for $x is never '
                    . "'https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarte...'",
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testIssuesOfALongChainOfOrsExcludingEveryLiteral(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param "a"|"b"|"c"|"d"|"e" $s */
                function f(string $s, bool $b): bool {
                    return $s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e" || $b || $s === "a";
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                "RedundantConditionGivenDocblockType 4:84 Docblock-defined type 'e' for \$s is always 'e'",
                "RedundantConditionGivenDocblockType 4:28 Docblock-defined type 'e' for \$s is always 'e'",
                "DocblockTypeContradiction 4:104 Docblock-defined type never for \$s is never 'a'",
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':'
                    . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testIssuesOfALongChainOfOrsWithAnAssertionNestedInAnAssignment(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param 1|2|3|4|5 $i */
                function f(int $i, bool $b): bool {
                    return $i === 1 || ($z = $i === 2) || $i === 3 || $b || $i === 4;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                "RedundantConditionGivenDocblockType 4:59 Docblock-defined type 3|4|5 for \$i is never 2",
                "RedundantConditionGivenDocblockType 4:77 Docblock-defined type 4|5 for \$i is never 2",
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':'
                    . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testTernariesNestedInTheConditionOfATernaryArePastTheLimitOnlyWhereTheExpansionReachesThem(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $nested = static fn(int $count): string => str_repeat('(', $count - 1) . '$a ? $b : $c'
            . str_repeat(') ? $b : $c', $count - 1);
        $this->addFile(
            $file_path,
            '<?php
                function id(bool $b): bool {
                    return $b;
                }

                function atTheLimit(bool $a, bool $b, bool $c, ?string $x): string {
                    if ((' . $nested(8) . ') ? $x !== null : $x !== null) {
                        return $x;
                    }

                    return "";
                }

                function pastTheLimit(bool $a, bool $b, bool $c, ?string $x): string {
                    if ((' . $nested(9) . ') ? $x !== null : $x !== null) {
                        return $x;
                    }

                    return "";
                }

                function negatedPastTheLimit(bool $a, bool $b, bool $c, ?string $x): string {
                    if (!(' . $nested(9) . ') ? $x !== null : $x !== null) {
                        return $x;
                    }

                    return "";
                }

                function withAConstantArm(bool $a, bool $b, bool $c, ?string $x): string {
                    if ((' . $nested(9) . ') ? $x !== null : false) {
                        return $x;
                    }

                    return "";
                }

                function inACallArgument(bool $a, bool $b, bool $c, ?string $x): string {
                    if (id(' . $nested(9) . ') ? $x !== null : $x !== null) {
                        return $x;
                    }

                    return "";
                }

                function twoAtTheLimitSideBySide(bool $a, bool $b, bool $c, ?string $x): string {
                    if ((' . $nested(8) . ') && (' . $nested(8) . ') ? $x !== null : $x !== null) {
                        return $x;
                    }

                    return "";
                }',
        );

        Collector::start(null, []);

        try {
            $this->analyzeFile($file_path, new Context(), false);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        self::assertSame(
            [
                'NullableReturnStatement 16:32',
                'InvalidNullableReturnType 14:79',
                'NullableReturnStatement 24:32',
                'InvalidNullableReturnType 22:86',
                'NullableReturnStatement 48:32',
                'InvalidNullableReturnType 46:90',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':'
                    . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
        self::assertNotNull($result);
        self::assertSame(
            ['formula.expanded_ternary.condition_too_costly' => 3],
            array_column($result['caps'], 'count', 'name'),
        );
    }

    public function testStoredConditionWithTooManyClausesAssertsNothing(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $params = '';
        $ternary = 'false';

        // each ternary doubles the clauses
        for ($i = 0; $i < 11; $i++) {
            $params .= ", ?int \$a{$i}, bool \$b{$i}";
            $ternary = "(\$a{$i} === null ? \$b{$i} : $ternary)";
        }

        $this->addFile(
            $file_path,
            '<?php
                function f(?string $x' . $params . '): string {
                    $ok = $x !== null && ' . $ternary . ';
                    if ($ok) {
                        return $x;
                    }

                    return "";
                }',
        );

        Collector::start(null, []);

        try {
            $this->analyzeFile($file_path, new Context(), false);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        self::assertSame(
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
        self::assertNotNull($result);
        self::assertSame(1, array_column($result['caps'], 'count', 'name')['assignment.too_many_clauses'] ?? 0);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'propertyNarrowedBeforeASwitchATernaryOrATryIsKeptWhenNoBranchReassignsItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    function f(O $o, int $x): string {
                        if ($o->p === null) {
                            return "";
                        }

                        switch ($x) {
                            case 1:
                                echo 1;
                                break;
                        }

                        $_ = rand(0, 1) ? $o->p : null;

                        try {
                            echo $o->p->imm();
                        } catch (Exception $e) {
                            return $o->p->imm();
                        }

                        return $o->p->imm();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyNarrowedBeforeATernaryOrASwitchIsKeptWhenOnlyTheObjectIsNarrowed' => [
                'code' => '<?php
                    class B { public ?string $p = null; }
                    class C extends B { public ?string $p = null; }
                    function takesString(string $s): void {}

                    function ternary(B $b): void {
                        if ($b->p !== null) {
                            $_ = $b instanceof C ? 1 : 0;
                            takesString($b->p);
                        }
                    }

                    function matching(B $b): void {
                        if ($b->p !== null) {
                            switch (true) {
                                case $b instanceof C:
                                    echo 1;
                                    break;
                            }
                            takesString($b->p);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofNarrowingATemplateOfTheClassGivesItsPropertyAMorePreciseType' => [
                'code' => '<?php
                    interface I {
                        public static function foo(): array;
                    }

                    function h(ReflectionClass $c): array {
                        echo $c->name;
                        if ($c->isSubclassOf(I::class)) {
                            return $c->name::foo();
                        }
                        return [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofNarrowingAUnionOfClassesReadsThePropertyOfTheClassKept' => [
                'code' => '<?php
                    final class IntValue {
                        public function __construct(public int $value) {}
                    }

                    final class StringValue {
                        public function __construct(public string $value) {}
                    }

                    function f(IntValue|StringValue $v): bool {
                        $any = $v->value;
                        if ($v instanceof StringValue) {
                            return ctype_digit($v->value);
                        }
                        return $any > 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofNarrowingAnObjectKeepsWhatIsKnownOfItsProperties' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }

                    final class B extends A {}

                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function t(A $v): void {
                        if ($v->value) {
                            if ($v instanceof B && "yay" === $v->value->yay()) {
                                echo "yay";
                            }
                        }
                    }',
            ],
            'instanceofInANestedIfKeepsWhatIsKnownOfAProperty' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }
                    final class B extends A {}
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function nested(A $v): string {
                        if ($v->value) {
                            if ($v instanceof B) {
                                return $v->value->yay();
                            }
                        }
                        return "";
                    }',
            ],
            'instanceofAfterAnEarlyReturnKeepsWhatIsKnownOfAProperty' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }
                    final class B extends A {}
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function early(A $v): string {
                        if (!$v->value) {
                            return "";
                        }
                        if ($v instanceof B) {
                            return $v->value->yay();
                        }
                        return "";
                    }',
            ],
            'instanceofAfterAnAssignmentKeepsThePropertyType' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }
                    final class B extends A {}
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function assigned(A $v): string {
                        $v->value = new C();
                        if ($v instanceof B) {
                            return $v->value->yay();
                        }
                        return "";
                    }',
            ],
            'instanceofInAnElseifKeepsWhatIsKnownOfAProperty' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }
                    final class B extends A {}
                    final class D extends A {}
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function chain(A $v): string {
                        if (!$v->value) {
                            return "";
                        }
                        if ($v instanceof D) {
                            return "d";
                        } elseif ($v instanceof B) {
                            return $v->value->yay();
                        }
                        return "";
                    }',
            ],
            'negatedInstanceofInAnElseKeepsWhatIsKnownOfAProperty' => [
                'code' => '<?php
                    class A {
                        public ?C $value = null;
                    }
                    final class B extends A {}
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }

                    function otherwise(A $v): string {
                        if (!$v->value) {
                            return "";
                        }
                        if (!$v instanceof B) {
                            return "";
                        } else {
                            return $v->value->yay();
                        }
                    }',
            ],
            'instanceofReadsThePropertyASubclassRedeclares' => [
                'code' => '<?php
                    final class C {
                        public function yay(): string {
                            return "yay";
                        }
                    }
                    class A {
                        /** @var object */
                        public $value;
                        public function __construct() {
                            $this->value = new C();
                        }
                    }
                    final class B extends A {
                        /** @var C */
                        public $value;
                    }

                    function redeclared(A $v): string {
                        $before = $v->value;
                        if ($v instanceof B) {
                            return $v->value->yay();
                        }
                        return $before::class;
                    }',
                'assertions' => [],
                'ignored_issues' => ['NonInvariantDocblockPropertyType'],
            ],
            'instanceofOnAUnionOfClassesKeepsWhatIsKnownOfAPropertyTheyInherit' => [
                'code' => '<?php
                    abstract class Owning {
                        public ?string $inversedBy = null;
                    }
                    final class OneToOne extends Owning {}
                    final class ManyToMany extends Owning {}

                    function narrowed(OneToOne|ManyToMany $assoc): string {
                        if ($assoc->inversedBy !== null) {
                            if ($assoc instanceof OneToOne) {
                                return $assoc->inversedBy;
                            }
                        }
                        return "";
                    }

                    function otherwise(OneToOne|ManyToMany $assoc): string {
                        if ($assoc->inversedBy !== null) {
                            if ($assoc instanceof OneToOne) {
                                return "";
                            } else {
                                return $assoc->inversedBy;
                            }
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOnAUnionOfClassesKeepsWhatIsKnownOfAPropertyTheyInherit' => [
                'code' => '<?php
                    interface OneToOne {}

                    abstract class Mapping {
                        /** @psalm-assert-if-true Owning $this */
                        final public function isOwningSide(): bool {
                            return $this instanceof Owning;
                        }

                        /** @psalm-assert-if-true OneToOne $this */
                        final public function isOneToOne(): bool {
                            return $this instanceof OneToOne;
                        }
                    }
                    abstract class Owning extends Mapping {
                        public ?string $inversedBy = null;
                    }
                    final class OneToOneOwning extends Owning implements OneToOne {}
                    final class ManyToManyOwning extends Owning {}
                    final class OneToOneInverse extends Mapping implements OneToOne {}

                    function f(OneToOneOwning|ManyToManyOwning|OneToOneInverse $assoc): string {
                        if ($assoc->isOwningSide() && $assoc->inversedBy !== null) {
                            if ($assoc->isOneToOne()) {
                                return $assoc->inversedBy;
                            }
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofOnAUnionOfClassesReadsThePropertyTypeTheNarrowedClassDocuments' => [
                'code' => '<?php
                    abstract class Base {
                        public ?string $p = null;
                    }
                    /** @property string $p */
                    final class A extends Base {}
                    final class B extends Base {}

                    function takesString(string $s): void {}

                    function f(A|B $x): ?string {
                        $before = $x->p;
                        if ($x instanceof A) {
                            takesString($x->p);
                        }
                        return $before;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofOnAUnionOfClassesReadsAStaticPropertyTypeForTheNarrowedClass' => [
                'code' => '<?php
                    abstract class Node {
                        /** @var ?static */
                        public ?Node $next = null;
                    }
                    final class First extends Node {}
                    final class Second extends Node {}

                    function f(First|Second $n): ?First {
                        $before = $n->next;
                        if ($n instanceof First) {
                            return $n->next;
                        }
                        return $before instanceof First ? $before : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofOnASingleClassKeepsWhatIsKnownOfAStaticProperty' => [
                'code' => '<?php
                    abstract class Node {
                        /** @var ?static */
                        public ?Node $next = null;

                        public function name(): string {
                            return "n";
                        }
                    }
                    final class First extends Node {}

                    function f(Node $n): string {
                        if ($n->next !== null) {
                            if ($n instanceof First) {
                                return $n->next->name();
                            }
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofOnASingleClassKeepsWhatIsKnownOfAPropertyItDocuments' => [
                'code' => '<?php
                    /** @property ?string $p */
                    class Holder {
                        public ?string $p = null;
                    }

                    function h(Holder $o): int {
                        if ($o->p !== null) {
                            if ($o instanceof Countable) {
                                return strlen($o->p);
                            }
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'instanceofOnAUnionOfClassesReadsASelfPropertyOfASharedTraitForTheNarrowedClass' => [
                'code' => '<?php
                    trait Linked {
                        /** @var ?self */
                        public $link = null;
                    }
                    final class TA {
                        use Linked;
                    }
                    final class TB {
                        use Linked;
                    }

                    function f(TA|TB $x): ?TA {
                        $before = $x->link;
                        if ($x instanceof TA) {
                            return $x->link;
                        }
                        return $before instanceof TA ? $before : null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType'],
                'php_version' => '8.0',
            ],
            'instanceofOnAUnionOfClassesReadsAKeyOfAStaticConstantForTheNarrowedClass' => [
                'code' => '<?php
                    abstract class Base {
                        /** @var array<string, int> */
                        public const MAP = ["a" => 1, "b" => 2];

                        /** @var key-of<static::MAP>|null */
                        public ?string $k = null;
                    }
                    final class CA extends Base {
                        /** @var array{a: int} */
                        public const MAP = ["a" => 1];
                    }
                    final class CB extends Base {
                        /** @var array{b: int} */
                        public const MAP = ["b" => 1];
                    }

                    /** @return "a"|null */
                    function g(CA|CB $x): ?string {
                        if ($x->k !== null) {
                            if ($x instanceof CA) {
                                return $x->k;
                            }
                        }
                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofForgetsTheResultOfAMethodASubclassMayOverride' => [
                'code' => '<?php
                    class A {
                        /** @psalm-mutation-free */
                        public function value(): ?string {
                            return null;
                        }
                    }
                    final class B extends A {
                        /** @psalm-mutation-free */
                        public function value(): string {
                            return "b";
                        }
                    }

                    function method(A $v): string {
                        if ($v->value() === null && $v instanceof B) {
                            return $v->value();
                        }
                        return "";
                    }',
            ],
            'falsyStoredConditionThatReadsTheVariableItselfDoesNotNarrow' => [
                'code' => '<?php
                    final class Node {}

                    function selfRef(?Node $x, bool $ok): void {
                        $ok = $x !== null && $ok;
                        if (!$ok) {
                            if ($x !== null) {
                                echo "reachable";
                            }
                        }
                    }',
            ],
            'falsyStoredConditionNarrowsToItsNegation' => [
                'code' => '<?php
                    final class Node {}
                    final class Leaf {}

                    function takesNode(Node $n): void {}
                    function takesLeaf(Leaf $l): void {}

                    function earlyReturn(?Node $initial): void {
                        $missing = $initial === null;
                        if ($missing) {
                            return;
                        }
                        takesNode($initial);
                    }

                    function negatedFlag(?Node $initial): void {
                        $missing = $initial === null;
                        if (!$missing) {
                            takesNode($initial);
                        }
                    }

                    function elseOfAnInstanceofFlag(Node|Leaf $n): void {
                        $is_node = $n instanceof Node;
                        if ($is_node) {
                            takesNode($n);
                        } else {
                            takesLeaf($n);
                        }
                    }

                    function orFlag(?Node $a, ?Node $b): void {
                        $either = $a === null || $b === null;
                        if ($either) {
                            return;
                        }
                        takesNode($a);
                        takesNode($b);
                    }

                    function andFlag(?Node $a, ?Node $b): void {
                        $both = $a !== null && $b !== null;
                        if (!$both) {
                            /** @psalm-check-type-exact $a = Node|null */;
                            return;
                        }
                        takesNode($a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringCheckedInTheRightOperandOfAnOrKeepsTheTypeOfANullCoalescedOffset' => [
                'code' => '<?php
                    final class VO {
                        public function __construct(
                            private readonly string|null $value
                        ) {
                        }
                    }

                    /** @var array{key?: mixed} */
                    $array = [];

                    $value = $array[\'key\'] ?? null;

                    if (
                        ($value !== null && ! is_string($value))
                        ||
                        (is_string($value) && empty($value))
                    ) {
                        throw new \\Exception();
                    }

                    new VO($value);',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'RiskyTruthyFalsyComparison'],
                'php_version' => '8.1',
            ],
            'isArrayAndNotListThatDoesNotHoldKeepsTheOtherTypesOfTheUnion' => [
                'code' => '<?php
                    function test(array|int $value): void {
                        if (is_array($value) && !array_is_list($value)) {
                            return;
                        }

                        if (is_array($value)) {
                            echo "array";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIdenticalKeepsNullOfBothOperandsWhereTheyDiffer' => [
                'code' => '<?php
                    function f(int|null $a, string|null $b): void {
                        if ($a !== $b) {
                            /** @psalm-check-type-exact $a = int|null */
                            /** @psalm-check-type-exact $b = null|string */
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            /** @psalm-check-type-exact $b = null|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalKeepsFalseOfBothOperandsWhereTheyDiffer' => [
                'code' => '<?php
                    function f(array|false $a, string|false $b): void {
                        if ($a !== $b) {
                            /** @psalm-check-type-exact $a = array<array-key, mixed>|false */
                            /** @psalm-check-type-exact $b = false|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalKeepsNullOfAScalarWhereTheyDiffer' => [
                'code' => '<?php
                    /**
                     * @param \'int\'|\'string\' $scalar
                     * @param \'int\'|\'string\'|null $other
                     */
                    function f($scalar, $other): void {
                        if ($scalar !== $other) {
                            /** @psalm-check-type-exact $other = \'int\'|\'string\'|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'anOrOperandRepeatingAnEarlierOneAfterWhatMayChangeItIsNotReported' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        public function bump(): bool {
                            $this->n++;
                            return false;
                        }
                    }

                    function viaCall(Counter $c): bool {
                        return $c->n === 1 || $c->bump() || $c->n === 1;
                    }

                    function viaAssignment(string $s): void {
                        if ($s === "a" || ($s = strtolower($s)) === "" || $s === "a") {
                            echo $s;
                        }
                    }

                    function viaByReference(string $s): void {
                        if ($s === "a" || settype($s, "string") || $s === "a") {
                            echo "reached";
                        }
                    }

                    function insideAnAnd(string $s, bool $b): void {
                        if (($b && $s === "a") || $s === "a") {
                            echo "reached";
                        }
                    }

                    function otherValues(string $s): void {
                        if ($s === "a" || $s === "b" || $s === "c") {
                            echo "reached";
                        }
                    }

                    final class Box {
                        public ?int $v = null;

                        public function fill(): bool {
                            $this->v = 1;
                            return true;
                        }

                        public function repeatedAfterACallOfItsOwn(): int {
                            if ($this->v === 1 || ($this->fill() && $this->v === 1)) {
                                return 1;
                            }

                            return 0;
                        }
                    }

                    /** @param "a"|"b" $s */
                    function impossibleAndSuppressed(string $s): void {
                        /** @psalm-suppress DocblockTypeContradiction */
                        if ($s === "a" || $s === "a") {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.2',
            ],
            'assertionOfADocblockNotIdenticalIsNotNegated' => [
                'code' => '<?php
                    /** @psalm-assert-if-true !=string $x */
                    function notStr(mixed $x): bool {
                        return !is_string($x);
                    }

                    function g(int|string|null $x): void {
                        if (!notStr($x)) {
                            /** @psalm-check-type-exact $x = int|null|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'equalityAssertionOfADocblockOnALiteralIsNotNegated' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =5 $x */
                    function isFiveSometimes(mixed $x): bool {
                        return $x === 5 && rand(0, 1) === 1;
                    }

                    /** @psalm-assert-if-true !=5 $x */
                    function isNotFiveSometimes(mixed $x): bool {
                        return $x !== 5 && rand(0, 1) === 1;
                    }

                    /** @psalm-assert-if-true ~5 $x */
                    function equalsFiveSometimes(mixed $x): bool {
                        return $x === 5 && rand(0, 1) === 1;
                    }

                    /** @param 1|5 $i */
                    function f(int $i): void {
                        if (isFiveSometimes($i)) {
                            /** @psalm-check-type-exact $i = 5 */
                        } else {
                            /** @psalm-check-type-exact $i = 1|5 */
                        }

                        if (isNotFiveSometimes($i)) {
                            /** @psalm-check-type-exact $i = 1 */
                        } else {
                            /** @psalm-check-type-exact $i = 1|5 */
                        }

                        if (!equalsFiveSometimes($i)) {
                            /** @psalm-check-type-exact $i = 1|5 */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'equalityAssertionIfFalseOfADocblockSaysNothingWhereTheCallIsTrue' => [
                'code' => '<?php
                    /** @psalm-assert-if-false =\'\' $addon */
                    function exists(mixed $addon): bool {
                        return is_string($addon) && $addon !== \'\' && rand(0, 1) === 1;
                    }

                    /** @psalm-assert-if-false !=\'\' $addon */
                    function isEmptySometimes(mixed $addon): bool {
                        return !(is_string($addon) && $addon !== \'\' && rand(0, 1) === 1);
                    }

                    function f(string $s): void {
                        if (exists($s)) {
                            /** @psalm-check-type-exact $s = string */
                        } else {
                            /** @psalm-check-type-exact $s = \'\' */
                        }

                        if (isEmptySometimes($s)) {
                            /** @psalm-check-type-exact $s = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'equalityAssertionIfFalseOfADocblockOnAnOffsetSaysNothingWhereTheCallIsTrue' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $arr
                     * @psalm-assert-if-false =\'\' $arr[$key]
                     */
                    function existsAt(array $arr, string $key): bool {
                        return isset($arr[$key]) && $arr[$key] !== \'\' && rand(0, 1) === 1;
                    }

                    /** @param array{k: string} $a */
                    function f(array $a): void {
                        if (existsAt($a, \'k\')) {
                            /** @psalm-check-type-exact $a = array{k: string} */
                        } else {
                            /** @psalm-check-type-exact $a = array{k: \'\'} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'comparisonAfterAnEqualityAssertionOfADocblockIsNotContradicted' => [
                'code' => '<?php
                    /** @psalm-assert-if-true =5 $x */
                    function isFiveSometimes(mixed $x): bool {
                        return $x === 5 && rand(0, 1) === 1;
                    }

                    /** @param 1|5 $i */
                    function f(int $i): void {
                        if (isFiveSometimes($i) || $i === 5) {
                            return;
                        }

                        /** @psalm-check-type-exact $i = 1 */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalToAnArrayKeepsTheNonArrayOfTheOtherOperand' => [
                'code' => '<?php
                    /** @param bool|list<string> $skip */
                    function k($skip): void {
                        if (is_array($skip) && [\'*\'] !== $skip) {
                        } else {
                            /** @psalm-check-type-exact $skip = bool|list{\'*\'} */
                        }

                        if (!is_array($skip) || [\'*\'] === $skip) {
                            /** @psalm-check-type-exact $skip = bool|list{\'*\'} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalToAListAfterArrayIsListKeepsTheArrayInTheElse' => [
                'code' => '<?php
                    /** @return array<string> */
                    function g(): array {
                        return [];
                    }

                    $x = g();

                    if (array_is_list($x) && [\'*\'] !== $x) {
                        $r = 0;
                    } else {
                        $r = $x;
                    }',
                'assertions' => [
                    '$r===' => '0|array<array-key, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIdenticalToAListAfterIsArrayAndArrayIsListKeepsTheArrayAfterTheExit' => [
                'code' => '<?php
                    /** @return array<string>|false */
                    function g() {
                        return false;
                    }

                    $x = g();

                    if (is_array($x) && array_is_list($x) && [\'*\'] !== $x) {
                        exit;
                    }

                    $r = $x;',
                'assertions' => [
                    '$r===' => 'array<array-key, string>|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIdenticalKeepsTheArrayKeyOfAVariableComparedWithANullableString' => [
                'code' => '<?php
                    /** @param array-key $dir */
                    function t($dir, ?string $skip): void {
                        if ($dir !== $skip) {
                            /** @psalm-check-type-exact $dir = array-key */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalOfTwoPartiallyOverlappingUnionsKeepsBothUnions' => [
                'code' => '<?php
                    function h(int|string $a, string|bool $b): string {
                        if ($a !== $b) {
                            return "";
                        }

                        /** @psalm-check-type-exact $a = int|string */
                        /** @psalm-check-type-exact $b = bool|string */
                        return (string) $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalOfAnOrChainGivesTheOperandsTheTypeOfTheComparedValues' => [
                'code' => '<?php
                    /** @param array<string, mixed> $metadata */
                    function check(array $metadata, string $command): string {
                        $version = $metadata["version"] ?? null;
                        $metadataCommand = $metadata["command"] ?? null;
                        $reason = $metadata["reason"] ?? null;

                        if ($version !== 1 || $metadataCommand !== $command || $reason !== "OK") {
                            throw new Exception("unexpected");
                        }

                        /** @psalm-check-type-exact $version = 1 */
                        /** @psalm-check-type-exact $metadataCommand = string */
                        /** @psalm-check-type-exact $reason = "OK" */
                        return $metadataCommand;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'notIdenticalOfAFalsableValueKeepsTheNarrowingToFalse' => [
                'code' => '<?php
                    function eqFalse(string|false|null $a): string {
                        if ($a === false) {
                            /** @psalm-check-type-exact $a = false */
                            return "no";
                        }

                        /** @psalm-check-type-exact $a = string|null */
                        return (string) $a;
                    }

                    function sameFalsable(string|false $a, string|false $b): string {
                        if ($a !== $b) {
                            return "different";
                        }

                        /** @psalm-check-type-exact $a = false|string */
                        return "same";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'notIdenticalKeepsTheIgnoredFalseOfTheNarrowedVariable' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function path(string $p): string|false {
                        return $p === "" ? false : $p;
                    }

                    /** @return non-empty-string|false */
                    function other(string $p) {
                        return $p === "" ? false : $p;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(): void {
                        $file = path("a");

                        if (other("b") !== $file) {
                            return;
                        }

                        takesString($file);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalToAStringVariableThenExitingGivesTheString' => [
                'code' => '<?php
                    /** @param mixed $b */
                    function f(string $a, $b): string {
                        if ($b !== $a) {
                            throw new Exception("not equal");
                        }

                        /** @psalm-check-type-exact $b = string */

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalWithTheTypedVariableOnTheLeftGivesTheString' => [
                'code' => '<?php
                    /** @param mixed $b */
                    function f(string $a, $b): string {
                        if ($a !== $b) {
                            throw new Exception("not equal");
                        }

                        /** @psalm-check-type-exact $b = string */

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalOfTwoUnionsKeepsTheUnion' => [
                'code' => '<?php
                    function f(int|string $a, int|string $b): int|string {
                        if ($a !== $b) {
                            return 0;
                        }

                        /** @psalm-check-type-exact $a = int|string */
                        /** @psalm-check-type-exact $b = int|string */

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'notIdenticalElseBranchOfAnUnrelatedPairIsUnchanged' => [
                'code' => '<?php
                    function f(string $a, string $b): string {
                        if ($a !== $b) {
                            return $a;
                        }

                        /** @psalm-check-type-exact $b = string */

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'aTernaryBranchKnowsTheOrOfItsCondition' => [
                'code' => '<?php
                    final class A {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?A $a, ?A $b): int {
                        return $a !== null || $b !== null ? ($a === null ? $b->get() : 1) : 0;
                    }',
            ],
            'aTernaryBranchKnowsTheNegatedAndOfItsCondition' => [
                'code' => '<?php
                    final class A {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?A $a, ?A $b): int {
                        return !($a === null && $b === null) ? ($a === null ? $b->get() : 1) : 0;
                    }',
            ],
            'aTernaryBranchKnowsTheOrInAnAndOfItsCondition' => [
                'code' => '<?php
                    final class A {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?A $a, ?A $b, bool $c): int {
                        return ($a !== null || $b !== null) && $c ? ($a === null ? $b->get() : 1) : 0;
                    }',
            ],
            'aTernaryBranchDoesNotCheckAgainTheConditionOfTheTernaryInACoalesce' => [
                'code' => '<?php
                    function f(?string $id, array $vars): mixed {
                        return $id !== null ? $vars[$id] ?? null : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aTernaryBranchDoesNotCheckAgainTheConditionOfTheTernaryInANestedTernary' => [
                'code' => '<?php
                    function f(int $n): string {
                        return $n > 0 ? ($n === 1 ? "a" : "b") : "c";
                    }',
            ],
            'aTernaryConditionOnAnOffsetOfAVariableSetInALoopNarrowsIt' => [
                'code' => '<?php
                    function f(array $files): string {
                        foreach ($files as $file) {
                            echo (string) $file;
                        }

                        return isset($file["a"]) && is_string($file["a"]) ? $file["a"] : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'theNegatedTernaryConditionOnAnOffsetOfAVariableSetInALoopNarrowsIt' => [
                'code' => '<?php
                    /** @param list<array<string, mixed>> $files */
                    function f(array $files): string {
                        foreach ($files as $file) {
                            echo count($file);
                        }

                        return !isset($file["a"]) ? "" : (is_string($file["a"]) ? $file["a"] : "");
                    }',
            ],
            'isAAndItsNegationAreDifferentConditions' => [
                'code' => '<?php
                    final class A {}
                    function f(object $a, ?int $b): void {
                        if (!is_a($a, A::class) && $b === null) {
                            return;
                        }
                        if (is_a($a, A::class)) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo "is_a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAIsStillTheNegationOfNotIsA' => [
                'code' => '<?php
                    final class A {}
                    function f(object $a, ?int $b): void {
                        if (is_a($a, A::class) && $b === null) {
                            return;
                        }
                        if (is_a($a, A::class)) {
                            /** @psalm-check-type-exact $b = int */
                            echo "is_a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'definedAndItsNegationAreDifferentConditions' => [
                'code' => '<?php
                    function f(?int $b): void {
                        if (!defined("FOO") && $b === null) {
                            return;
                        }
                        if (defined("FOO")) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo "defined";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'definedIsStillTheNegationOfNotDefined' => [
                'code' => '<?php
                    function f(?int $b): void {
                        if (defined("FOO") && $b === null) {
                            return;
                        }
                        if (defined("FOO")) {
                            /** @psalm-check-type-exact $b = int */
                            echo "defined";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIssetIsNotItsOwnNegation' => [
                'code' => '<?php
                    /** @param array<string, int> $arr */
                    function f(array $arr, bool $x, bool $y): void {
                        if ((!isset($arr["k"]) || $x) && (!isset($arr["k"]) || $y) && ($x || $y)) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $arr = array<string, int> */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIssetIsTheNegationOfIsset' => [
                'code' => '<?php
                    /** @param array<string, int> $arr */
                    function f(array $arr, bool $x): void {
                        if ((isset($arr["k"]) || $x) && (!isset($arr["k"]) || $x)) {
                            /** @psalm-check-type-exact $x = true */
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayOfAnotherArrayOfTheSameTypeIsADifferentCondition' => [
                'code' => '<?php
                    /**
                     * @param list<string> $allowed
                     * @param list<string> $other
                     */
                    function f(string $a, array $allowed, array $other, ?int $b): void {
                        if (in_array($a, $allowed, true) && $b === null) {
                            return;
                        }
                        if (in_array($a, $other, true)) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo "in";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayOfTwoCallsIsADifferentCondition' => [
                'code' => '<?php
                    /** @return list<string> */
                    function getList(): array {
                        return [];
                    }
                    function f(string $a, ?int $b): void {
                        if (in_array($a, getList(), true) && $b === null) {
                            return;
                        }
                        if (in_array($a, getList(), true)) {
                            /** @psalm-check-type-exact $b = int|null */
                            echo "in";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'orOperandRepeatingAConditionOnAnotherItemIsNoParadox' => [
                'code' => '<?php
                    /** @param array<int, int> $a */
                    function increment(array $a, int $i): void {
                        if ($a[$i] === 1 || $i++ > 5 || $a[$i] === 1) {
                            echo 1;
                        }
                    }

                    /** @param array<string, int> $a */
                    function assign(array $a, string $k, string $l): void {
                        if (isset($a[$k]) || ($k = $l) === "" || isset($a[$k])) {
                            echo 1;
                        }
                    }

                    /** @param array<string, int> $a */
                    function assignInTheOperand(array $a, string $k, string $l): void {
                        if (isset($a[$k]) || (($k = $l) !== "" && isset($a[$k]))) {
                            echo 1;
                        }
                    }

                    /** @param array<string, array{n: int}> $a */
                    function nested(array $a, string $k, string $l): void {
                        if ($a[$k]["n"] === 1 || ($k = $l) === "" || $a[$k]["n"] === 1) {
                            echo 1;
                        }
                    }',
            ],
            'orOperandRepeatingOnlyAnInArrayConditionIsNoParadox' => [
                'code' => '<?php
                    /** @param list<string> $allowed */
                    function f(string $a, array $allowed, ?int $b): void {
                        if (!in_array($a, $allowed, true)) {
                            return;
                        }
                        if (!in_array($a, $allowed, true) || $b === null) {
                            echo "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchingAnotherPatternThatRemovesTheSameTaintsIsADifferentCondition' => [
                'code' => '<?php
                    function f(string $value): int {
                        if ("transparent" === $value) {
                            return 0;
                        }
                        if (preg_match("/^light-dark\\((.+)\\)$/s", $value)) {
                            return 1;
                        }
                        if (preg_match("/^color-mix\\((.+)\\)$/s", $value)) {
                            return 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchingTwoPatternsThatRemoveTheSameTaintsIsNotRedundant' => [
                'code' => '<?php
                    function f(string $v): int {
                        if (preg_match(\'/^a\((.+)\)$/s\', $v) && preg_match(\'/^b\((.+)\)$/s\', $v)) {
                            return 1;
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notMatchingTwoPatternsThatRemoveTheSameTaintsIsNotRedundant' => [
                'code' => '<?php
                    function f(string $v): int {
                        if (!preg_match(\'/^a\((.+)\)$/s\', $v) && !preg_match(\'/^b\((.+)\)$/s\', $v)) {
                            return 1;
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'startingWithTwoPrefixesThatFixTheUrlSchemeIsNotRedundant' => [
                'code' => '<?php
                    function f(string $u): int {
                        if (str_starts_with($u, "https://") && str_starts_with($u, "https://example.com/")) {
                            return 1;
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonWithAValueThatChangedIsForgotten' => [
                'code' => '<?php
                    final class C {
                        public string $p = "";

                        public function change(): void {
                            $this->p = "other";
                        }

                        public function f(string $x, ?int $b): void {
                            if ($x === $this->p || $b !== null) {
                                $this->change();
                                if ($x !== $this->p) {
                                    /** @psalm-check-type-exact $b = int|null */
                                    echo 1;
                                }
                            }
                        }
                    }

                    /** @param list<string> $arr */
                    function inArray(string $a, array $arr, ?int $b): void {
                        if (in_array($a, $arr, true) || $b !== null) {
                            $arr[] = "q";
                            if (!in_array($a, $arr, true)) {
                                /** @psalm-check-type-exact $b = int|null */
                                echo 1;
                            }
                        }
                    }

                    function reassigned(string $x, string $y, string $z, ?int $b): void {
                        if ($x === $y || $b !== null) {
                            $y = $z;
                            if ($x !== $y) {
                                /** @psalm-check-type-exact $b = int|null */
                                echo 1;
                            }
                        }
                    }

                    function reassignedInABranch(string $x, string $y, ?int $b, bool $c): void {
                        if ($x === $y || $b !== null) {
                            if ($c) {
                                $y = "a";
                            }
                            if ($x !== $y) {
                                /** @psalm-check-type-exact $b = int|null */
                                echo 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonWithAnUnchangedValueIsKept' => [
                'code' => '<?php
                    final class A {
                        public function m(): void {}
                    }

                    function f(string $x, string $y, ?int $b): void {
                        if ($x === $y || $b !== null) {
                            $z = 1;
                            if ($x !== $y) {
                                /** @psalm-check-type-exact $b = int */
                                echo $z;
                            }
                        }
                    }

                    /** @param A $p */
                    function narrowedByACall(A $o, $p, ?int $b): void {
                        if ($o === $p || $b !== null) {
                            $p->m();
                            if ($o !== $p) {
                                /** @psalm-check-type-exact $b = int */
                                echo 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayOfTheSameArrayIsTheSameCondition' => [
                'code' => '<?php
                    /** @param list<string> $allowed */
                    function f(string $a, array $allowed, ?int $b): void {
                        if (in_array($a, $allowed, true) && $b === null) {
                            return;
                        }
                        if (in_array($a, $allowed, true)) {
                            /** @psalm-check-type-exact $b = int */
                            echo "in";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalToOneOfTwoArraysOfDifferentShapesKeepsBoth' => [
                'code' => '<?php
                    /**
                     * @param array{id: int} $row
                     * @param array{error: string} $failure
                     */
                    function f(array $x, array $row, array $failure): void {
                        if ($x === $row || $x === $failure) {
                            /** @psalm-check-type-exact $x = array{error: string}|array{id: int} */
                            echo "identical";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIdenticalToAnotherStringIsNotTheNegationOfIdentical' => [
                'code' => '<?php
                    function f(string $a, string $b, string $c, ?int $n): void {
                        if ($a === $b && ($a !== $c || $n !== null)) {
                            /** @psalm-check-type-exact $n = int|null */
                            echo "identical";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIdenticalToAnotherCallIsNotTheNegationOfIdentical' => [
                'code' => '<?php
                    function getString(): string {
                        return "";
                    }
                    function f(string $a, ?int $n): void {
                        if ($a === getString() && ($a !== getString() || $n !== null)) {
                            /** @psalm-check-type-exact $n = int|null */
                            echo "identical";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notLooselyEqualToAnotherObjectIsNotTheNegationOfLooselyEqual' => [
                'code' => '<?php
                    final class A {}
                    function f(A $a, A $b, A $c, ?int $n): void {
                        if ($a == $b && ($a != $c || $n !== null)) {
                            /** @psalm-check-type-exact $n = int|null */
                            echo "equal";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIdenticalToTheSameStringIsTheNegationOfIdentical' => [
                'code' => '<?php
                    function f(string $a, string $b, ?int $n): void {
                        if ($a === $b && ($a !== $b || $n !== null)) {
                            /** @psalm-check-type-exact $n = int */
                            echo "identical";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notLooselyEqualToTheSameObjectIsTheNegationOfLooselyEqual' => [
                'code' => '<?php
                    final class A {}
                    function f(A $a, A $b, ?int $n): void {
                        if ($a == $b && ($a != $b || $n !== null)) {
                            /** @psalm-check-type-exact $n = int */
                            echo "equal";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'longStringLiteralsSharingTheirStartAreNotEachOthersNegation' => [
                'code' => '<?php
                    const ONE = "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one";
                    const TWO = "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-two";
                    function f(string $x, bool $y): void {
                        if (($x === ONE || $x !== TWO) && $y) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $y = bool */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aLongStringLiteralIsTheNegationOfItself' => [
                'code' => '<?php
                    const ONE = "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one";
                    function f(string $x, bool $y): void {
                        if (($x === ONE || $x !== ONE) && $y) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $y = false */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedLongStringLiteralsSharingTheirStartAreNotEachOthersNegation' => [
                'code' => '<?php
                    /** @psalm-assert-if-true "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one" $x */
                    function isOne(string $x): bool {
                        return $x === "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one";
                    }
                    /** @psalm-assert-if-true "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-two" $x */
                    function isTwo(string $x): bool {
                        return $x === "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-two";
                    }
                    function f(string $x, ?int $b): void {
                        if (isOne($x) || $b !== null) {
                            if (!isTwo($x)) {
                                /** @psalm-check-type-exact $b = int|null */
                                echo "not two";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anAssertedLongStringLiteralIsTheNegationOfItself' => [
                'code' => '<?php
                    /** @psalm-assert-if-true "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one" $x */
                    function isOne(string $x): bool {
                        return $x === "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-one";
                    }
                    /** @psalm-assert-if-true "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-two" $x */
                    function isTwo(string $x): bool {
                        return $x === "https://example.org/api/v2/organisations/acme/projects/psalm/reports/2026/quarterly/summary-two";
                    }
                    function f(string $x, ?int $b): void {
                        if (isOne($x) || $b !== null) {
                            if (!isOne($x)) {
                                /** @psalm-check-type-exact $b = int */
                                echo "not one";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignedTypeChecksOfAnOrNarrowToEitherType' => [
                'code' => '<?php
                    function f(mixed $x): void {
                        if (($ok = is_int($x)) || ($ok = is_string($x))) {
                            /** @psalm-check-type-exact $x = int|string */
                            echo "yes";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anAssignedTypeCheckOrAnotherConditionDoesNotNarrow' => [
                'code' => '<?php
                    function f(mixed $x, bool $y): void {
                        if (($ok = is_int($x)) || $y) {
                            /** @psalm-check-type-exact $x = mixed */
                            echo $ok ? "yes" : "no";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theElseOfAnAndWithAnOperandThatAssertsNothingWhenFalseDoesNotNarrowTheOtherOperand' => [
                'code' => '<?php
                    function f(?int $userId, ?string $filter, string $name): void {
                        if ($userId !== null && ($filter === null || !str_contains($name, $filter))) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $userId = int|null */
                            if ($userId !== null) {
                                /** @psalm-check-type-exact $filter = string */
                                echo "reached";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anEarlyReturnOnAnOrWithAnOperandThatAssertsNothingWhenFalseStillNarrows' => [
                'code' => '<?php
                    function f(?string $filter, string $name): void {
                        if ($filter === null || !str_contains($name, $filter)) {
                            return;
                        }
                        /** @psalm-check-type-exact $filter = string */
                        echo $filter;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theElseOfAConditionComparedToFalseDoesNotAssertWhatItsNegationLeftOut' => [
                'code' => '<?php
                    function f(?int $a, string $s, string $t): void {
                        if (($a === null || !($s === $t)) === false) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pastAnEarlyReturnOnAnOrComparedToFalseItsNonLiteralEqualityIsKept' => [
                'code' => '<?php
                    function f(?int $a, string $b, string $c): void {
                        if (($a === null || $b === $c) === false) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo "past";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theElseOfAnOrWithANonLiteralEqualityStillNarrowsTheOtherOperand' => [
                'code' => '<?php
                    function f(?int $a, string $b, string $c): void {
                        if ($a === null || $b === $c) {
                            /** @psalm-check-type-exact $a = int|null */
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theNegationOfAConjunctionDoesNotDependOnTheOrderOfItsOperands' => [
                'code' => '<?php
                    function f(int|string|null $a, bool $x): void {
                        if ((is_int($a) || is_string($a)) && (!is_int($a) || $x)) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            echo "else";
                        }
                    }

                    function swapped(int|string|null $a, bool $x): void {
                        if ((!is_int($a) || $x) && (is_int($a) || is_string($a))) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'longOrAndAndChainsNarrowLikeShortOnes' => [
                'code' => '<?php
                    function orChain(string $s): string {
                        if ($s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e" || $s === "f") {
                            /** @psalm-check-type-exact $s = "a"|"b"|"c"|"d"|"e"|"f" */
                            return $s;
                        }

                        /** @psalm-check-type-exact $s = string */
                        return "";
                    }

                    function earlyReturnOnAnOrChain(?int $a, ?string $b, mixed $c): int {
                        if ($a === null || $b === null || !is_string($c) || $c === "" || $a < 0 || $b === "x") {
                            return 0;
                        }

                        /** @psalm-check-type-exact $a = int<0, max> */
                        /** @psalm-check-type-exact $b = string */
                        /** @psalm-check-type-exact $c = non-empty-string */
                        return $a;
                    }

                    function andChain(?int $a, ?string $b, mixed $c): int {
                        if ($a !== null && $b !== null && is_string($c) && $c !== "" && $a >= 0 && $b !== "x") {
                            /** @psalm-check-type-exact $a = int<0, max> */
                            /** @psalm-check-type-exact $c = non-empty-string */
                            return $a;
                        }

                        return 0;
                    }

                    function andInADeepOrChain(int|string|null $a, int|string|null $b): void {
                        if ($a === 1 || $a === 2 || $a === 3 || $a === 4 || (is_string($a) && $b !== null) || $a === 5) {
                            /** @psalm-check-type-exact $a = 1|2|3|4|5|string */
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null|string */
                            echo "else";
                        }
                    }

                    function elseifAfterAnOrChain(string $s): int {
                        if ($s === "a") {
                            return 1;
                        } elseif ($s === "b" || $s === "c" || $s === "d" || $s === "e" || $s === "f") {
                            /** @psalm-check-type-exact $s = "b"|"c"|"d"|"e"|"f" */
                            return 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anOrChainInALoopIsAnalysedWithTheTypesOfEachPass' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        $x = null;
                        $y = null;
                        foreach ($list as $v) {
                            if ($x === null || $y === null || $v === 1 || $v === 2 || $v === 3) {
                                /** @psalm-check-type-exact $x = 1|null */
                                echo "if";
                            } else {
                                /** @psalm-check-type-exact $x = 1 */
                                /** @psalm-check-type-exact $y = "y" */
                                /** @psalm-check-type-exact $v = int */
                                echo "else";
                            }
                            $x = 1;
                            if ($v > 5) {
                                $y = "y";
                            }
                        }
                    }',
            ],
            'anOrChainOfASwitchInALoopIsAnalysedWithTheTypesOfEachPass' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        $y = 1;
                        foreach ($list as $v) {
                            switch ($v) {
                                default:
                                    if ($v === $y || $v === 7 || $v === 8 || $v === 9) {
                                        /** @psalm-check-type-exact $v = 1|2|7|8|9 */
                                        echo "a";
                                    }
                            }
                            $y = 2;
                        }
                    }',
            ],
            'longOrChainsExcludingLiteralsNarrowEachOperand' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function literals(string $s): void {
                        if ($s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e") {
                            /** @psalm-check-type-exact $s = "a"|"b"|"c"|"d"|"e" */
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $s = "f"|"g" */
                            echo "else";
                        }
                    }

                    /** @param 1|2|3|4|5|6 $i */
                    function ints(int $i): void {
                        if ($i === 1 || $i === 2 || $i === 3 || $i === 4 || $i === 5) {
                            /** @psalm-check-type-exact $i = 1|2|3|4|5 */
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $i = 6 */
                            echo "else";
                        }
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function assignedInTheChain(string $s): void {
                        if ($s === "a" || $s === "b" || ($t = $s) === "c" || $s === "d" || $t === "e") {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $s = "c"|"e"|"f"|"g" */
                            /** @psalm-check-type-exact $t = "d"|"f"|"g" */
                            echo "else";
                        }
                    }

                    /**
                     * @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s
                     * @param "x"|"y"|"z" $o
                     */
                    function reassignedInTheChain(string $s, string $o): void {
                        if ($s === "a" || $s === "b" || $s === "c" || ($s = $o) === "y" || $s === "z") {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $s = "x" */
                            echo "else";
                        }
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function withAnAnd(string $s, bool $b): void {
                        if ($s === "a" || $s === "b" || ($s === "c" && $b) || $s === "d" || $s === "e") {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $s = "c"|"f"|"g" */
                            echo "else";
                        }
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function twoVariables(string $s, string $u): void {
                        if ($s === "a" || $u === "a" || $s === "b" || $u === "b" || $s === "c" || $u === "c") {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $s = "d"|"e"|"f"|"g" */
                            echo "else";
                        }
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function byReference(string $s): void {
                        $r = &$s;
                        if ($s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e") {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $r = "f"|"g" */
                            echo "else";
                        }
                    }

                    /** @param list<"a"|"b"|"c"|"d"|"e"> $l */
                    function inALoop(array $l): void {
                        foreach ($l as $s) {
                            while ($s === "a" || $s === "b" || $s === "c" || $s === "d") {
                                $s = $s === "a" ? "e" : "a";
                            }
                            /** @psalm-check-type-exact $s = "e" */
                            echo $s;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'anOrAssigningAVariableOnTheRightDoesNotAssertItsNewValueWhereTheLeftIsTrue' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p): void {
                        if ($a === null || ($a = load($p)) !== null) {
                            /** @psalm-check-type-exact $a = int|null */
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pastAnEarlyReturnOnAnOrAssigningAVariableOnTheRightItsNewValueIsNarrowed' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p): void {
                        if ($a === null || ($a = load($p)) === null) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int */
                        echo $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theElseOfAnAndWithAnOrTooComplexToCombineDoesNotNarrowTheOtherOperand' => [
                'code' => '<?php
                    function g(): bool {
                        return rand(0, 1) === 1;
                    }

                    function f(?int $y): void {
                        if ($y !== null
                            && (
                                (g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g())
                                || (g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g())
                                || (g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g())
                                || (g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g() && g())
                                || g()
                            )
                        ) {
                            /** @psalm-check-type-exact $y = int */
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $y = int|null */
                            echo "else";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aConditionWithAnAlternativeThatCanNotBeNegatedIsNoParadox' => [
                'code' => '<?php
                    final class A {}

                    function f(?A $a, ?A $b, string $s, string $t): void {
                        if ($a && $b) {
                            return;
                        }
                        if (($s !== $t || $a) && ($s !== $t || $b)) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'aDoWhileConditionWithTooManyPartlyNegatableClausesIsAnalyzed' => [
                'code' => '<?php
                    function f(
                        ?int $q,
                        bool $a,
                        bool $b,
                        bool $c,
                        bool $d,
                        bool $e,
                        bool $f,
                        bool $g,
                        bool $h,
                        string $name
                    ): void {
                        do {
                            echo "body";
                        } while ($q !== null
                            && (($a && $b && $c && $d) || ($e && $f && $g && $h) || !trait_exists($name, false))
                        );
                        /** @psalm-check-type-exact $q = int|null */
                        echo "after";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aDoWhileConditionTooComplexToNegateIsAnalyzed' => [
                'code' => '<?php
                    function f(?int $q, bool $a, bool $b, bool $c, bool $d, bool $e, bool $f, bool $g, bool $h): void {
                        do {
                            echo "body";
                        } while ($q !== null
                            && (($a && $b && $c && $d)
                                || ($e && $f && $g && $h)
                                || ($a && $c && $e && $g)
                                || ($b && $d && $f && $h))
                        );
                        echo "after";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aFalsyAssertionOnAConditionTooComplexToNegateIsAnalyzed' => [
                'code' => '<?php
                    /** @psalm-assert falsy $value */
                    function assertFalsy(mixed $value): void {
                        if ($value) {
                            throw new Exception();
                        }
                    }

                    function f(bool $a, bool $b, bool $c, bool $d, bool $e, bool $f, bool $g, bool $h): void {
                        assertFalsy(($a && $b && $c && $d)
                            || ($e && $f && $g && $h)
                            || ($a && $c && $e && $g)
                            || ($b && $d && $f && $h));
                        echo "after";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aConditionReassigningAVariableComparedLooselyToZeroIsNoParadox' => [
                'code' => '<?php
                    function f(string $n): int {
                        if (($h = fopen($n, "wb")) == 0) {
                            return 1;
                        }
                        if (($h = fopen($n, "rb")) == 0) {
                            return 2;
                        }
                        return 0;
                    }',
            ],
            'anIfConditionAssigningAnAndKeepsTheNarrowingOfItsOperands' => [
                'code' => '<?php
                    function takesInt(int $x): void {}

                    function f(?int $min, int $w): bool {
                        if ($wrapped = $min && $w > 3) {
                            takesInt($min);
                        }

                        return $wrapped;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anIfConditionAssigningAComparisonKeepsTheNarrowingOfItsOperand' => [
                'code' => '<?php
                    function f(?float $a): void {
                        if ($r = $a !== null && $a > 1.0) {
                            /** @psalm-check-type-exact $a = float */
                            echo $a - 1.0;
                        }
                    }',
            ],
            'anIfConditionReassigningAVariableKeepsOnlyTheClausesOfItsNewValue' => [
                'code' => '<?php
                    function f(?int $min, ?int $other): void {
                        $r = $other !== null;

                        if ($r = $min !== null) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                            /** @psalm-check-type-exact $other = int|null */
                            echo (int) $other;
                        }
                    }',
            ],
            'anElseifConditionAssigningAnAndKeepsTheNarrowingOfItsOperands' => [
                'code' => '<?php
                    function f(?int $min, int $w, bool $b): void {
                        if ($b) {
                            echo 1;
                        } elseif ($r = $min !== null && $w > 3) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                        }
                    }',
            ],
            'anElseifConditionReassigningAVariableKeepsOnlyTheClausesOfItsNewValue' => [
                'code' => '<?php
                    function f(?int $min, ?int $other, bool $b): void {
                        $r = $other !== null;

                        if ($b) {
                            echo 1;
                        } elseif ($r = $min !== null) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                            /** @psalm-check-type-exact $other = int|null */
                            echo (int) $other;
                        }
                    }',
            ],
            'anElseifReassigningAVariableBeforeAnAndIsNoParadox' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(int $w): string {
                        if ($tag = get("a")) {
                            return $tag;
                        } elseif (($tag = get("b")) && $w > 3) {
                            /** @psalm-check-type-exact $tag = non-falsy-string */
                            return $tag;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInTheMiddleOfAnAndHasItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $x, bool $y): string {
                        if ($tag = get("a")) {
                            return $tag;
                        } elseif ($x && ($tag = get("b")) && $y) {
                            /** @psalm-check-type-exact $tag = non-falsy-string */
                            return $tag;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInTheMiddleOfAnAndGivesTheNextOperandsItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $x, bool $y): string {
                        if ($tag = get("a")) {
                            return $tag;
                        } elseif ($x && ($tag = get("b")) && ($other = get($tag)) && $y) {
                            /** @psalm-check-type-exact $other = non-falsy-string */
                            return $tag . $other;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAPropertyInTheMiddleOfAnAndHasItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    final class Feed {
                        /** @var non-empty-string|null */
                        public ?string $tag = null;
                    }

                    function f(Feed $feed, bool $x, bool $y): string {
                        if ($feed->tag = get("a")) {
                            return $feed->tag;
                        } elseif ($x && ($feed->tag = get("b")) && $y) {
                            /** @psalm-check-type-exact $feed->tag = non-falsy-string */
                            return $feed->tag;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInAnOrBeforeAnAndHasItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $z): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif ($w && (($x && ($tag = get("b")) === "b") || $z) && $tag === null) {
                            /** @psalm-check-type-exact $tag = null */
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInATernaryBeforeAnAndHasItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $x, bool $y, bool $z): void {
                        if (($tag = get("a")) === null) {
                            echo 1;
                        } elseif ((($y && fill($tag)) ? $x : $z) && $tag === null) {
                            /** @psalm-check-type-exact $tag = null */
                            echo 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInTheMiddleOfAnOrGivesTheNextOperandItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $x): void {
                        if ($tag = get("a")) {
                            echo $tag;
                        } elseif (!$x || !($tag = get("b")) || check($tag)) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $tag = non-falsy-string */
                            echo $tag;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAKeyTestsAnotherItem' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function andOperand(array $a, string $k): int {
                        if (isset($a[$k])) {
                            return $a[$k];
                        } elseif (($k = "_" . $k) !== "_x" && isset($a[$k])) {
                            return $a[$k];
                        }

                        return 0;
                    }

                    /** @param array<int, int> $a */
                    function orOperand(array $a, int $i, int $j): void {
                        if ($a[$i] === 1) {
                            echo 1;
                        } elseif (($i = $j) > 5 || $a[$i] === 1) {
                            echo 2;
                        }
                    }

                    /** @param array<string, int> $a */
                    function body(array $a, string $k, string $l): void {
                        if (isset($a[$k])) {
                            echo 1;
                        } elseif (($k = $l) !== "") {
                            if (isset($a[$k])) {
                                echo 2;
                            }
                        }
                    }',
            ],
            'anElseifReassigningAKeyDoesNotNarrowTheNewItemInTheNextElseif' => [
                'code' => '<?php
                    /** @param array<int, ?string> $a */
                    function f(array $a, int $i, int $j, bool $b): void {
                        if ($a[$i] === null) {
                            echo 1;
                        } elseif (($i = $j) > 5) {
                            echo 2;
                        } elseif ($b) {
                            $v = $a[$i];
                            /** @psalm-check-type-exact $v = null|string */
                            echo 3;
                        }
                    }',
            ],
            'aConditionTestedAgainOnANewValueInTheBodyNarrowsIt' => [
                'code' => '<?php
                    function g(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function inElseif(?string $a, bool $b, bool $c): int {
                        if ($b) {
                            return 1;
                        } elseif ($a !== null && $c) {
                            $a = g();
                            if ($a !== null) {
                                return strlen($a);
                            }
                        }
                        return 2;
                    }

                    /** @return list{?string, int}|null */
                    function inTernary(?string $a, bool $c): ?array {
                        return $a !== null && $c ? [$a = g(), $a !== null ? strlen($a) : 0] : null;
                    }',
            ],
            'aValueComparedWithAVariableAnElseifReassignsIsNoParadox' => [
                'code' => '<?php
                    function f(?string $a, string $b, string $d, bool $c): int {
                        if ($a !== $b) {
                            return 1;
                        } elseif (($b = $d) === "x") {
                            return 2;
                        } elseif ($c && $a !== $b) {
                            return 3;
                        }
                        return 4;
                    }',
            ],
            'aValueComparedWithAPropertyAnElseifWritesThroughACallIsNoParadox' => [
                'code' => '<?php
                    final class C {
                        public string $s = "";

                        public function write(): bool {
                            $this->s = rand(0, 1) ? "a" : "b";
                            return $this->s === "a";
                        }

                        public function onThis(string $a, bool $c, bool $d): int {
                            if ($c && $a !== $this->s) {
                                return 1;
                            } elseif ($d && $this->write()) {
                                return 2;
                            } elseif ($c && $a !== $this->s) {
                                return 3;
                            }
                            return 4;
                        }
                    }

                    function write(C $o): bool {
                        return $o->write();
                    }

                    function byArgument(C $o, string $a, bool $c): int {
                        if ($c && $a !== $o->s) {
                            return 1;
                        } elseif (write($o)) {
                            return 2;
                        } elseif ($c && $a !== $o->s) {
                            return 3;
                        }
                        return 4;
                    }',
            ],
            'anElseifNarrowingAKeyTestsTheSameItem' => [
                'code' => '<?php
                    function takesInt(int $i): bool {
                        return $i > 0;
                    }

                    /** @param array<array-key, ?string> $a */
                    function body(array $a, mixed $i, bool $b): void {
                        if ($a[$i] === null && $b) {
                            echo 1;
                        } elseif (takesInt($i) && $b) {
                            $v = $a[$i];
                            /** @psalm-check-type-exact $v = string */
                            echo $v;
                        }
                    }

                    /** @param array<array-key, ?string> $a */
                    function nextElseif(array $a, mixed $i, bool $b): void {
                        if ($a[$i] === null) {
                            echo 1;
                        } elseif (takesInt($i)) {
                            echo 2;
                        } elseif ($b) {
                            $v = $a[$i];
                            /** @psalm-check-type-exact $v = string */
                            echo $v;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayOffset'],
                'php_version' => '8.0',
            ],
            'anElseifReassigningAVariableInALongChainOfOrsGivesTheNextOperandItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $x, bool $y, bool $z, bool $w): void {
                        if ($tag = get("a")) {
                            echo $tag;
                        } elseif (!$x || $y || $z || $w || !($tag = get("b")) || check($tag)) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $tag = non-falsy-string */
                            echo $tag;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableInATernaryConditionGivesTheElseItsNewType' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $x, bool $y): void {
                        if ($tag = get("a")) {
                            echo $tag;
                        } elseif ((!$x || !($tag = get("b"))) ? $y : check($tag)) {
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anOperandAssigningAnotherVariableDoesNotKeepTheOldClausesInAnOr' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $y): void {
                        $tag = get("a");
                        $has = $tag !== null;

                        if (($other = get("c")) === null || ($tag = get("b")) === "b" || ($has && $tag === null)) {
                            echo 1;
                        }
                    }',
            ],
            'anElseifReassigningBothVariablesOfAnAndIsNoParadox' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(): string {
                        if (($tag = get("a")) && ($content = get($tag))) {
                            return $content;
                        } elseif (($tag = get("b")) && ($content = get($tag))) {
                            /** @psalm-check-type-exact $content = non-falsy-string */
                            return $content . $tag;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifReassigningAVariableBeforeAnOrHasItsNewType' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(int $w): string {
                        if (($tag = get("a")) === null) {
                            return "";
                        } elseif (($tag = get("b")) === null || $w > 3) {
                            /** @psalm-check-type-exact $tag = null|string */
                            return (string) $tag;
                        }

                        return $tag;
                    }',
            ],
            'aSecondElseifReassigningAVariableBeforeAnAndIsNoParadox' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(int $w): string {
                        if ($tag = get("a")) {
                            return $tag;
                        } elseif (($tag = get("b")) && $w > 3) {
                            return $tag;
                        } elseif (($tag = get("c")) && $w > 2) {
                            /** @psalm-check-type-exact $tag = non-falsy-string */
                            return $tag;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'anElseifAssigningAConditionOnAVariableALaterOperandReassignsDoesNotNarrowIt' => [
                'code' => '<?php
                    function get(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function f(?int $min, bool $b, bool $c): void {
                        if ($b) {
                            echo 1;
                        } elseif (($was = $min === null) !== $c && ($min = get()) !== 5) {
                            if (!$was) {
                                /** @psalm-check-type-exact $min = int|null */
                                echo (int) $min;
                            }
                        }
                    }',
            ],
            'anElseifAssigningAConditionOnAVariableALaterOperandWritesByReferenceDoesNotNarrowIt' => [
                'code' => '<?php
                    function set(?int &$x): bool {
                        $x = rand(0, 1) ? 1 : null;
                        return true;
                    }

                    function f(?int $min, bool $b, bool $c): void {
                        if ($b) {
                            echo 1;
                        } elseif (($is_set = $min !== null) !== $c && set($min)) {
                            if ($is_set) {
                                /** @psalm-check-type-exact $min = int|null */
                                echo (int) $min;
                            }
                        }
                    }',
            ],
            'anElseifAssigningAConditionBeforeAnAndKeepsTheNarrowingOfItsOperand' => [
                'code' => '<?php
                    function f(?int $min, int $w, bool $b): void {
                        if ($b) {
                            echo 1;
                        } elseif (($r = $min !== null) && $w > 3) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                        }
                    }',
            ],
            'anIfConditionRepeatingAnAssignedConditionKeepsTheNarrowingOfItsOperands' => [
                'code' => '<?php
                    function f(?int $min, int $w): void {
                        if ($wrapped = $min !== null && $w > 3) {
                            echo $min;
                        }

                        if ($wrapped = $min !== null && $w > 3) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                        }
                    }',
            ],
            'anElseifConditionRepeatingAnAssignedConditionKeepsTheNarrowingOfItsOperands' => [
                'code' => '<?php
                    function f(?int $min, int $w, bool $b): void {
                        if ($wrapped = $min !== null && $w > 3) {
                            echo $min;
                        }

                        if ($b) {
                            echo 1;
                        } elseif ($wrapped = $min !== null && $w > 3) {
                            /** @psalm-check-type-exact $min = int */
                            echo $min;
                        }
                    }',
            ],
            'anIfConditionAssigningAVariableOnTheRightOfAnAndKeepsOnlyTheClausesOfItsNewValue' => [
                'code' => '<?php
                    function f(?int $min, ?int $other): void {
                        $r = $other !== null;

                        if (rand(0, 1) && ($r = $min !== null)) {
                            /** @psalm-check-type-exact $other = int|null */
                            echo (int) $other;
                        }
                    }',
            ],
            'theElseOfAnElseifAssigningOnTheRightOfAnOrHasNoClausesOfTheOldValue' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p, bool $z): void {
                        if ($z) {
                        } elseif ($a === null || ($a = load($p))) {
                        } else {
                            /** @psalm-check-type-exact $a = 0|null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'aWhileLoopAssigningOnTheRightOfAnOrIsLeftWithoutClausesOfTheOldValue' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p): void {
                        while ($a === null || ($a = load($p))) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = 0|null */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'aWhileLoopAssigningOnTheRightOfAnAndIsLeftWhereEitherSideIsFalse' => [
                'code' => '<?php
                    function nextOrNull(int $v): ?int {
                        return $v > 5 ? null : $v + 1;
                    }

                    function f(?int $a): void {
                        while ($a !== null && ($a = nextOrNull($a)) !== null) {
                            echo 1;
                        }

                        /** @psalm-check-type-exact $a = null */
                        echo 1;
                    }',
            ],
            'aDoWhileLoopAssigningOnTheRightOfAnAndIsLeftWhereTheLeftSideIsFalse' => [
                'code' => '<?php
                    function nextOrNull(int $v): ?int {
                        return $v > 5 ? null : $v + 1;
                    }

                    function f(?int $a): void {
                        do {
                            echo 1;
                        } while ($a !== null && ($a = nextOrNull($a)) === null);

                        /** @psalm-check-type-exact $a = int|null */
                        echo 1;
                    }',
            ],
            'theDefaultOfASwitchTrueCaseAssigningOnTheRightOfAnAndIsWhereTheLeftSideIsFalse' => [
                'code' => '<?php
                    function nextOrNull(int $v): ?int {
                        return $v > 5 ? null : $v + 1;
                    }

                    function f(?int $a): void {
                        switch (true) {
                            case $a !== null && ($a = nextOrNull($a)) === null:
                                break;
                            default:
                                /** @psalm-check-type-exact $a = int|null */
                                echo 1;
                        }
                    }',
            ],
            'aNegatedAndAssigningOnItsRightIsFalseWhereTheRightSideIsTrue' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p): void {
                        if (!($a === null && ($a = load($p)))) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = int */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'aNegatedOrAssigningOnItsRightIsFalseWhereEitherSideIsTrue' => [
                'code' => '<?php
                    function load(int $x): ?int {
                        return $x > 5 ? null : $x;
                    }

                    function f(?int $a): void {
                        if (!($a === null || ($a = load(0)) === 0)) {
                        } else {
                            /** @psalm-check-type-exact $a = 0|null */
                            echo 1;
                        }
                    }',
            ],
            'anAndAssigningOnItsRightIdenticalToFalseIsWhereTheLeftSideIsFalse' => [
                'code' => '<?php
                    function nextOrNull(int $v): ?int {
                        return $v > 5 ? null : $v + 1;
                    }

                    function f(?int $a): void {
                        if (($a !== null && ($a = nextOrNull($a)) === null) === false) {
                            /** @psalm-check-type-exact $a = int|null */
                            echo 1;
                        }
                    }',
            ],
            'theRightOperandOfAnOrAfterAnOrAssigningOnItsRightHasNoClausesOfTheOldValue' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function f(?int $a, ?int $p): void {
                        if (($a === null || ($a = load($p))) || $a === null) {
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'aFalsyAssertionOfAnAndAssigningOnItsRightHoldsWhereTheLeftSideIsFalse' => [
                'code' => '<?php
                    function nextOrNull(int $v): ?int {
                        return $v > 5 ? null : $v + 1;
                    }

                    /**
                     * @param mixed $v
                     * @psalm-assert falsy $v
                     */
                    function assertFalsy($v): void {}

                    function f(?int $a): void {
                        assertFalsy($a !== null && ($a = nextOrNull($a)) === null);

                        /** @psalm-check-type-exact $a = int|null */
                        echo 1;
                    }',
            ],
            'theElseAfterAnElseifReassigningAVariableHasNoNegatedClausesOfItsOldValue' => [
                'code' => '<?php
                    function load(): ?int {
                        return null;
                    }

                    function f(?int $a): void {
                        if ($a === null) {
                        } elseif ($a = load()) {
                        } else {
                            /** @psalm-check-type-exact $a = 0|null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'clauseIsKeptWhenAReferenceIsReboundToAnotherVariableAfterAChainOfReferences' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $s = &$r;
                        $r = &$c;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $c = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseIsKeptWhenAReferenceIsReboundToAnotherVariableAndTheNewValueIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $s = &$r;
                        $r = &$c;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'referenceToAReferenceWhoseVariableWasReboundKeepsItsType' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(int $a, string $c): void {
                        $r = &$a;
                        $a = &$c;
                        $s = &$r;

                        takesInt($s);
                    }',
            ],
            'assigningAReferenceToAReferenceWhoseVariableWasReboundLeavesTheNewVariable' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function g(int $a, int $c): void {
                        $r = &$a;
                        $a = &$c;
                        $s = &$r;
                        $s = null;

                        takesInt($c);
                    }',
            ],
            'referenceToAReferenceToAPropertyOfAMixedValueThatWasAssigned' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): void {
                        $r = &$m->p;
                        $m->p = 1;
                        $s = &$r;
                        echo gettype($s);
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                    'MixedPropertyAssignment',
                    'MixedPropertyFetch',
                    'UnsupportedPropertyReferenceUsage',
                ],
            ],
            'clauseOnAReferenceIsKeptWhenItsVariableIsReboundAndTheNewVariableIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function h(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $a = &$c;

                        if ($r === null && $b === null) {
                            return;
                        }

                        $c = load();

                        if ($r === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseOnAReferenceToAReferenceIsKeptWhenTheMiddleReferenceIsRebound' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $s = &$r;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $r = &$c;

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseOnAReferenceIsKeptWhenAnotherReferenceToItsVariableIsRebound' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $s = &$a;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $r = &$c;

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'anElseifReassigningAVariableTheIfAssignedToAnotherOneDoesNotKeepItsOldValue' => [
                'code' => '<?php
                    final class User {
                        public string $name = "";
                    }

                    function find(): ?User {
                        return rand(0, 1) ? new User() : null;
                    }

                    function show(?User $user, bool $online): void {
                        if ($current = $user) {
                            echo $current->name;
                        } elseif (($user = find()) !== null && $online) {
                            /** @psalm-check-type-exact $user = User */;
                            echo $user->name;
                        }
                    }

                    function chain(?User $user, bool $online): void {
                        if ($current = ($previous = $user)) {
                            echo $current->name;
                            echo $previous->name;
                        } elseif (($user = find()) !== null && $online) {
                            /** @psalm-check-type-exact $user = User */;
                            echo $user->name;
                        }
                    }',
            ],
            'aVariablePassedByReferenceOnTheRightOfAnAndLosesWhatTheLeftSideTestedOfIt' => [
                'code' => '<?php
                    function clear(?int &$v): bool {
                        $v = null;
                        return true;
                    }

                    final class A {
                        public function clear(?int &$v): bool {
                            $v = null;
                            return true;
                        }

                        public static function staticClear(?int &$v): bool {
                            $v = null;
                            return true;
                        }
                    }

                    function f(?int $x, A $a): void {
                        if ($x !== null && clear($x) && $x === null) {
                            echo 1;
                        }

                        if ($x !== null && $a->clear($x) && $x === null) {
                            echo 1;
                        }

                        if ($x !== null && A::staticClear($x) && $x === null) {
                            echo 1;
                        }
                    }',
            ],
            'aPropertyOrItemPassedByReferenceOnTheRightOfAnAndLosesWhatTheLeftSideTestedOfIt' => [
                'code' => '<?php
                    function clear(?int &$v): bool {
                        $v = null;
                        return true;
                    }

                    final class A {
                        public ?int $p = null;

                        public function f(): void {
                            if ($this->p !== null && clear($this->p) && $this->p === null) {
                                echo 1;
                            }
                        }
                    }

                    /** @param array{k: ?int} $a */
                    function f(array $a): void {
                        if ($a["k"] !== null && clear($a["k"]) && $a["k"] === null) {
                            echo 1;
                        }
                    }',
            ],
            'anArgumentPassedByValueOnTheRightOfAnAndKeepsWhatTheLeftSideTestedOfIt' => [
                'code' => '<?php
                    function positive(int $v): bool {
                        return $v > 0;
                    }

                    function f(?int $x, array $a): void {
                        if ($x !== null && positive($x)) {
                            /** @psalm-check-type-exact $x = int */
                            echo 1;
                        }

                        if ($a !== [] && count($a) > 1) {
                            /** @psalm-check-type-exact $a = non-empty-array<array-key, mixed> */
                            echo 1;
                        }
                    }',
            ],
            'anItemPassedByReferenceLosesTheClausesAboutIt' => [
                'code' => '<?php
                    final class C {
                        /** @var array{k: ?int} */
                        public array $items = ["k" => null];
                        /** @var array{k: ?int} */
                        public static array $static_items = ["k" => null];
                    }

                    /** @param-out ?int $x */
                    function set(?int &$x, int $v): void {
                        $x = $v > 0 ? $v : null;
                    }

                    /** @param array{k: ?int} $a */
                    function local(array $a, bool $b): void {
                        if ($b && $a["k"] === null) {
                            return;
                        }
                        set($a["k"], 0);
                        if ($b && $a["k"] === null) {
                            echo "null";
                        }
                    }

                    /** @param array{k: ?int} $a */
                    function inABranch(array $a, bool $b, bool $c): void {
                        if ($b && $a["k"] === null) {
                            return;
                        }
                        if ($c) {
                            set($a["k"], 0);
                        }
                        if ($b && $a["k"] === null) {
                            echo "null";
                        }
                    }

                    /** @param array<string, ?int> $a */
                    function underAVariableKey(array $a, string $k, bool $b): void {
                        if ($b && $a[$k] === null) {
                            return;
                        }
                        set($a[$k], 0);
                        if ($b && $a[$k] === null) {
                            echo "null";
                        }
                    }

                    function property(C $c, bool $b): void {
                        if ($b && $c->items["k"] === null) {
                            return;
                        }
                        set($c->items["k"], 0);
                        if ($b && $c->items["k"] === null) {
                            echo "null";
                        }
                    }

                    function staticProperty(bool $b): void {
                        if ($b && C::$static_items["k"] === null) {
                            return;
                        }
                        set(C::$static_items["k"], 0);
                        if ($b && C::$static_items["k"] === null) {
                            echo "null";
                        }
                    }',
            ],
            'aWriteLosesTheClausesAboutWhatMayBeTheSameProperty' => [
                'code' => '<?php
                    class S {
                        public static ?int $value = null;
                        /** @var array{k: ?int} */
                        public static array $static_items = ["k" => null];
                        /** @var array{k: ?int} */
                        public array $items = ["k" => null];
                    }
                    final class Child extends S {}

                    function staticProperty(bool $b): void {
                        if ($b && Child::$value === null) {
                            return;
                        }
                        S::$value = null;
                        if ($b && Child::$value === null) {
                            echo "null";
                        }
                    }

                    function staticItem(bool $b): void {
                        if ($b && Child::$static_items["k"] === null) {
                            return;
                        }
                        S::$static_items["k"] = null;
                        if ($b && Child::$static_items["k"] === null) {
                            echo "null";
                        }
                    }

                    function item(S $s, S $other, bool $b): void {
                        if ($b && $other->items["k"] === null) {
                            return;
                        }
                        $s->items["k"] = null;
                        if ($b && $other->items["k"] === null) {
                            echo "null";
                        }
                    }',
            ],
            'aWriteUnderAVariableKeyLosesTheClausesAboutTheItemsItMayWrite' => [
                'code' => '<?php
                    /** @param-out ?int $x */
                    function set(?int &$x, int $v): void {
                        $x = $v > 0 ? $v : null;
                    }

                    /**
                     * @param array{k: ?int, l: ?int} $a
                     * @param "k"|"l" $key
                     */
                    function assigned(array $a, string $key, bool $b): void {
                        if ($b && $a["k"] === null) {
                            return;
                        }
                        echo (int) $a[$key];
                        $a[$key] = null;
                        if ($b && $a["k"] === null) {
                            echo "null";
                        }
                    }

                    /**
                     * @param array{k: ?int, l: ?int} $a
                     * @param "k"|"l" $key
                     */
                    function byReference(array $a, string $key, bool $b): void {
                        if ($b && $a["k"] === null) {
                            return;
                        }
                        set($a[$key], 0);
                        if ($b && $a["k"] === null) {
                            echo "null";
                        }
                    }',
            ],
            'aBuiltinTakingAnArgumentByReferenceOnTheRightOfAnAndLosesWhatTheLeftSideTestedOfIt' => [
                'code' => '<?php
                    /**
                     * @param list<int> $a
                     * @param mixed $x
                     */
                    function f(array $a, array $b, int $v, $x): void {
                        if ($a !== [] && array_pop($a) > 0 && $a === []) {
                            echo 1;
                        }

                        if ($a !== [] && array_shift($a) > 0 && $a === []) {
                            echo 1;
                        }

                        if ($b === [] && array_push($b, $v) && $b[0] > 0) {
                            echo 1;
                        }

                        if (is_int($x) && settype($x, "string") && $x === "5") {
                            echo 1;
                        }
                    }',
            ],
            'theNegationOfAConditionPoppingAnArrayOnTheRightKeepsBothValues' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        if ($a === [] || array_pop($a) === 0) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = list<int> */
                        echo 1;
                    }',
            ],
            'theNegationOfAConditionPassingAVariableByReferenceOnTheRightKeepsBothValues' => [
                'code' => '<?php
                    function refill(?int &$v): bool {
                        $v = rand(0, 1) ? null : 1;
                        return (bool) rand(0, 1);
                    }

                    function loop(?int $x): void {
                        do {
                            echo 1;
                        } while ($x === null || refill($x));

                        /** @psalm-check-type-exact $x = int|null */
                        echo 1;
                    }

                    function negatedAnd(?int $x): void {
                        if (!($x !== null && refill($x))) {
                            return;
                        }

                        /** @psalm-check-type-exact $x = int|null */
                        echo 1;
                    }

                    function ternary(?int $x): void {
                        $r = ($x === null || refill($x)) ? 1 : $x;

                        /** @psalm-check-type-exact $r = int|null */
                        echo 1;
                    }',
            ],
            'aSwitchCasePassingAVariableByReferenceHasNoNegatedClausesOfItsOldValue' => [
                'code' => '<?php
                    function refill(?int &$v): bool {
                        $v = rand(0, 1) ? null : 1;
                        return true;
                    }

                    function f(?int $x): int {
                        switch (true) {
                            case $x === null:
                                return 0;
                            case refill($x) && $x === null:
                                return 1;
                        }

                        return 2;
                    }',
            ],
            'anAssertFunctionReassigningAParameterAssertsNothingOfItsArgumentFromThere' => [
                'code' => '<?php
                    function load(?int $x): ?int {
                        return $x;
                    }

                    function assertLoaded(?int $a, ?int $p): void {
                        if ($a === null && ($a = load($p)) === null) {
                            throw new Exception("null");
                        }
                    }

                    function assertBoth(?int $a, ?int $p): void {
                        if ($a === null) {
                            throw new Exception("null");
                        }

                        if (($a = load($p)) === null) {
                            throw new Exception("null");
                        }
                    }

                    function f(?int $a, ?int $b, ?int $p): void {
                        assertLoaded($a, $p);
                        /** @psalm-check-type-exact $a = int|null */
                        echo 1;

                        assertBoth($b, $p);
                        /** @psalm-check-type-exact $b = int */
                        echo 1;
                    }',
            ],
            'anAssertMethodAssigningAPropertyOfThisAssertsItForTheCaller' => [
                'code' => '<?php
                    final class Holder {
                        public ?int $value = null;

                        private function load(): ?int {
                            return rand(0, 1) ? null : 1;
                        }

                        public function assertLoaded(): void {
                            if (($this->value = $this->load()) === null) {
                                throw new Exception("null");
                            }
                        }
                    }

                    function f(Holder $h): int {
                        $h->assertLoaded();

                        return $h->value;
                    }',
            ],
            'aDoubleNegationIsTheConditionItself' => [
                'code' => '<?php
                    function f(?int $a): void {
                        if (!!$a) {
                            /** @psalm-check-type-exact $a = int */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $a = 0|null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'boolvalIsTheConditionItself' => [
                'code' => '<?php
                    function f(?int $a): void {
                        if (boolval($a)) {
                            /** @psalm-check-type-exact $a = int */
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $a = 0|null */
                            echo 1;
                        }
                    }',
            ],
            'boolvalOfAnUnpackedListSaysNothingOfTheList' => [
                'code' => '<?php
                    /** @param list<?int> $a */
                    function f(array $a): void {
                        if (boolval(...$a)) {
                            /** @psalm-check-type-exact $a = list<int|null> */
                            echo 1;
                        }
                    }',
            ],
            'aLoopRetryingUntilTheVariableItAssignsIsNotNullIsLeftWithItNotNull' => [
                'code' => '<?php
                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a): int {
                        while ($a === null || ($a = load()) === null) {
                            echo 1;
                        }

                        return $a;
                    }

                    function g(?int $a): int {
                        do {
                            echo 1;
                        } while ($a === null || ($a = load()) === null);

                        return $a;
                    }',
            ],
            'aVariableAssignedOnTheRightOfAnOrIsDefinedWhereTheOrIsFalse' => [
                'code' => '<?php
                    function get(int $a): ?string {
                        return $a > 1 ? "x" : null;
                    }

                    /**
                     * @param mixed $v
                     * @psalm-assert falsy $v
                     */
                    function assertFalsy($v): void {}

                    function f(?int $a): string {
                        do {
                            echo 1;
                        } while (!$a || !($b = get($a)));

                        return $b;
                    }

                    function g(?int $a): string {
                        switch (true) {
                            case !$a || !($b = get($a)):
                                return "";
                            default:
                                return $b;
                        }
                    }

                    function h(?int $a): string {
                        assertFalsy(!$a || !($b = get($a)));

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'MixedReturnStatement', 'MixedInferredReturnType'],
            ],
            'aStringThatIsNoTraitOrAnyOtherLoadedSymbolIsLeftByAConditionWithAnUnknownCall' => [
                'code' => '<?php
                    final class Registry {
                        public function has(string $name): bool {
                            return true;
                        }
                    }

                    function f(Registry $registry, string $name): void {
                        if ($registry->has($name)
                            || (!class_exists($name, false)
                                && !interface_exists($name, false)
                                && !enum_exists($name, false)
                                && !trait_exists($name, false))
                        ) {
                            return;
                        }

                        new ReflectionClass($name);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aStringThatIsNoClassAndNoTraitIsLeftByAnEarlyReturn' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (!class_exists($s, false) && !trait_exists($s, false)) {
                            return;
                        }

                        /** @psalm-check-type-exact $s = class-string|trait-string */
                        echo $s;
                    }',
            ],
            'aFailedTraitExistsCheckWithoutAutoloadKeepsATraitString' => [
                'code' => '<?php
                    /** @param trait-string $t */
                    function a(string $t): void {
                        if (!trait_exists($t, false)) {
                            /** @psalm-check-type-exact $t = trait-string */
                            echo $t;
                        }
                    }',
            ],
            'aTraitExistsCheckWithoutAutoloadKeepsATraitStringAfterAnEarlyReturn' => [
                'code' => '<?php
                    /** @param trait-string $t */
                    function b(string $t): void {
                        if (trait_exists($t, false)) {
                            return;
                        }

                        /** @psalm-check-type-exact $t = trait-string */
                        echo $t;
                    }',
            ],
            'aCaseOfASwitchTrueAssigningAVariableHasNoClausesOfItsOldValue' => [
                'code' => '<?php
                    function f(string $s): int {
                        switch (true) {
                            case ($pos = strpos($s, "a")) !== false:
                                return $pos;
                            case ($pos = strpos($s, "b")) !== false:
                                return $pos;
                        }

                        return -1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'anIfConditionAssigningAVariableHasNoClausesOfItsOldValueFromAnEnclosingIf' => [
                'code' => '<?php
                    final class A {}

                    function loadNext(): ?A {
                        return null;
                    }

                    function f(?A $a, ?A $b, bool $c): void {
                        if ($a || $b) {
                            if ($c && !($a = loadNext())) {
                                /** @psalm-check-type-exact $b = A|null */
                                echo get_debug_type($b);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aFunctionExistsCheckOfANewerNativeFunctionDoesNotNarrowThePhpVersion' => [
                'code' => '<?php
                    function f(): void {
                        if (function_exists("array_first")) {
                            if (PHP_VERSION_ID < 8_05_00) {
                                echo "polyfill";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'aFunctionExistsCheckOfANewerNativeFunctionDoesNotContradictAVersionCheckOfTheSameCondition' => [
                'code' => '<?php
                    function f(): void {
                        if (PHP_VERSION_ID < 8_05_00 && function_exists("array_first")) {
                            echo "polyfill";
                        }

                        if (function_exists("array_first") && PHP_VERSION_ID < 8_05_00) {
                            echo "polyfill";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'twoClausesThatAreNotReconcilableAreBothKeptOfOneCondition' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, string $haystack): void {
                        if (($a === null || !str_contains($haystack, $a))
                            && ($b === null || !str_contains($haystack, $b))
                        ) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $b = null|string */
                            echo get_debug_type($b);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'simplifyingThreeClausesDoesNotMakeAUnitClauseOfAReducedOne' => [
                'code' => '<?php
                    function f(mixed $a, mixed $x, mixed $y): void {
                        if ((is_int($a) || is_int($x) || is_int($y))
                            && (!is_int($a) || is_int($x) || is_int($y))
                            && (is_int($a) || !is_int($x) || is_int($y))
                        ) {
                            /** @psalm-check-type-exact $y = mixed */
                            echo get_debug_type($y);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aClauseIsNotTheResolventOfTwoClausesThatClashOnTwoVariables' => [
                'code' => '<?php
                    function f(mixed $a, mixed $b, mixed $x, mixed $y): void {
                        if ((is_int($a) || is_int($b) || is_int($x))
                            && (!is_int($a) || !is_int($b) || is_int($y))
                            && (is_int($x) || is_int($y))
                        ) {
                            echo "if";
                        } elseif (is_int($a)) {
                            /** @psalm-check-type-exact $b = mixed */
                            echo get_debug_type($b);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'twoClausesAreNotRedundantBecauseOfEachOther' => [
                'code' => '<?php
                    function f(?int $p, ?int $u, ?int $v): void {
                        if (($v !== null || $p !== null)
                            && ($v === null || $u !== null)
                            && ($p !== null || $u !== null)
                            && ($u === null || $v !== null)
                        ) {
                            echo "if";
                        } else {
                            if ($u === null) {
                                /** @psalm-check-type-exact $v = int|null */
                                echo get_debug_type($v);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.1',
            ],
            'aContradictionOfAConditionDoesNotNarrowTheOtherConjunctsInTheElse' => [
                'code' => '<?php
                    function f(?int $a, bool $b): void {
                        /** @psalm-suppress TypeDoesNotContainType */
                        if ($a === null && $a !== null && $b) {
                            echo "unreachable";
                        } else {
                            /** @psalm-check-type-exact $b = bool */
                            echo var_export($b, true);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aContradictionAfterTheOtherConjunctsDoesNotNarrowThemInTheElse' => [
                'code' => '<?php
                    function f(?int $a, bool $b): void {
                        /** @psalm-suppress TypeDoesNotContainNull */
                        if ($b && $a !== null && $a === null) {
                            echo "unreachable";
                        } elseif ($a === null) {
                            /** @psalm-check-type-exact $b = bool */
                            echo var_export($b, true);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aClauseThatIsNotReconcilableIsNotAParentOfAResolvent' => [
                'code' => '<?php
                    function f(?int $a, ?int $x, ?int $y, string $s, string $t): void {
                        if (($a !== null || $x !== null || !($s === $t))
                            && ($a === null || $y !== null)
                            && ($x !== null || $y !== null)
                        ) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            echo get_debug_type($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'twoClausesAreNotRedundantBecauseOfEachOtherWhenTheLaterOneIsReduced' => [
                'code' => '<?php
                    function f(?int $p, ?int $u, ?int $v): void {
                        if (($u === null || $v !== null)
                            && ($v === null || $u !== null)
                            && ($p !== null || $u !== null)
                            && ($v !== null || $p !== null)
                        ) {
                            echo "if";
                        } elseif ($u === null) {
                            /** @psalm-check-type-exact $v = int|null */
                            echo get_debug_type($v);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.1',
            ],
            'aClauseThatIsNotReconcilableIsNotTheLaterParentOfAResolvent' => [
                'code' => '<?php
                    function f(?int $a, ?int $x, ?int $y, string $s, string $t): void {
                        if (($a === null || $y !== null)
                            && ($a !== null || $x !== null || !($s === $t))
                            && ($x !== null || $y !== null)
                        ) {
                            echo "if";
                        } else {
                            /** @psalm-check-type-exact $a = int|null */
                            echo get_debug_type($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentInConditionNarrowsTheVariable' => [
                'code' => <<<'PHP'
                    <?php
                    function make(): ?object { return null; }

                    function negated(?object $s): object {
                        if (!($s ??= make())) {
                            exit;
                        }

                        return $s;
                    }

                    function branches(?object $s): void {
                        if ($s ??= make()) {
                            /** @psalm-check-type-exact $s = object */;
                        } else {
                            /** @psalm-check-type-exact $s = null */;
                        }
                    }

                    /** @param array{k?: object|null} $arr */
                    function arrayItem(array $arr): object {
                        if (!($arr['k'] ??= make())) {
                            exit;
                        }

                        return $arr['k'];
                    }

                    final class Holder {
                        private ?object $item = null;
                        public ?self $child = null;

                        public function item(): object {
                            if (!($this->item ??= make())) {
                                throw new Exception();
                            }

                            return $this->item;
                        }

                        public function untracked(): void {
                            if ($this->self()->child ??= null) {
                                echo 1;
                            }
                        }

                        public function self(): self {
                            return $this;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentOnTheRightOfAndKeepsTheAssignmentAfterTheIf' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {}

                    function make(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    /** @param list<string> $names */
                    function export(array $names): void {
                        $class = null;

                        foreach ($names as $name) {
                            if ($name === 'self' && $class ??= make()) {
                                echo get_class($class);
                            }
                        }

                        /** @psalm-check-type-exact $class = A|null */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentAssignedToAVariableOnTheLeftOfOr' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {}
                    final class Lazy implements I {}
                    final class Real implements I {}

                    function make(): ?I {
                        return rand(0, 1) ? new Lazy() : null;
                    }

                    final class Builder {
                        private ?I $instantiator = null;

                        public function isReal(): bool {
                            return !($proxy = $this->instantiator ??= make()) || $proxy instanceof Real;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentComparedWithNullNarrowsTheVariable' => [
                'code' => <<<'PHP'
                    <?php
                    function make(): ?object { return null; }

                    function notIdentical(?string $x, ?string $y): void {
                        if (null !== ($x ??= $y)) {
                            /** @psalm-check-type-exact $x = string */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                        }
                    }

                    function identicalEarlyReturn(?string $x, ?string $y): string {
                        if (($x ??= $y) === null) {
                            /** @psalm-check-type-exact $x = null */;
                            return '';
                        }

                        return $x;
                    }

                    function notEqual(?object $x): object {
                        if (($x ??= make()) != null) {
                            return $x;
                        }

                        throw new Exception();
                    }

                    function inOr(?string $x, ?string $y): bool {
                        return null === ($x ??= $y) || strlen($x) > 1;
                    }

                    function inAnd(?string $x, ?string $y): bool {
                        return null !== ($x ??= $y) && strlen($x) > 1;
                    }

                    /** @param array{k?: object|null} $arr */
                    function arrayItem(array $arr): object {
                        if (null === ($arr['k'] ??= make())) {
                            exit;
                        }

                        return $arr['k'];
                    }

                    final class Holder {
                        private ?object $item = null;

                        public function item(): object {
                            if (null !== ($this->item ??= make())) {
                                return $this->item;
                            }

                            throw new Exception();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentOfMixedComparedWithNullNarrowsTheVariable' => [
                'code' => <<<'PHP'
                    <?php
                    function m(): mixed { return 1; }
                    function n(): ?string { return null; }

                    $x = m();

                    if (null === ($x ??= n())) {
                        exit;
                    }
                    PHP,
                'assertions' => ['$x===' => 'mixed|string'],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentComparedWithAValueNarrowsTheVariable' => [
                'code' => <<<'PHP'
                    <?php
                    function identical(?string $x, ?string $y): void {
                        if ('a' === ($x ??= $y)) {
                            /** @psalm-check-type-exact $x = 'a' */;
                        }
                    }

                    function typeCheck(int|string|null $x, ?string $y): void {
                        if (is_string($x ??= $y)) {
                            /** @psalm-check-type-exact $x = string */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'coalesceAssignmentComparedWithNullForgetsTheOldValue' => [
                'code' => <<<'PHP'
                    <?php
                    function f(?string $x, ?string $y, bool $b): string {
                        if ($x !== null && $b) {
                            echo $x;
                        } elseif (null !== ($x ??= $y)) {
                            /** @psalm-check-type-exact $b = bool */;
                            return $x;
                        }

                        return '';
                    }

                    function g(?string $x, ?string $y): string {
                        if (($x === null || $x === 'a') && null !== ($x ??= $y)) {
                            /** @psalm-check-type-exact $x = string */;
                            return $x;
                        }

                        return '';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofStoredInVariableNarrowsInIfBody' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(): void;
                    }

                    function f(Foo $obj): void {
                        $isBar = $obj instanceof Bar;

                        if ($isBar) {
                            $obj->bar();
                        }
                    }',
            ],
            'instanceofStoredInVariableNarrowsAfterEarlyReturn' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(): void;
                    }

                    function f(Foo $obj): void {
                        $isBar = $obj instanceof Bar;

                        if (!$isBar) {
                            return;
                        }

                        $obj->bar();
                    }',
            ],
            'isArrayStoredInVariableKeptAfterOffsetAssignment' => [
                'code' => '<?php
                    /** @param callable|array $l */
                    function f($l): int {
                        $isArray = is_array($l);

                        if ($isArray) {
                            $l[1] = "x";
                        }

                        if ($isArray) {
                            return count($l);
                        }

                        return 0;
                    }',
            ],
            'negatedFunctionCallStoredInVariableNarrows' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function f($x): string {
                        $isNotInt = !is_int($x);

                        if ($isNotInt) {
                            return $x;
                        }

                        return "";
                    }',
            ],
            'staticAndMethodCallAssertionsStoredInVariableNarrow' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert-if-true string $v */
                        public static function isStr(mixed $v): bool {
                            return is_string($v);
                        }

                        /** @psalm-assert-if-true int $v */
                        public function isInt(mixed $v): bool {
                            return is_int($v);
                        }
                    }

                    /** @param int|string|null $x */
                    function f($x, Check $check): string {
                        $isStr = Check::isStr($x);

                        if ($isStr) {
                            return $x;
                        }

                        $isInt = $check->isInt($x);

                        if ($isInt) {
                            return (string) ($x + 1);
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetAndNotEmptyStoredInVariableNarrow' => [
                'code' => '<?php
                    /** @param array<string, ?string> $a */
                    function f(array $a, ?object $o): int {
                        $hasX = isset($a["x"]);

                        if ($hasX) {
                            return strlen($a["x"]);
                        }

                        $notEmpty = !empty($o);

                        if ($notEmpty) {
                            return spl_object_id($o);
                        }

                        return 0;
                    }',
            ],
            'nullCheckStoredInVariableKeptAfterOffsetAssignment' => [
                'code' => '<?php
                    function f(?array $l): int {
                        $notNull = $l !== null;

                        if ($notNull) {
                            $l[1] = "x";
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
            ],
            'nullCheckStoredInVariableKeptAfterOffsetAssignmentInElse' => [
                'code' => '<?php
                    function f(?array $l, bool $c): int {
                        $notNull = $l !== null;

                        if ($c) {
                            echo "c";
                        } else {
                            $l[1] = "x";
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
            ],
            'nullCheckStoredInVariableKeptAfterOffsetAssignmentInElseIf' => [
                'code' => '<?php
                    function f(?array $l, bool $c): int {
                        $notNull = $l !== null;

                        if ($c) {
                            echo "c";
                        } elseif ($notNull) {
                            $l[1] = "x";
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
            ],
            'nullCheckStoredInVariableKeptWhenAnElseLeavesAReassignedVariableAlone' => [
                'code' => '<?php
                    function f(?array $l, bool $c): int {
                        $l = rand(0, 1) ? $l : null;
                        $notNull = $l !== null;

                        if ($c) {
                            $l[1] = "x";
                        } else {
                            echo "c";
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
            ],
            'negatedCallWithTooManyAssertionsStoredInVariableDoesNotCrash' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true int|string $p1
                     * @psalm-assert-if-true int|string $p2
                     * @psalm-assert-if-true int|string $p3
                     * @psalm-assert-if-true int|string $p4
                     * @psalm-assert-if-true int|string $p5
                     * @psalm-assert-if-true int|string $p6
                     * @psalm-assert-if-true int|string $p7
                     * @psalm-assert-if-true int|string $p8
                     * @psalm-assert-if-true int|string $p9
                     * @psalm-assert-if-true int|string $p10
                     * @psalm-assert-if-true int|string $p11
                     * @psalm-assert-if-true int|string $p12
                     * @psalm-assert-if-true int|string $p13
                     * @psalm-assert-if-true int|string $p14
                     * @psalm-assert-if-true int|string $p15
                     */
                    function validate(mixed $p1, mixed $p2, mixed $p3, mixed $p4, mixed $p5, mixed $p6, mixed $p7, mixed $p8, mixed $p9, mixed $p10, mixed $p11, mixed $p12, mixed $p13, mixed $p14, mixed $p15): bool {
                        return (bool) rand(0, 1);
                    }

                    function g(mixed $a1, mixed $a2, mixed $a3, mixed $a4, mixed $a5, mixed $a6, mixed $a7, mixed $a8, mixed $a9, mixed $a10, mixed $a11, mixed $a12, mixed $a13, mixed $a14, mixed $a15): bool {
                        $failed = !validate($a1, $a2, $a3, $a4, $a5, $a6, $a7, $a8, $a9, $a10, $a11, $a12, $a13, $a14, $a15);

                        return $failed;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dependentTypeKeptWhenABranchFalsifiesIt' => [
                'code' => '<?php
                    class A {
                        public function isValid() : bool {
                            return (bool) rand(0, 1);
                        }

                        public function foo() : void {}
                    }

                    function takesA(?A $a) : void {
                        $is_valid_a = $a && $a->isValid();

                        if (rand(0, 1)) {
                            $is_valid_a = false;
                        }

                        if ($is_valid_a) {
                            $a->foo();
                        }
                    }',
            ],
            'notLooselyEqualStoredInVariableIsForgottenWhenABranchAssignsAnEqualValue' => [
                'code' => '<?php
                    function f(int $x): int {
                        $notFive = $x != 5;

                        if (rand(0, 1)) {
                            $x = 5;
                        }

                        if ($notFive && $x === 5) {
                            return 1;
                        }

                        return 0;
                    }',
            ],
            'nullsafeCallFalsyResultDoesNotNarrowReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Box
                    {
                        public function get(): ?string { return null; }
                        public function name(): string { return ''; }
                    }

                    function makeBox(): ?Box { return null; }

                    function plain(?Box $box): void {
                        if ($box?->get()) {
                            /** @psalm-check-type-exact $box = Box */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        /** @psalm-check-type-exact $box = Box|null */;
                    }

                    function negated(?Box $box): void {
                        if (!$box?->get()) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        } else {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }

                    function assigned(?Box $box): void {
                        if ($value = $box?->get()) {
                            echo $value;
                            /** @psalm-check-type-exact $box = Box */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        /** @psalm-check-type-exact $box = Box|null */;
                    }

                    function elvis(?Box $box): string {
                        return $box?->get() ?: $box?->name() ?? "";
                    }

                    function conjunction(?Box $box): void {
                        if ($box?->get() && $box->name()) {
                            echo 1;
                        }
                    }

                    function untracked(): void {
                        if (makeBox()?->get()) {
                            echo 1;
                        } else {
                            echo 2;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.1',
            ],
            'nullsafeCallComparedToBoolLiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Box
                    {
                        public function check(): bool { return (bool) rand(0, 1); }
                        public function other(): bool { return (bool) rand(0, 1); }
                    }
                    function identicalFalse(?Box $box): void {
                        if ($box?->check() === false) {
                            /** @psalm-check-type-exact $box = Box */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function identicalFalseLiteralOnLeft(?Box $box): void {
                        if (false === $box?->check()) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    function identicalTrue(?Box $box): void {
                        if ($box?->check() === true) {
                            /** @psalm-check-type-exact $box = Box */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function notIdenticalFalse(?Box $box): void {
                        if ($box?->check() !== false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        } else {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    function notIdenticalTrue(?Box $box): void {
                        if ($box?->check() !== true) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        } else {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'php_version' => '8.1',
            ],
            'nullsafeCallComparedToBoolConstant' => [
                'code' => <<<'PHP'
                    <?php
                    final class Box
                    {
                        public const ON = true;
                        public const OFF = false;
                        public function isOn(): bool { return (bool) rand(0, 1); }
                    }
                    function identicalTrue(?Box $box): void {
                        if ($box?->isOn() === Box::ON) {
                            /** @psalm-check-type-exact $box = Box */;
                            return;
                        }
                        /** @psalm-check-type-exact $box = Box|null */;
                    }
                    function notIdenticalTrue(?Box $box): void {
                        if (Box::ON !== $box?->isOn()) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        } else {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    function identicalFalse(?Box $box): void {
                        if ($box?->isOn() === Box::OFF) {
                            /** @psalm-check-type-exact $box = Box */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'compoundConditionStrictlyComparedToBool' => [
                'code' => '<?php
                    function issetIsFalse(?string $a, ?string $b): int {
                        if (isset($a, $b) === false) {
                            return 0;
                        }

                        return strlen($a) + strlen($b);
                    }

                    function issetIsNotTrue(?string $a, ?string $b): int {
                        if (true !== isset($a, $b)) {
                            /** @psalm-check-type-exact $a = string|null */;
                            return 0;
                        }

                        return strlen($a) + strlen($b);
                    }

                    function orIsFalse(?string $a, ?string $b): int {
                        if (($a === null or $b === null) === false) {
                            return strlen($a) + strlen($b);
                        }

                        /** @psalm-check-type-exact $a = string|null */;
                        return 0;
                    }

                    function andIsNotFalse(?string $a, ?string $b): int {
                        if (($a !== null and $b !== null) !== false) {
                            return strlen($a) + strlen($b);
                        }

                        /** @psalm-check-type-exact $a = string|null */;
                        return 0;
                    }

                    function xorIsTrue(?string $a, ?string $b): int {
                        if (($a === null xor $b === null) === true) {
                            return 0;
                        }

                        return $a === null ? 1 : strlen($b);
                    }',
            ],
            'nullsafeCallWhoseArgumentsMayReassignTheReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Box
                    {
                        public function check(?Box &$arg): bool { $arg = null; return false; }
                        public function take(mixed $_v): bool { return (bool) rand(0, 1); }
                        public function run(callable $f): bool { $f(); return (bool) rand(0, 1); }
                        public ?Box $inner = null;
                    }
                    final class Holder
                    {
                        public ?Box $box = null;
                    }
                    function byRef(?Box $box): void {
                        if ($box?->check($box) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->check($box) === true) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->check($box) !== true) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->check($box)) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($r = $box?->check($box)) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function makeBox(): ?Box { return rand(0, 1) ? new Box() : null; }
                    function assignedInArgument(?Box $box): void {
                        if ($box?->take($box = makeBox()) === true) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->take([$box = makeBox()])) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function capturedByReference(?Box $box): void {
                        if ($box?->run(function () use (&$box): void { $box = null; })) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function holderPassedByReference(Holder $h): void {
                        if ($h->box?->check($h->box) === false) {
                            /** @psalm-check-type-exact $h->box = Box|null */;
                        }
                    }
                    function otherArgument(?Box $box, ?Box $other): void {
                        if ($box?->check($other) === false) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                        if ($box?->check($other)) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    function nullify(?Box &$b): bool { $b = null; return false; }
                    function passedByReferenceToNestedCall(?Box $box, ?Box $o): void {
                        if ($box?->take(nullify($box)) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->take($o?->take(nullify($box))) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->take(nullify($box))) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function destructuredInArgument(?Box $box): void {
                        if ($box?->take([$box] = [makeBox()]) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->take(list(, $box) = [1, makeBox()]) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                        if ($box?->take(['k' => [$box]] = ['k' => [makeBox()]]) === false) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }
                    function closureLocalVariable(?Box $box): void {
                        if ($box?->run(function (): void { $box = null; echo (string) $box; })) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                        if ($box?->run(fn() => $box = null) === false) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                        if ($box?->take(static function (?Box $box): void { $box = null; echo (string) $box; }) === false) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    function propertyOfReceiverPassed(?Box $box): void {
                        if ($box?->check($box->inner) === false) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.1',
            ],
            'variableReassignedOnTheRightOfAndKeepsItsNewNarrowing' => [
                'code' => <<<'PHP'
                    <?php
                    final class A
                    {
                        public function foo(): int { return rand(0, 1); }
                        public function ofoo(): ?int { return rand(0, 1) ? 1 : null; }
                    }
                    function call(A $a): void {
                        $r = $a->ofoo();
                        if ($r !== null && ($r = $a->ofoo()) !== null) {
                            /** @psalm-check-type-exact $r = int */;
                        }
                    }
                    function truthyCall(A $a, ?int $s): void {
                        $r = $s;
                        if ($r && ($r = $a->ofoo())) {
                            /** @psalm-check-type-exact $r = int */;
                        }
                    }
                    function nullsafeCall(?A $a, ?int $s): void {
                        $r = $s;
                        if ($r && ($r = $a?->foo())) {
                            /** @psalm-check-type-exact $r = int */;
                        }
                    }
                    function nestedAnd(?A $a, ?int $s): void {
                        $r = $s;
                        if ($r && $a && ($r = $a->ofoo())) {
                            /** @psalm-check-type-exact $r = int */;
                        }
                    }
                    function otherVariableStaysNarrowed(A $a, ?int $s): void {
                        if ($s && ($r = $a->ofoo())) {
                            /** @psalm-check-type-exact $s = int */;
                            /** @psalm-check-type-exact $r = int */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.1',
            ],
            'argumentCoercedOnTheRightOfAndIsNotReassigned' => [
                'code' => <<<'PHP'
                    <?php
                    declare(strict_types=1);

                    /** @param list<string> $argv */
                    function f(array $argv): void {
                        for ($i = 0, $iMax = count($argv); $i < $iMax; ++$i) {
                            $input_path = $argv[$i];
                            if ($input_path[0] === '-' && strlen($input_path) === 2) {
                                continue;
                            }
                            if (strlen($input_path) > 2 && $input_path[0] === '-' && $input_path[2] === '=') {
                                continue;
                            }
                        }
                    }
                    PHP,
            ],
            'boolVarIdenticalToFalseNarrowsItsConjuncts' => [
                'code' => <<<'PHP'
                    <?php
                    final class U {
                        public int $id = 1;
                    }

                    function f(?U $v, ?U $e): int {
                        $c = $v !== null && $e === $v;
                        if ($c === false) {
                            return 0;
                        }
                        return $v->id;
                    }
                    PHP,
            ],
            'boolVarIdenticalToTrueNarrowsItsConjuncts' => [
                'code' => <<<'PHP'
                    <?php
                    final class U {
                        public int $id = 1;
                    }

                    function f(?U $v, ?U $e): int {
                        $c = $v !== null && $e === $v;
                        if ($c === true) {
                            return $v->id;
                        }
                        return 0;
                    }
                    PHP,
            ],
            'boolVarNotIdenticalToFalseNarrowsItsConjuncts' => [
                'code' => <<<'PHP'
                    <?php
                    final class U {
                        public int $id = 1;
                    }

                    function f(?U $v, ?U $e): int {
                        $c = $v !== null && $e === $v;
                        if ($c !== false) {
                            return $v->id;
                        }
                        return 0;
                    }
                    PHP,
            ],
            'boolVarNotIdenticalToTrueNarrowsItsConjuncts' => [
                'code' => <<<'PHP'
                    <?php
                    final class U {
                        public int $id = 1;
                    }

                    function f(?U $v, ?U $e): int {
                        $c = $v !== null && $e === $v;
                        if ($c !== true) {
                            return 0;
                        }
                        return $v->id;
                    }
                    PHP,
            ],
            'identityWithFalseOfNonBoolVarStillNarrows' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int|false $x): int {
                        if ($x === false) {
                            return 0;
                        }
                        return $x;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'booleanVariableNarrowingSurvivesOrWithItAsLeftOperand' => [
                'code' => <<<'PHP'
                    <?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function maybeBag(): ?Bag {
                        return null;
                    }

                    function assigned(?Bag $b, bool $c): int {
                        $has = $b !== null;
                        $z = $has || $c;
                        if ($has) {
                            echo $b->get();
                        }

                        return $z ? 1 : 0;
                    }

                    function inCondition(?Bag $b, bool $c): void {
                        $has = $b !== null;
                        if ($has || $c) {
                            echo 1;
                        }

                        if ($has) {
                            echo $b->get();
                        }
                    }

                    function assignmentInOperand(): void {
                        if (!($x = maybeBag()) || $x->get()) {
                            echo 1;
                        }

                        if (!($x = maybeBag()) || $x->get()) {
                            echo 2;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inArrayWithAValueAnEarlierConditionExcludedIsNotParadoxical' => [
                'code' => '<?php
                    const A = "a";
                    const ALL = [A, "b", "c"];

                    function test(string $value): int {
                        if ($value === A) {
                            return 1;
                        }

                        if (in_array($value, ALL, true)) {
                            return 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
            ],
            'inArrayOfLiteralsWithAValueAnEarlierConditionExcludedIsNotParadoxical' => [
                'code' => '<?php
                    function test(string $value): int {
                        if ($value === "a") {
                            return 1;
                        }

                        if (in_array($value, ["a", "b"], true)) {
                            return 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
            ],
            'orOfValuesOfOneVariableNoneExcludedIsNotParadoxical' => [
                'code' => '<?php
                    function test(string $value): int {
                        if ($value === "c") {
                            return 1;
                        }

                        if ($value === "a" || $value === "b") {
                            return 2;
                        }

                        return 3;
                    }',
                'assertions' => [],
            ],
            'orOfAnExcludedValueAndAPossibleOneOfTheSameVariableIsNotReported' => [
                'code' => '<?php
                    final class Model {
                        public const A = "MODEL_A";
                        public const B = "MODEL_B";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== Model::A) {
                            if ($flag || $m === Model::B) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'assertions' => [],
            ],
            'orOfAndsTooLargeToNegateWithNoDeadOperandIsNotReported' => [
                'code' => '<?php
                    /**
                     * @param mixed $a1
                     * @param mixed $a2
                     * @param mixed $a3
                     * @param mixed $a4
                     * @param mixed $a5
                     * @param mixed $a6
                     */
                    function f($a1, $a2, $a3, $a4, $a5, $a6, int $x1, int $x2, int $x3, int $x4, int $x5, int $x6): void {
                        if (is_string($a1) || is_string($a2) || is_string($a3)) {
                            return;
                        }

                        if (!is_string($a1) && $x1 > 1
                            || !is_string($a2) && $x2 > 1
                            || !is_string($a3) && $x3 > 1
                            || is_string($a4) && $x4 > 1
                            || is_string($a5) && $x5 > 1
                            || is_string($a6) && $x6 > 1
                        ) {
                            echo "if";
                        }
                    }',
                'assertions' => [],
            ],
            'orOfAndsTooLargeToNegateAssigningTheVariablesItTestsIsNotParadoxical' => [
                'code' => '<?php
                    /** @return mixed */
                    function fetch() {
                        return rand(0, 1) ? "a" : 1;
                    }

                    /**
                     * @param mixed $a1
                     * @param mixed $a2
                     * @param mixed $a3
                     * @param mixed $a4
                     * @param mixed $a5
                     * @param mixed $a6
                     */
                    function f($a1, $a2, $a3, $a4, $a5, $a6, bool $g1, bool $g2, bool $g3, bool $g4, bool $g5, bool $g6): void {
                        if (is_string($a1) || is_string($a2) || is_string($a3) || is_string($a4) || is_string($a5) || is_string($a6)) {
                            return;
                        }

                        if ($g1 && is_string($a1 = fetch())
                            || $g2 && is_string($a2 = fetch())
                            || $g3 && is_string($a3 = fetch())
                            || $g4 && is_string($a4 = fetch())
                            || $g5 && is_string($a5 = fetch())
                            || $g6 && is_string($a6 = fetch())
                        ) {
                            echo "if";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'orOfAndsTooLargeToNegateComparedInASwitchIsNotParadoxical' => [
                'code' => '<?php
                    /**
                     * @param mixed $a1
                     * @param mixed $a2
                     * @param mixed $a3
                     * @param mixed $a4
                     * @param mixed $a5
                     * @param mixed $a6
                     * @param mixed $a7
                     * @param mixed $a8
                     * @param mixed $a9
                     * @param mixed $a10
                     * @param mixed $a11
                     * @param mixed $a12
                     * @param mixed $a13
                     * @param mixed $a14
                     * @param mixed $a15
                     */
                    function f($a1, $a2, $a3, $a4, $a5, $a6, $a7, $a8, $a9, $a10, $a11, $a12, $a13, $a14, $a15, bool $g1, bool $g2, bool $g3, bool $g4, bool $g5, bool $g6, bool $g7, bool $g8, bool $g9, bool $g10, bool $g11, bool $g12, bool $g13, bool $g14, bool $g15): void {
                        if (is_string($a1) || is_string($a2) || is_string($a3) || is_string($a4) || is_string($a5) || is_string($a6) || is_string($a7) || is_string($a8) || is_string($a9) || is_string($a10) || is_string($a11) || is_string($a12) || is_string($a13) || is_string($a14) || is_string($a15)) {
                            return;
                        }

                        switch (false) {
                            case is_string($a1) && $g1
                                || is_string($a2) && $g2
                                || is_string($a3) && $g3
                                || is_string($a4) && $g4
                                || is_string($a5) && $g5
                                || is_string($a6) && $g6
                                || is_string($a7) && $g7
                                || is_string($a8) && $g8
                                || is_string($a9) && $g9
                                || is_string($a10) && $g10
                                || is_string($a11) && $g11
                                || is_string($a12) && $g12
                                || is_string($a13) && $g13
                                || is_string($a14) && $g14
                                || is_string($a15) && $g15:
                                echo "match";
                                break;
                        }
                    }',
                'assertions' => [],
            ],
            'orOperandOfAVariableAssignedInTheOrIsNotParadoxical' => [
                'code' => '<?php
                    function h(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== "a") {
                            if ($flag || ($m = h()) === "a") {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'assertions' => [],
            ],
            'orOperandAfterAnOperandAssigningItsVariableIsNotParadoxical' => [
                'code' => '<?php
                    function h(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== "a") {
                            if ($flag && ($m = h()) !== "" || $m === "a") {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'assertions' => [],
            ],
            'orOperandOfAnIncrementedVariableIsNotParadoxical' => [
                'code' => '<?php
                    function pick(int $i, bool $flag): int {
                        if ($i !== 0) {
                            if ($flag || ++$i === 0) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'assertions' => [],
            ],
            'ternaryOrOperandOfAVariableAssignedInTheOrIsNotParadoxical' => [
                'code' => '<?php
                    function h(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function pick(string $m, bool $flag): string {
                        if ($m !== "a") {
                            return $flag || ($m = h()) === "a" ? $m : "";
                        }

                        return "";
                    }',
                'assertions' => [],
            ],
            'twoVarLogicSimple' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a !== null || $b !== null) {
                            if ($a !== null) {
                                return $a;
                            } else {
                                return $b;
                            }
                        }

                        return "foo";
                    }',
            ],
            'threeVarLogic' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(?string $a, ?string $b, ?string $c): void {
                        if ($a !== null || $b !== null || $c !== null) {
                            if ($a !== null) {
                                $d = $a;
                            } elseif ($b !== null) {
                                $d = $b;
                            } else {
                                $d = $c;
                            }

                            takesString($d);
                        }
                    }',
            ],
            'twoVarLogicNotNestedSimple' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!$a && !$b) return "bad";
                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'twoVarLogicNotNestedWithAllPathsReturning' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!$a && !$b) {
                            return "bad";
                        } else {
                            if (!$a) {
                                return $b;
                            } else {
                                return $a;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'twoVarLogicNotNestedWithAssignmentBeforeReturn' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (!$a && !$b) {
                            $a = 5;
                            return "bad";
                        }

                        if (!$a) {
                            $a = 7;
                            return $b;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'invertedTwoVarLogicNotNested' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a || $b) {
                            // do nothing
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'invertedTwoVarLogicNotNestedWithAssignmentBeforeReturn' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a || $b) {
                            // do nothing
                        } else {
                            $a = 5;
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'twoVarLogicNotNestedWithElseifAndNoNegations' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a) {
                            // do nothing
                        } elseif ($b) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'threeVarLogicNotNestedWithNoRedefinitionsWithClasses' => [
                'code' => '<?php
                    function foo(?stdClass $a, ?stdClass $b, ?stdClass $c): stdClass {
                        if ($a) {
                            // do nothing
                        } elseif ($b) {
                            // do nothing here
                        } elseif ($c) {
                            // do nothing here
                        } else {
                            return new stdClass;
                        }

                        if (!$a && !$b) {
                            return $c;
                        }
                        if (!$a) return $b;
                        return $a;
                    }',
            ],
            'threeVarLogicNotNestedWithNoRedefinitionsWithStrings' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b, ?string $c): string {
                        if ($a) {
                            // do nothing
                        } elseif ($b) {
                            // do nothing here
                        } elseif ($c) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a && !$b) return $c;
                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'threeVarLogicNotNestedAndOrWithNoRedefinitions' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b, ?string $c): string {
                        if ($a) {
                            // do nothing
                        } elseif ($b || $c) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a && !$b) return $c;
                        if (!$a) return $b;
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'twoVarLogicNotNestedWithElseifCorrectlyNegatedInElseIf' => [
                'code' => '<?php
                    function foo(string $a, string $b): string {
                        if ($a) {
                            // do nothing here
                        } elseif ($b) {
                            $a = null;
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
            ],
            'nestedReassignment' => [
                'code' => '<?php
                    function foo(?string $a): void {
                        if ($a === null) {
                            $a = "blah-blah";
                        } else {
                            $a = rand(0, 1) ? "blah" : null;

                            if ($a === null) {

                            }
                        }
                    }',
            ],
            'twoVarLogicNotNestedWithElseifCorrectlyReinforcedInIf' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(?A $a, ?A $b): A {
                        if ($a) {
                            $a = new B;
                        } elseif ($b) {
                            // do nothing
                        } else {
                            return new A;
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
            ],
            'twoVarLogicWithANewObjectOrNullAssignedInBranchesReinforcedInIf' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(bool $c, ?A $b): A {
                        $a = $c ? new B : null;
                        if ($a) {
                            $a = new B;
                        } elseif ($b) {
                            $a = null;
                        } else {
                            return new A;
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
            ],
            'nullOrNarrowedObjectWithPropertyCheckKeptWhenObjectIsCheckedAgain' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?Node $key): void {
                        if ($key === null || $key instanceof Variable && is_string($key->name)) {
                            $name = $key instanceof Variable ? $key->name : null;
                            takeString($name);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOrNarrowedPropertyWithPropertyCheckKeptWhenPropertyIsCheckedAgain' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    final class Loop {
                        public function __construct(public ?Node $key) {}
                    }
                    function f(Loop $loop): void {
                        if ($loop->key === null || $loop->key instanceof Variable && is_string($loop->key->name)) {
                            $name = $loop->key instanceof Variable ? $loop->key->name : null;
                            takeString($name);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOrNarrowedObjectWithPropertyCheckKeptWhenNullIsRuledOut' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?Node $key): void {
                        if ($key === null || $key instanceof Variable && is_string($key->name)) {
                            if ($key !== null) {
                                takeString($key->name);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOrPropertyCheckKeptWhenInstanceofRulesOutNull' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?Variable $key): void {
                        if ($key === null || is_string($key->name)) {
                            if ($key instanceof Variable) {
                                takeString($key->name);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOrPropertyCheckOfAnotherVariableKeptWhenIsArrayRulesOutNull' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?array $x, Variable $y): void {
                        if ($x === null || is_string($y->name)) {
                            if (is_array($x)) {
                                takeString($y->name);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOrCheckOfAnotherVariableKeptWhenIsIterableRulesOutNull' => [
                'code' => '<?php
                    function f(?iterable $x, ?string $s): string {
                        if ($x === null || $s !== null) {
                            if (is_iterable($x)) {
                                return $s;
                            }
                        }
                        return "";
                    }',
            ],
            'nullOrCheckOfAnotherVariableKeptWhenIsCallableRulesOutNull' => [
                'code' => '<?php
                    function f(?callable $x, ?string $s): string {
                        if ($x === null || $s !== null) {
                            if (is_callable($x)) {
                                return $s;
                            }
                        }
                        return "";
                    }',
            ],
            'nullOrCheckOfAnotherVariableKeptWhenIsResourceRulesOutNull' => [
                'code' => '<?php
                    /** @param resource|null $x */
                    function f($x, ?string $s): string {
                        if ($x === null || $s !== null) {
                            if (is_resource($x)) {
                                return $s;
                            }
                        }
                        return "";
                    }',
            ],
            'coalesceOfTwoObjectsOfWhichOneIsTruthyIsNotNull' => [
                'code' => '<?php
                    final class Address {
                        public string $city = "";
                    }

                    function city(?Address $billing, ?Address $delivery): string {
                        if ($billing || $delivery) {
                            return ($delivery ?? $billing)->city;
                        }

                        return "unknown";
                    }',
            ],
            'coalesceOfThreeObjectsAfterAnEarlyReturnWhereAllAreFalsyIsNotNull' => [
                'code' => '<?php
                    final class Address {
                        public string $city = "";
                    }

                    function city(?Address $a, ?Address $b, ?Address $c): string {
                        if (!$a && !$b && !$c) {
                            return "unknown";
                        }

                        return ($a ?? $b ?? $c)->city;
                    }',
            ],
            'coalesceOfTwoPropertiesOfWhichOneIsTruthyIsNotNull' => [
                'code' => '<?php
                    final class Order {
                        public ?self $billing = null;
                        public ?self $delivery = null;
                        public string $city = "";

                        public function city(): string {
                            if ($this->billing || $this->delivery) {
                                return ($this->delivery ?? $this->billing)->city;
                            }

                            return "unknown";
                        }
                    }',
            ],
            'coalesceOfTwoVariablesOfWhichOneIsOfATypeIsNotNull' => [
                'code' => '<?php
                    function f(?string $a, ?string $b): string {
                        if (is_string($a) || is_string($b)) {
                            return $b ?? $a;
                        }

                        return "";
                    }',
            ],
            'coalesceOfTwoItemsOfWhichOneIsTruthyIsNotNull' => [
                'code' => '<?php
                    /** @param array{billing: ?DateTime, delivery: ?DateTime} $dates */
                    function f(array $dates): DateTime {
                        if ($dates["billing"] || $dates["delivery"]) {
                            return $dates["delivery"] ?? $dates["billing"];
                        }

                        return new DateTime();
                    }',
            ],
            'coalesceOfTwoItemsOfWhichOneIsNotNullIsNotNull' => [
                'code' => '<?php
                    /** @param array{billing: ?DateTime, delivery: ?DateTime} $dates */
                    function f(array $dates): DateTime {
                        if ($dates["billing"] !== null || $dates["delivery"] !== null) {
                            return $dates["delivery"] ?? $dates["billing"];
                        }

                        return new DateTime();
                    }',
            ],
            'coalesceOfTwoOptionalItemsOfWhichOneIsNotEmptyIsSet' => [
                'code' => '<?php
                    /** @param array{billing?: DateTime, delivery?: DateTime} $dates */
                    function f(array $dates): DateTime {
                        if (!empty($dates["billing"]) || !empty($dates["delivery"])) {
                            return $dates["delivery"] ?? $dates["billing"];
                        }

                        return new DateTime();
                    }',
            ],
            'truthyCheckOfAnotherVariableKeptWhereTheFirstIsNull' => [
                'code' => '<?php
                    function f(?DateTime $a, ?DateTime $b): DateTime {
                        if ($a || $b) {
                            if ($a === null) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'literalCheckOrCheckOfAnotherVariableKeptWhereTheFirstIsNull' => [
                'code' => '<?php
                    function f(?string $a, ?DateTime $b): DateTime {
                        if ($a === "x" || $b) {
                            if ($a === null) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'variableNotNullBecauseOfAnotherOneThatIsInTurnNotNull' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, ?DateTime $c): DateTime {
                        if ($a === null && $b === null) {
                            return new DateTime();
                        }

                        if ($b !== null && $c === null) {
                            return new DateTime();
                        }

                        return $a === null ? $c : new DateTime();
                    }',
            ],
            'variableNotNullAtTheEndOfAChainOfThreeAssertions' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, ?string $c, ?DateTime $d): DateTime {
                        assert($c === null || $d !== null);
                        assert($b === null || $c !== null);
                        assert($a !== null || $b !== null);

                        return $a === null ? $d : new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereAStringIsAnotherOne' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t === "x" || $b) {
                            if ($t === "y") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereAStringIsOneOfTwoOtherOnes' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t === "x" || $b) {
                            if ($t === "y" || $t === "z") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereAStringIsInAnArrayOfOtherOnes' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t === "x" || $b) {
                            if (in_array($t, ["y", "z"], true)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptInTheCaseOfAnotherInt' => [
                'code' => '<?php
                    function f(int $t, ?DateTime $b): DateTime {
                        if ($t !== 1 && $b === null) {
                            return new DateTime();
                        }

                        switch ($t) {
                            case 2:
                                return $b;
                            default:
                                return new DateTime();
                        }
                    }',
            ],
            'checkOfAnotherVariableKeptWhereAnEnumIsAnotherCase' => [
                'code' => '<?php
                    enum Suit { case Hearts; case Spades; }

                    function f(Suit $t, ?DateTime $b): DateTime {
                        if ($t === Suit::Hearts || $b) {
                            if ($t === Suit::Spades) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'checkOfAnotherVariableKeptWhereABoolIsTheOtherOne' => [
                'code' => '<?php
                    function f(?bool $t, ?DateTime $b): DateTime {
                        if ($t === true || $b) {
                            if ($t === false) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheFirstIsOfAnotherType' => [
                'code' => '<?php
                    /** @param int|string|array<int> $t */
                    function f($t, ?DateTime $b): DateTime {
                        if (is_int($t) || $b) {
                            if (is_string($t)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheTruthyOneIsFalse' => [
                'code' => '<?php
                    /** @param DateTime|false $t */
                    function f($t, ?DateTime $b): DateTime {
                        if ($t || $b) {
                            if ($t === false) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheFalsyOneIsALiteral' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t === "" || $b) {
                            if ($t === "x") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheNullIntIsGreaterThanAnother' => [
                'code' => '<?php
                    function f(?int $t, ?DateTime $b): DateTime {
                        if ($t === null || $b) {
                            if ($t > 5) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheNullArrayIsCountable' => [
                'code' => '<?php
                    /** @param array<int>|null $t */
                    function f($t, ?DateTime $b): DateTime {
                        if ($t === null || $b) {
                            if (is_countable($t)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheNullObjectIsOfAClass' => [
                'code' => '<?php
                    function f(?object $t, ?DateTime $b): DateTime {
                        if ($t === null || $b) {
                            if (is_a($t, ArrayObject::class)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'checkOfAnotherVariableKeptWhereTheNullObjectHasAMethod' => [
                'code' => '<?php
                    function f(?object $t, ?DateTime $b): DateTime {
                        if ($t === null || $b) {
                            if (is_callable([$t, "foo"])) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'aLiteralOrNullThatIsAStringIsNotRedundant' => [
                'code' => '<?php
                    function f(string|int|null $t): void {
                        if (($t === "x" || $t === null) && is_string($t)) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'aLiteralOrNullThatIsGreaterThanAnotherIsNotRedundant' => [
                'code' => '<?php
                    function f(?int $t): void {
                        if (($t === 7 || $t === null) && $t > 5) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'aLiteralOrAnIntThatIsAStringIsNotRedundant' => [
                'code' => '<?php
                    function f(string|int|null $t): void {
                        if (($t === "x" || is_int($t)) && is_string($t)) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'anIntOrFalseThatIsTruthyIsNotRedundant' => [
                'code' => '<?php
                    function f(int|string|false $t): void {
                        if ((is_int($t) || $t === false) && $t) {
                            echo "reached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'nullOrCheckOfAnotherVariableKeptWhereTheFirstIsTruthy' => [
                'code' => '<?php
                    function f(?DateTime $a, ?DateTime $b): DateTime {
                        if ($a === null || $b) {
                            if ($a) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
            ],
            'differentValueChecks' => [
                'code' => '<?php
                    function foo(string $a): void {
                        if ($a === "foo") {
                            // do something
                        } elseif ($a === "bar") {
                            // can never get here
                        }
                    }',
            ],
            'byRefAssignment' => [
                'code' => '<?php
                    function foo(): void {
                        preg_match("/hello/", "hello molly", $matches);

                        if (!$matches) {
                            return;
                        }

                        preg_match("/hello/", "hello dolly", $matches);

                        if (!$matches) {

                        }
                    }',
            ],
            'orConditionalAfterAndConditional' => [
                'code' => '<?php
                    function foo(string $a, string $b): void {
                        if ($a && $b) {
                            echo "a";
                        } elseif ($a || $b) {
                            echo "b";
                        }
                    }',
            ],
            'issetOnOneStringAfterAnother' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function foo(array $arr): void {
                        $a = "a";

                        if (!isset($arr[$a])) {
                            return;
                        }

                        foreach ([0, 1, 2, 3] as $i) {
                            if (!isset($arr[$a . $i])) {
                                echo "a";
                            }

                            $a = "hello";
                        }
                    }',
            ],
            'issetArrayCreation' => [
                'code' => '<?php
                    $arr = [];

                    foreach ([0, 1, 2, 3] as $i) {
                        $a = (int) (rand(0, 1) ? 5 : "010");

                        if (!isset($arr[$a])) {
                            $arr[$a] = 5;
                        } else {
                            $arr[$a] += 4;
                        }
                    }',
            ],
            'moreConvolutedArrayCreation' => [
                'code' => '<?php
                    function fetchRow() : array {
                        return ["c" => "UK"];
                    }

                    $arr = [];

                    foreach ([1, 2, 3] as $i) {
                        $row = fetchRow();

                        if (!isset($arr[$row["c"]])) {
                            $arr[$row["c"]] = 0;
                        }

                        $arr[$row["c"]] = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayOffset'],
            ],
            'moreConvolutedNestedArrayCreation' => [
                'code' => '<?php
                    function fetchRow() : array {
                        return ["c" => "UK"];
                    }

                    $arr = [];

                    foreach ([1, 2, 3] as $i) {
                        $row = fetchRow();

                        if (!isset($arr[$row["c"]]["foo"])) {
                            $arr[$row["c"]]["foo"] = 0;
                        }

                        $arr[$row["c"]]["foo"] = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayOffset'],
            ],
            'noParadoxInLoop' => [
                'code' => '<?php
                    function paradox2(): void {
                        $condition = rand() % 2 > 0;

                        if (!$condition) {
                            foreach ([1, 2] as $value) {
                                if ($condition) { }
                                $condition = true;
                            }
                        }
                    }',
            ],
            'noParadoxInListAssignment' => [
                'code' => '<?php
                    function foo(string $a): void {
                        if (!$a) {
                            list($a) = explode(":", "a:b");

                            if ($a) { }
                        }
                    }',
            ],
            'noParadoxAfterAssignment' => [
                'code' => '<?php
                    function get_bool(): bool {
                        return rand() % 2 > 0;
                    }

                    function leftover(): bool {
                        $res = get_bool();
                        if ($res === false) {
                            return true;
                        }
                        $res = get_bool();
                        if ($res === false) {
                            return false;
                        }
                        return true;
                    }',
            ],
            'noParadoxAfterArrayAppending' => [
                'code' => '<?php
                    /** @return array|false */
                    function array_append(array $errors) {
                        if ($errors) {
                            return $errors;
                        }
                        if (rand() % 2 > 0) {
                            $errors[] = "unlucky";
                        }
                        if ($errors) {
                            return false;
                        }
                        return $errors;
                    }',
            ],
            'noParadoxInCatch' => [
                'code' => '<?php
                    function maybe_returns_array(): ?array {
                        if (rand() % 2 > 0) {
                            return ["key" => "value"];
                        }
                        if (rand() % 3 > 0) {
                            throw new Exception("An exception occurred");
                        }
                        return null;
                    }

                    function try_catch_check(): array {
                        $arr = null;
                        try {
                            $arr = maybe_returns_array();
                            if (!$arr) { return [];  }
                        } catch (Exception $e) {
                            if (!$arr) { return []; }
                        }
                        return $arr;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'lotsaTruthyStatements' => [
                'code' => '<?php
                    class A {
                       /**
                        * @var ?string
                        */
                       public $a = null;
                       /**
                        * @var ?string
                        */
                       public $b = null;
                    }
                    function f(A $obj): string {
                      if (($obj->a !== null) == true) {
                        return $obj->a; // definitely not null
                      } elseif (!is_null($obj->b) == true) {
                        return $obj->b;
                      } else {
                        throw new \InvalidArgumentException("$obj->a or $obj->b must be set");
                      }
                    }',
            ],
            'lotsaFalsyStatements' => [
                'code' => '<?php
                    class A {
                       /**
                        * @var ?string
                        */
                       public $a = null;
                       /**
                        * @var ?string
                        */
                       public $b = null;
                    }
                    function f(A $obj): string {
                      if (($obj->a === null) == false) {
                        return $obj->a; // definitely not null
                      } elseif (is_null($obj->b) == false) {
                        return $obj->b;
                      } else {
                        throw new \InvalidArgumentException("$obj->a or $obj->b must be set");
                      }
                    }',
            ],
            'ifGetClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                      public function foo(): void {}
                    }

                    function takesA(A $a): void {
                      if (get_class($a) === B::class) {
                        $a->foo();
                      }
                    }',
            ],
            'ifNotEqualsGetClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                      public function foo(): void {}
                    }

                    function takesA(A $a): void {
                      if (get_class($a) !== B::class) {
                        // do nothing
                      } else {
                        $a->foo();
                      }
                    }',
            ],
            'nestedCheckWithSingleVarPerLevel' => [
                'code' => '<?php
                    function foo(?stdClass $a, ?stdClass $b): void {
                        if ($a) {
                            if ($b) {}
                        }
                    }',
            ],
            'nestedCheckWithTwoVarsPerLevel' => [
                'code' => '<?php
                    function foo(?stdClass $a, ?stdClass $b, ?stdClass $c, ?stdClass $d): void {
                        if ($a && $b) {
                            if ($c && $d) {}
                        }
                    }',
            ],
            'nestedCheckWithReturn' => [
                'code' => '<?php
                    function foo(?stdClass $a, ?stdClass $b): void {
                        if ($a === null) {
                            return;
                        }

                        if ($b) {
                            echo "hello";
                        }
                    }',
            ],
            'propertyFetchAfterNotNullCheck' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    $a = new A;

                    if ($a->foo === null) {
                        $a->foo = "hello";
                        exit;
                    }

                    if ($a->foo === "somestring") {}',
            ],
            'noParadoxForGetopt' => [
                'code' => '<?php
                    $options = getopt("t:");

                    try {
                        if (!isset($options["t"])) {
                            throw new Exception("bad");
                        }
                    } catch (Exception $e) {}',
            ],
            'instanceofInOr' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a): void {
                        if ($a instanceof B
                            || ($a instanceof C && rand(0, 1))
                        ) {
                            takesA($a);
                        }
                    }',
            ],
            'instanceofInOrNegated' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a, ?A $b, ?A $c): void {
                        if (!$a || ($b && $c)) {
                            return;
                        }

                        takesA($a);
                    }',
            ],
            'instanceofInBothOrs' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a): void {
                        if (($a instanceof B && rand(0, 1))
                            || ($a instanceof C && rand(0, 1))
                        ) {
                            takesA($a);
                        }
                    }',
            ],
            'instanceofInBothOrsWithSecondVar' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a, ?A $b): void {
                        if (($a instanceof B && $b instanceof B)
                            || ($a instanceof C && $b instanceof C)
                        ) {
                            takesA($a);
                            takesA($b);
                        }
                    }',
            ],
            'explosionOfCNF' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;

                        /** @var ?string */
                        public $bar;
                    }

                    $a1 = rand(0, 1) ? new A() : null;
                    $a4 = rand(0, 1) ? new A() : null;
                    $a5 = rand(0, 1) ? new A() : null;
                    $a7 = rand(0, 1) ? new A() : null;
                    $a8 = rand(0, 1) ? new A() : null;

                    if ($a1 || (($a4 && $a5) || ($a7 && $a8))) {}',
            ],
            'instanceofInCNFOr' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    function takesA(A $a): void {}

                    function foo(?A $a): void {
                        $c = rand(0, 1);
                        if (($a instanceof B || $a instanceof C)
                            && ($a instanceof B || $c)
                        ) {
                            takesA($a);
                        }
                    }',
            ],
            'reconcileNestedOrsInElse' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    function takesA(A $a): void {}

                    function foo(?A $a, ?B $b): void {
                        if ($a === null || $b === null || rand(0, 1)) {
                            // do nothing
                        } else {
                            takesA($a);
                        }
                    }',
            ],
            'getClassComparison' => [
                'code' => '<?php
                    class Foo {
                        public function bar() : void {}
                    }
                    class Bar extends Foo{
                        public function bar() : void {}
                    }

                    class Baz {
                        public function test(Foo $foo) : void {
                            if (get_class($foo) !== Foo::class) {
                                // do nothing
                            } else {
                                $foo->bar();
                            }
                        }
                    }',
            ],
            'callWithNonNullInTernary' => [
                'code' => '<?php
                    function sayHello(?int $a, ?int $b): void {
                        if ($a === null && $b === null) {
                            throw new \LogicException();
                        }

                        takesInt($a !== null ? $a : $b);
                    }

                    function takesInt(int $c) : void {}',
            ],
            'callWithNonNullInIf' => [
                'code' => '<?php
                    function sayHello(?int $a, ?int $b): void {
                        if ($a === null && $b === null) {
                            throw new \LogicException();
                        }

                        if ($a !== null) {
                            takesInt($a);
                        } else {
                            takesInt($b);
                        }
                    }

                    function takesInt(int $c) : void {}',
            ],
            'callWithNonNullInIfWithCallInElseif' => [
                'code' => '<?php
                    function sayHello(?int $a, ?int $b): void {
                        if ($a === null && $b === null) {
                            throw new \LogicException();
                        }

                        if ($a !== null) {
                            takesInt($a);
                        } elseif (rand(0, 1)) {
                            takesInt($b);
                        }
                    }

                    function takesInt(int $c) : void {}',
            ],
            'typeSimplification' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(A $a, A $b) : ?B {
                        if (($a instanceof B || !$b instanceof B) && $a instanceof B && $b instanceof B) {
                            return $a;
                        }

                        return null;
                    }',
            ],
            'instanceofNoRedundant' => [
                'code' => '<?php
                    function logic(Foo $a, Foo $b) : void {
                        if ((!$a instanceof Bat || !$b instanceof Bat)
                            && (!$a instanceof Bat || !$b instanceof Bar)
                            && (!$a instanceof Bar || !$b instanceof Bat)
                            && (!$a instanceof Bar || !$b instanceof Bar)
                        ) {

                        } else {
                            if ($b instanceof Bat) {}
                        }
                    }

                    class Foo {}
                    class Bar extends Foo {}
                    class Bat extends Foo {}',
            ],
            'explicitValuesInOrIf' => [
                'code' => '<?php
                    $s = rand(0, 1) ? "a" : "b";

                    if (($s === "a" && rand(0, 1)) || ($s === "b" && rand(0, 1))) {}',
            ],
            'explicitValuesInOrTernary' => [
                'code' => '<?php
                    $s = rand(0, 1) ? "a" : "b";

                    $a = (($s === "a" && rand(0, 1)) || ($s === "b" && rand(0, 1))) ? 1 : 0;',
            ],
            'boolComparison' => [
                'code' => '<?php
                    $a = (bool) rand(0, 1);

                    if (rand(0, 1)) {
                        $a = null;
                    }

                    if ($a !== (bool) rand(0, 1)) {
                        echo $a === false ? "a" : "b";
                    }',
            ],
            'stringConcatenationTrackedValid' => [
                'code' => '<?php
                    $x = "a";
                    $x = "_" . $x;
                    $array = [$x => 2];
                    echo $array["_a"];',
            ],
            'noMemoryIssueWithLongConditional' => [
                'code' => '<?php

                    function foo(int $c) : string {
                        if (!($c >= 0x5be && $c <= 0x10b7f)) {
                            return "LTR";
                        }

                        if ($c <= 0x85e) {
                            if ($c === 0x5be ||
                                $c === 0x5c0 ||
                                $c === 0x5c3 ||
                                $c === 0x5c6 ||
                                ($c >= 0x5d0 && $c <= 0x5ea) ||
                                ($c >= 0x5f0 && $c <= 0x5f4) ||
                                $c === 0x608 ||
                                ($c >= 0x712 && $c <= 0x72f) ||
                                ($c >= 0x74d && $c <= 0x7a5) ||
                                $c === 0x7b1 ||
                                ($c >= 0x7c0 && $c <= 0x7ea) ||
                                ($c >= 0x7f4 && $c <= 0x7f5) ||
                                $c === 0x7fa ||
                                ($c >= 0x800 && $c <= 0x815) ||
                                $c === 0x81a ||
                                $c === 0x824 ||
                                $c === 0x828 ||
                                ($c >= 0x830 && $c <= 0x83e) ||
                                ($c >= 0x840 && $c <= 0x858) ||
                                $c === 0x85e
                            ) {
                                return "RTL";
                            }
                        } elseif ($c === 0x200f) {
                            return "RTL";
                        } elseif ($c >= 0xfb1d) {
                            if ($c === 0xfb1d ||
                                ($c >= 0xfb1f && $c <= 0xfb28) ||
                                ($c >= 0xfb2a && $c <= 0xfb36) ||
                                ($c >= 0xfb38 && $c <= 0xfb3c) ||
                                $c === 0xfb3e ||
                                ($c >= 0x10a10 && $c <= 0x10a13) ||
                                ($c >= 0x10a15 && $c <= 0x10a17) ||
                                ($c >= 0x10a19 && $c <= 0x10a33) ||
                                ($c >= 0x10a40 && $c <= 0x10a47) ||
                                ($c >= 0x10a50 && $c <= 0x10a58) ||
                                ($c >= 0x10a60 && $c <= 0x10a7f) ||
                                ($c >= 0x10b00 && $c <= 0x10b35) ||
                                ($c >= 0x10b40 && $c <= 0x10b55) ||
                                ($c >= 0x10b58 && $c <= 0x10b72) ||
                                $c >= 0x10b78
                            ) {
                                return "RTL";
                            }
                        }

                        return "LTR";
                    }',
                'assertions' => [],
            ],
            'grandParentInstanceofConfusion' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends B {}

                    function bad(A $x) : void {
                        if (($x instanceof C && rand(0, 1)) || rand(0, 1)) {
                            return;
                        }

                        if ($x instanceof B) {
                            if ($x instanceof C) {}
                        }
                    }',
            ],
            'invertEquation' => [
                'code' => '<?php
                    /**
                     * @param mixed $width
                     * @param mixed $height
                     *
                     * @throws RuntimeException
                     */
                    function Foo($width, $height) : void {
                        if (!(is_int($width) || is_float($width)) || !(is_int($height) || is_float($height))) {
                            throw new RuntimeException("bad");
                        }

                        echo sprintf("padding-top:%s%%;", 100 * ($height/$width));
                    }',
            ],
            'invertLogic' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(?A $a) : A {
                        if (!$a || !($a instanceof B && rand(0, 1))) {
                            throw new Exception();
                        }

                        return $a;
                    }',
            ],
            'allowAssertionInElseif' => [
                'code' => '<?php
                class X {
                    public bool $a = false;
                    public bool $b = false;
                    public bool $c = false;
                }

                function foo(X $x) : void {
                    $a = false;
                    if ($x->b && $x->a) {
                    } elseif ($x->c) {
                        $a = true;
                    }

                    if ($x->c) {}
                    if ($a) {}
                }',
            ],
            'twoVarChangeInElseOnly' => [
                'code' => '<?php
                    class A {
                        public function takesA(A $a) : void {}

                        public function foo() : void {}
                    }

                    function formatRange(?A $from, ?A $to): void {
                        if (!$to && !$from) {
                            $to = new A();
                            $from = new A();
                        } elseif (!$from) {
                            $from = new A();
                            $from->takesA($to);
                        } else {
                            if (!$to) {
                                $to = new A();
                                $to->takesA($from);
                            }
                        }

                        $from->foo();
                        $to->foo();
                    }',
            ],
            'twoVarChangeInElseif' => [
                'code' => '<?php
                    class A {
                        public function takesA(A $a) : void {}

                        public function foo() : void {}
                    }

                    function formatRange(?A $from, ?A $to): void {
                        if (!$to && !$from) {
                            $to = new A();
                            $from = new A();
                        } elseif (!$from) {
                            $from = new A();
                            $from->takesA($to);
                        } elseif (!$to) {
                            $to = new A();
                            $to->takesA($from);
                        }

                        $from->foo();
                        $to->foo();
                    }',
            ],
            'testSimplishThing' => [
                'code' => '<?php
                    function foo(
                        bool $a,
                        bool $b,
                        bool $c,
                        bool $d,
                        bool $e,
                        bool $f,
                        bool $g,
                        bool $h,
                        bool $i,
                        bool $j
                    ): bool {
                        return ($a && $b)
                            || ($c && $d)
                            || ($e && $f)
                            || ($g && $h)
                            || ($i && $j);
                    }',
            ],
            'fineCheck' => [
                'code' => '<?php
                    function foo(bool $b, bool $c) : void {
                        if ((!$b || rand(0, 1)) && (!$c || rand(0, 1))) {}
                    }',
            ],
            'noParadoxInTernary' => [
                'code' => '<?php
                    function foo(?bool $b) : string {
                        return $b ? "a" : ($b === null ? "foo" : "b");
                    }',
            ],
            'cancelOutSameStatement' => [
                'code' => '<?php
                    function edit(?string $a, ?string $b): string {
                        if ((!$a && !$b) || ($a && !$b)) {
                            return "";
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'cancelOutDifferentStatement' => [
                'code' => '<?php
                    function edit(?string $a, ?string $b): string {
                        if (!$a && !$b) {
                            return "";
                        }

                        if ($a && !$b) {
                            return "";
                        }

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'moreChecks' => [
                'code' => '<?php
                    class B {}
                    class C {}

                    function foo(?B $b, ?C $c): B|C {
                        if (!$b && !$c) {
                            throw new Exception("bad");
                        }

                        if ($b && $c) {
                            return rand(0, 1) ? $b : $c;
                        }

                        if ($b) {
                            return $b;
                        }

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dependentType' => [
                'code' => '<?php
                    class A {
                        public function isValid() : bool {
                            return (bool) rand(0, 1);
                        }

                        public function foo() : void {}
                    }

                    function takesA(?A $a) : void {
                        $is_valid_a = $a && $a->isValid();

                        if ($is_valid_a) {
                            $a->foo();
                        }
                    }',
            ],
            'assignSameName' => [
                'code' => '<?php
                    function foo(string $value): string {
                        $value = "yes" === $value;
                        return !$value ? "foo" : "bar";
                    }',
            ],
            'dependentTypeUsedAfterCall' => [
                'code' => '<?php
                    function a(string $_b): void {}

                    function foo(?string $c): string {
                        $iftrue = $c !== null;

                        if ($c !== null) {
                            a($c);
                        }

                        if ($iftrue) {
                            return $c;
                        }

                        return "";
                    }',
            ],
            'notNullAfterSuccessfulNullsafeMethodCall' => [
                'code' => '<?php
                    interface X {
                        public function a(): bool;
                        public function b(): string;
                    }

                    function foo(?X $x): void {
                        if ($x?->a()) {
                            echo $x->b();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedTypeAfterIdenticalCheckWithOtherType' => [
                'code' => '<?php
                    function a(int $a, ?int $b = null): void
                    {
                        if ($a === $b) {
                            throw new InvalidArgumentException(sprintf("a can not be the same as b (b: %s).", $b));
                        }
                    }',
            ],
            'ThrowableInstanceOfThrowableMayBeFalse' => [
                'code' => '<?php

                    final class Handler
                    {
                        /**
                         * @var class-string<Throwable>[]
                         */
                        private array $dontReport = [];

                        /**
                         * @param class-string<Throwable> $throwable
                         */
                        public function dontReport(string $throwable): void
                        {
                            $this->dontReport[] = $throwable;
                        }

                        public function shouldReport(Throwable $t): bool
                        {
                            foreach ($this->dontReport as $tc) {
                                if ($t instanceof $tc) {
                                    return false;
                                }
                            }

                            return true;
                        }
                    }

                    $h = new Handler();
                    $h->dontReport(RuntimeException::class);

                    $h->shouldReport(new Exception());
                    $h->shouldReport(new RuntimeException());',
            ],
            'ThrowableInstanceOfThrowableMayBeTrue' => [
                'code' => '<?php

                    class Mapper
                    {
                        /** @param class-string<Throwable> $class */
                        final public function map(Throwable $throwable, string $class): ?Throwable
                        {
                            if (! $throwable instanceof $class) {
                                return null;
                            }

                            return $throwable;
                        }
                    }',
            ],
            'combineTwoOrredClausesWithUnnecessaryTerm' => [
                'code' => '<?php
                    function foo(bool $a, bool $b, bool $c): void {
                        if (($a && $b) || (!$a && $c)) {
                            //
                        } else {
                            if ($c) {}
                        }
                    }',
            ],
            'combineTwoOrredClausesWithMoreComplexUnnecessaryTerm' => [
                'code' => '<?php
                    function foo(bool $a, bool $b, bool $c): void {
                        if ((!$a && !$b) || ($a && $b) || ($a && $c)) {
                            throw new \Exception();
                        }

                        if ($a) {}
                    }',
            ],
            'instanceofInBothArmsOfATernaryConditionNarrowsTheBody' => [
                'code' => '<?php
                    interface Node {}
                    final class A implements Node {
                        public function __construct(public Node $left) {}
                    }
                    final class B implements Node {
                        public function __construct(public Node $left) {}
                    }

                    function f(bool $b, Node $c): Node {
                        if ($b ? $c instanceof A : $c instanceof B) {
                            /** @psalm-check-type-exact $c = A|B */;
                            return $c->left;
                        }

                        /** @psalm-check-type-exact $c = Node */;
                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofInTheBranchesOfAnOrGuardedByABoolNarrowsTheBody' => [
                'code' => '<?php
                    interface Node {}
                    final class A implements Node {
                        public function __construct(public Node $left) {}
                    }
                    final class B implements Node {
                        public function __construct(public Node $left) {}
                    }

                    function f(bool $b, Node $c): Node {
                        if (($b && $c instanceof A) || (!$b && $c instanceof B)) {
                            /** @psalm-check-type-exact $c = A|B */;
                            return $c->left;
                        }

                        /** @psalm-check-type-exact $c = Node */;
                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofInTheBranchesOfAnOrGuardedByTwoBoolsNarrowsTheBody' => [
                'code' => '<?php
                    interface Node {}
                    final class A implements Node {
                        public function __construct(public Node $left) {}
                    }
                    final class B implements Node {
                        public function __construct(public Node $left) {}
                    }

                    function f(bool $b, bool $d, Node $c): Node {
                        if (($b && $c instanceof A) || ($d && $c instanceof B)) {
                            /** @psalm-check-type-exact $c = A|B */;
                            return $c->left;
                        }

                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'ternaryConditionOfOtherVariablesNarrowsEachInItsArm' => [
                'code' => '<?php
                    interface Node {}
                    final class A implements Node {
                        public function __construct(public Node $left) {}
                    }
                    final class B implements Node {
                        public function __construct(public Node $left) {}
                    }

                    function f(bool $b, Node $c, Node $d): void {
                        if ($b ? $c instanceof A : $d instanceof B) {
                            /** @psalm-check-type-exact $c = Node */;
                            /** @psalm-check-type-exact $d = Node */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'ternaryWithAThrowingArmNarrowsByItsOtherArmWhateverItsConditionNests' => [
                'code' => '<?php
                    function f(bool $a, bool $b, bool $c, ?string $x): string {
                        if ((((((((((($a ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $b : $c) ? $x !== null : throw new Exception()) {
                            return $x;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternariesSideBySideInATernaryConditionAreExpanded' => [
                'code' => '<?php
                    function siblings(bool $a, bool $b, bool $c, ?string $x): string {
                        if ((($a ? $b : $c) && ($b ? $a : $c) && ($c ? $a : $b) && ($a ? $c : $b) && ($b ? $c : $a) && ($c ? $b : $a) && ($a ? $b : $a) && ($b ? $a : $b) && ($c ? $a : $c)) ? $x !== null : $x !== null) {
                            return $x;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'assignmentInATernaryOperandOfAnAndReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && ($x ? ($tag = get("b")) !== null : false) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAMatchOperandOfAnAndReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && match (true) { $x => ($tag = get("b")) !== null, default => false } && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInANestedTernaryOperandOfAnAndReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && ($x ? ($z ? ($tag = get("b")) !== null : false) : false) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInTheElseArmOfATernaryOperandReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && ($x ? false : ($tag = get("b")) !== null) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInANegatedTernaryOperandReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && !($x ? ($tag = get("b")) === null : true) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAnArmThatMayBeSkippedIsOnlyPossibleInTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && ($x ? ($tag = get("b")) !== null : $z) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInAnOredOperandOfAnAndIsPossibleInTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && (($x && ($tag = get("b")) !== null) || $z) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInACoalesceOperandOfAnAndIsPossibleInTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y, bool $z): void {
                        $tag = null;
                        if ($w && (($x ? true : null) ?? (($tag = get("b")) !== null)) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byReferenceWriteInATernaryOperandOfAnAndReachesTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    /** @param-out non-empty-string|null $value */
                    function fill(?string &$value): bool {
                        $value = get("b");
                        return true;
                    }

                    function f(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if ($w && ($x ? fill($tag) : false) && $y) {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                        /** @psalm-check-type-exact $tag = non-empty-string|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInATernaryOperandIsSeenByTheNextOperand' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $w, bool $x, bool $y): void {
                        $tag = null;
                        if ($w && ($x ? ($tag = get("b")) !== null : false) && strlen($tag) > 1 && $y) {
                            echo $tag;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryTestingTheVariableItsArmAssignsIsNegatedForBothValues' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(): void {
                        $tag = get("a");
                        if ($tag === null ? ($tag = get("b")) !== null : false) {
                            /** @psalm-check-type-exact $tag = non-empty-string */;
                        } else {
                            /** @psalm-check-type-exact $tag = non-empty-string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryConditionWithAConstantArmNarrowsTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(?string $a, bool $x): void {
                        if ($x ? $a !== null : false) {
                            /** @psalm-check-type-exact $a = string */;
                        } else {
                            /** @psalm-check-type-exact $a = string|null */;
                        }
                        if ($x ? $a === null : true) {
                            /** @psalm-check-type-exact $a = string|null */;
                        } else {
                            /** @psalm-check-type-exact $a = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueConditionNarrowsTheBody' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(?string $a, bool $x, bool $y): void {
                        if (match (true) { $x, $y => $a !== null, default => false }) {
                            /** @psalm-check-type-exact $a = string */;
                        } else {
                            /** @psalm-check-type-exact $a = string|null */;
                        }
                    }

                    function orThrow(?string $a, bool $x): void {
                        if (match (true) { $x => $a !== null, default => throw new Exception() }) {
                            /** @psalm-check-type-exact $a = string */;
                        }
                    }

                    function withoutDefault(?string $a, bool $x, bool $y): void {
                        if (match (true) { $x => $a !== null, $y => true }) {
                            /** @psalm-check-type-exact $a = string|null */;
                        }
                    }

                    /** @param int|bool $x */
                    function g(?string $a, $x): void {
                        if (match (true) { $x => $a !== null, default => true }) {
                            /** @psalm-check-type-exact $a = string|null */;
                        } else {
                            /** @psalm-check-type-exact $a = string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'literalIntAssertionsInsideAndOrOr' => [
                'code' => '<?php
                    final class Collection {
                        /** @psalm-assert-if-true 0 $this->count() */
                        public function isEmpty(): bool {
                            return $this->count() === 0;
                        }

                        public function count(): int {
                            return 0;
                        }
                    }

                    function foo(Collection $a, Collection $b): void {
                        if ($a->isEmpty() && $b->isEmpty()) {
                            return;
                        }

                        if ($a->isEmpty() || $a->isEmpty()) {
                            return;
                        }

                        if (!$a->isEmpty() || !$b->isEmpty()) {
                            echo $a->count();
                        }
                    }',
            ],
            'compareToIntInsideIfDNF' => [
                'code' => '<?php
                    function foo(?int $foo): void {
                        if (($foo && $foo !== 5) || (!$foo && rand(0,1))) {
                            return;
                        }

                        if ($foo === null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'compareToIntInsideIfCNF' => [
                'code' => '<?php
                    function baz(?int $foo): void {
                        if (
                            (!$foo || $foo !== 5) && ($foo || rand(0,1)) && ($foo !== 5 || rand(0, 1))
                        ) {
                            return;
                        }

                        if ($foo === null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'ternaryAssertionOnBool' => [
                'code' => '<?php
                    function test(string|object $s, bool $b) : string {
                        if (!$b || is_string($s)) {
                            return $b ? $s : "";
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'subclassAfterNegation' => [
                'code' => '<?php
                    abstract class Base {}
                    class A extends Base {}
                    class AChild extends A {}
                    class B extends Base {
                        public string $s = "";
                    }

                    function foo(Base $base): void {
                        if (!$base instanceof A || $base instanceof AChild) {
                            if ($base instanceof B && rand(0, 1)) {
                                echo $base->s;
                            }
                        }
                    }',
            ],
            'subclassAfterElseifNegation' => [
                'code' => '<?php
                    abstract class Base {}
                    class A extends Base {}
                    class AChild extends A {}
                    class B extends Base {
                        public string $s = "";
                    }

                    function foo(Base $base): void {
                        if ($base instanceof A && !($base instanceof AChild)) {
                            // do nothing
                        } elseif ($base instanceof B && rand(0, 1)) {
                            echo $base->s;
                        }
                    }',
            ],
            'staticPropertyNarrowedAfterEarlyReturn' => [
                'code' => '<?php
                    final class A {
                        public static ?int $x = null;
                    }

                    function f(): int {
                        if (A::$x === null) {
                            return 0;
                        }

                        return A::$x;
                    }',
            ],
            'staticPropertyArrayOffsetNarrowedAfterEarlyReturn' => [
                'code' => '<?php
                    final class A {
                        /** @var array{a?: int}|null */
                        public static ?array $x = null;
                    }

                    function f(): int {
                        if (A::$x === null || !isset(A::$x["a"])) {
                            return 0;
                        }

                        return A::$x["a"];
                    }',
            ],
            'staticPropertyPropertyNarrowedAfterEarlyReturn' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(): int {
                        if (A::$x === null || A::$x->y === null) {
                            return 0;
                        }

                        return A::$x->y;
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenAVariableOfTheSameNameIsAssigned' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(): int {
                        if (A::$x === null || A::$x->y === null) {
                            return 0;
                        }

                        $x = new A();
                        echo $x->y ?? 0;
                        $x = new A();

                        return A::$x->y;
                    }',
            ],
            'staticPropertyOffsetStaysNarrowedWhenAVariableOfTheSameNameIsAssigned' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, ?int> */
                        public static array $x = [];
                    }

                    /** @param array<string, ?int> $x */
                    function f(string $k, array $x): int {
                        if (A::$x[$k] === null) {
                            return count($x);
                        }

                        $x = [];

                        return A::$x[$k] + count($x);
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenALoopAssignsAVariableOfTheSameName' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(A $x): int {
                        if (A::$x === null || A::$x->y === null) {
                            return 0;
                        }

                        foreach ([$x, new A()] as $x) {
                            echo $x->y ?? 0;
                        }

                        return A::$x->y;
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenAVariableOfTheSameNameIsNarrowed' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(?A $x): int {
                        if (A::$x === null || A::$x->y === null) {
                            return 0;
                        }

                        if ($x !== null) {
                            return A::$x->y;
                        }

                        return 1;
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenTheConditionAssignsAVariableOfTheSameName' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(?A $x): int {
                        if (A::$x !== null && A::$x->y !== null && ($x = new A())) {
                            return A::$x->y + ($x->y ?? 0);
                        }

                        return 1;
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenThePropertyOfAClassWhoseNameEndsItsOwnIsAssigned' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    final class BA {
                        public static ?A $x = null;
                    }

                    function f(): int {
                        if (BA::$x === null || BA::$x->y === null) {
                            return 0;
                        }

                        A::$x = new A();
                        A::$x = new A();

                        return BA::$x->y;
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenThePropertyOfAClassWhoseNameEndsItsOwnIsNarrowed' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    final class BA {
                        public static ?A $x = null;
                    }

                    function f(): int {
                        if (BA::$x === null || BA::$x->y === null) {
                            return 0;
                        }

                        if (A::$x !== null) {
                            return BA::$x->y;
                        }

                        return 1;
                    }',
            ],
            'staticPropertyOfANamespacedClassAssignedInTheConditionMayBeNullAgain' => [
                'code' => '<?php
                    namespace N;

                    final class C {
                        public static ?string $s = null;
                    }

                    function f(): string {
                        if (C::$s === null || (C::$s = null) === null) {
                            return "a";
                        }

                        return "";
                    }',
            ],
            'staticPropertyPropertyStaysNarrowedWhenACallWritesAPropertyOfAVariableOfTheSameName' => [
                'code' => '<?php
                    final class Leaf {
                        public ?int $y = null;
                    }

                    final class Box {
                        public ?Leaf $p = null;

                        /** @psalm-external-mutation-free */
                        public function set(): void {
                            $this->p = new Leaf();
                        }
                    }

                    final class A {
                        public static ?Box $x = null;
                    }

                    function f(Box $x): int {
                        if (A::$x === null || A::$x->p === null || A::$x->p->y === null) {
                            return 0;
                        }

                        $x->set();

                        return A::$x->p->y;
                    }',
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedAndThenAnOffsetIsWritten' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        $a = ["test" => ""];
                        $a["other"] = 1;
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'",
                ],
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedAndThenUnioned' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        $a = ["test" => ""];
                        $a += ["other" => 1];
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'",
                ],
            ],
            'offsetKnownBeforeAnArrayUnionIsKeptAfterTheArrayWasAssigned' => [
                'code' => '<?php
                    final class O {
                        public ?int $p = null;
                    }

                    /** @param array<string, O> $b */
                    function f(O $o, array $b): int {
                        $a = ["o" => $o];

                        if ($a["o"]->p === null) {
                            return 0;
                        }

                        $a += $b;
                        $v = $a["o"]->p;
                        /** @psalm-check-type-exact $v = int */

                        return $v;
                    }',
            ],
            'offsetReadWithAKeyTheRightSideOfAnArrayUnionAssignsIsNotKept' => [
                'code' => '<?php
                    /** @param array{1: int, 2: string} $a */
                    function f(array $a): string {
                        $k = 1;
                        $_v = $a[$k];
                        $a += [$k = 2];
                        $w = $a[$k];
                        /** @psalm-check-type-exact $w = string */

                        return $w;
                    }',
            ],
            'offsetKnownBeforeAnArrayUnionIsNotKeptWhenItsRightSideAssignsTheArray' => [
                'code' => '<?php
                    final class O {
                        public ?int $p = null;
                    }

                    function f(O $o, O $o2): ?int {
                        $a = ["o" => $o];

                        if ($a["o"]->p === null) {
                            return 0;
                        }

                        $a += ($a = ["o" => $o2]);
                        $v = $a["o"]->p;
                        /** @psalm-check-type-exact $v = int|null */

                        return $v;
                    }',
            ],
            'offsetKnownBeforeAnArrayUnionIntoAnOffsetIsKept' => [
                'code' => '<?php
                    /** @param array<string, int> $b */
                    function f(array $b, int $i): int {
                        $a = ["x" => ["y" => $i > 0 ? $i : null]];

                        if ($a["x"]["y"] === null) {
                            return 0;
                        }

                        $a["x"] += $b;
                        $v = $a["x"]["y"];
                        /** @psalm-check-type-exact $v = int<1, max> */

                        return $v;
                    }',
            ],
            'offsetKnownBeforeAnArrayUnionIntoAPropertyIsKept' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, int|null> */
                        public array $a = [];
                    }

                    /** @param array<string, int> $b */
                    function f(A $o, array $b): int {
                        if (!isset($o->a["y"])) {
                            return 0;
                        }

                        $o->a += $b;
                        $v = $o->a["y"];
                        /** @psalm-check-type-exact $v = int */

                        return $v;
                    }',
            ],
            'referenceToAnOffsetIsDetachedWhenEveryBranchReassignsTheArray' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];

                    if (rand(0, 1)) {
                        $a = ["x" => 2];
                        $_v = $a["x"];
                    } else {
                        $a = ["x" => 3];
                        $_v = $a["x"];
                    }

                    $s = $r;
                    /** @psalm-check-type-exact $s = 1 */',
            ],
            'referenceToAnOffsetFollowsWhatEveryBranchWritesToIt' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];

                    if (rand(0, 1)) {
                        $a["x"] = 2;
                    } else {
                        $a["x"] = 3;
                    }

                    $s = $r;
                    /** @psalm-check-type-exact $s = 2|3 */',
            ],
            'referenceToAnOffsetIsDetachedWhenOneBranchReassignsTheArray' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];

                    if (rand(0, 1)) {
                        $a = ["x" => 2];
                        $_v = $a["x"];
                    } else {
                        $_v = $a["x"];
                    }

                    $s = $r;
                    /** @psalm-check-type-exact $s = 1 */',
            ],
            'offsetBoundByReferenceIsDetachedWhenEveryBranchReassignsTheArray' => [
                'code' => '<?php
                    $y = 1;
                    $a = [];
                    $a["x"] = &$y;

                    if (rand(0, 1)) {
                        $a = ["x" => 2];
                        $_v = $a["x"];
                    } else {
                        $a = ["x" => 3];
                        $_v = $a["x"];
                    }

                    $s = $y;
                    /** @psalm-check-type-exact $s = 1 */',
            ],
            'referenceToAnOffsetEveryBranchBindsAgainFollowsTheNewOffset' => [
                'code' => '<?php
                    $a = ["x" => 1];
                    $r = &$a["x"];

                    if (rand(0, 1)) {
                        $a = ["x" => 2];
                        $r = &$a["x"];
                    } else {
                        $a = ["x" => 3];
                        $r = &$a["x"];
                    }

                    $a["x"] = 7;
                    $s = $r;
                    /** @psalm-check-type-exact $s = 7 */',
            ],
            'referenceToAPropertyIsDetachedWhenABranchReassignsTheObject' => [
                'code' => '<?php
                    final class O {
                        public int $p = 1;
                    }

                    function f(O $o): void {
                        $o->p = 1;
                        $r = &$o->p;

                        if (rand(0, 1)) {
                            $o = new O();
                            $o->p = 2;
                        } else {
                            $o->p = 3;
                        }

                        $s = $r;
                        /** @psalm-check-type-exact $s = 1|3 */
                    }',
            ],
            'offsetKnownFromTheConditionIsKeptWhenTheArrayIsOnlyUnioned' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        $a += ["other" => 1];
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "'x'|null",
                ],
            ],
            'offsetKnownBeforeAnArrayUnionAssignmentIsKeptAfterTheIf' => [
                'code' => '<?php
                    /** @param mixed $extra */
                    function widget(bool $a, bool $b, $extra): string {
                        $variables = ["style" => "s", "uri" => "public://x"];
                        $key = $variables["uri"] . ".dims";

                        if ($a) {
                            $variables["width"] = 1;
                        } elseif ($b) {
                            $variables += $extra;
                        } else {
                            $variables["width"] = null;
                        }

                        $uri = $variables["uri"];
                        /** @psalm-check-type-exact $uri = "public://x" */

                        return $uri . $key;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand'],
                'php_version' => '8.0',
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassigned' => [
                'code' => '<?php
                    $dummy = ["test" => ""];
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        $a = $dummy;
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'",
                ],
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedInAnElseIf' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if (rand(0, 1)) {
                    } elseif ($a["test"] === null) {
                        $a = ["test" => ""];
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'|null",
                ],
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedInTheElse' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] !== null) {
                    } else {
                        $a = ["test" => ""];
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'",
                ],
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedInANestedIf' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        if (rand(0, 1)) {
                            $a = ["test" => ""];
                        }
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'|null",
                ],
            ],
            'offsetKnownFromTheConditionIsForgottenWhenTheArrayIsReassignedInALoop' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): string {
                        $a = ["test" => rand(0, 1) ? null : "x"];

                        if ($a["test"] === null) {
                            foreach ($xs as $_) {
                                $a = ["test" => ""];
                            }
                        }

                        $var = $a["test"];
                        /** @psalm-check-type-exact $var = ""|"x"|null */

                        return (string) $var;
                    }',
            ],
            'offsetKnownFromTheConditionIsForgottenWhenThePropertyIsReassigned' => [
                'code' => '<?php
                    final class A {
                        /** @var array{test: ""|"x"|null} */
                        public array $a = ["test" => null];
                    }

                    $o = new A();
                    $o->a = ["test" => rand(0, 1) ? null : "x"];

                    if ($o->a["test"] === null) {
                        $o->a = ["test" => ""];
                    }

                    $var = $o->a["test"];',
                'assertions' => [
                    '$var===' => "''|'x'",
                ],
            ],
            'arrayIsReplacedWhenTheConditionOnAnOffsetAlwaysHolds' => [
                'code' => '<?php
                    $dummy = ["test" => ""];

                    $a = ["test" => null];

                    if ($a["test"] === null) {
                        $a = $dummy;
                    }
                    $var = $a["test"];',
                'assertions' => [
                    '$a===' => "array{test: ''}",
                    '$var===' => "''",
                ],
            ],
            'offsetIsStillSetWhenTheConditionOnItAlwaysHolds' => [
                'code' => '<?php
                    /** @param array{test: null} $a */
                    function f(array $a): void {
                        if ($a["test"] === null) {
                            echo "x";
                        }
                        /** @psalm-check-type-exact $a = array{test: null} */
                    }',
            ],
            'offsetIsStillSetWhenTheConditionOnItNeverHolds' => [
                'code' => '<?php
                    /** @param array{test: int} $a */
                    function f(array $a): void {
                        if (is_string($a["test"])) {
                            echo "x";
                        }
                        /** @psalm-check-type-exact $a = array{test: int} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'offsetIsWrittenWhenTheConditionOnItAlwaysHolds' => [
                'code' => '<?php
                    /** @param array{test: null} $a */
                    function f(array $a): void {
                        if ($a["test"] === null) {
                            $a["test"] = "";
                        }
                        /** @psalm-check-type-exact $a = array{test: \'\'} */
                    }',
            ],
            'nestedArrayIsReplacedWhenTheConditionOnItsOffsetAlwaysHolds' => [
                'code' => '<?php
                    /** @param array{x: array{test: null}, y: int} $a */
                    function f(array $a): void {
                        if ($a["x"]["test"] === null) {
                            $a = ["x" => ["test" => ""], "y" => 1];
                        }
                        /** @psalm-check-type-exact $a = array{x: array{test: \'\'}, y: 1} */
                    }',
            ],
            'listIsReplacedWhenTheConditionOnAnOffsetAlwaysHolds' => [
                'code' => '<?php
                    /** @param list{null, int} $a */
                    function f(array $a): void {
                        if ($a[0] === null) {
                            $a = [1, 2];
                        }
                        /** @psalm-check-type-exact $a = list{1, 2} */
                    }',
            ],
            'unsealedArrayIsReplacedWhenTheConditionOnAnOffsetAlwaysHolds' => [
                'code' => '<?php
                    /** @param array{test: null, ...<string, int>} $a */
                    function f(array $a): void {
                        if ($a["test"] === null) {
                            $a = ["test" => ""];
                        }
                        /** @psalm-check-type-exact $a = array{test: \'\'} */
                    }',
            ],
            'optionalOffsetIsKeptWhenTheConditionOnItNeverHolds' => [
                'code' => '<?php
                    /** @param array{test?: int, other: int} $a */
                    function f(array $a): void {
                        if (isset($a["test"]) && is_string($a["test"])) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = array{other: int, test?: int} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'otherTypesOfAUnionAreKeptWhenTheArrayCannotBeTheValue' => [
                'code' => '<?php
                    /** @param array{test: null}|string $a */
                    function f($a): void {
                        if (is_array($a) && $a["test"] !== null) {
                            /** @psalm-check-type-exact $a = never */
                            return;
                        }
                        /** @psalm-check-type-exact $a = array{test: null}|string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'coalescedOffsetOfAnArrayThatCannotBeIsTheDefault' => [
                'code' => '<?php
                    /** @param array{t: null} $a */
                    function f(array $a): void {
                        if ($a["t"] !== null) {
                            $q = $a["o"] ?? "d";
                            /** @psalm-check-type-exact $q = "d" */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'coalescedOffsetOfAVariableThatCannotBeIsTheDefault' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;

                        if ($a !== null) {
                            $q = $a["o"] ?? "d";
                            /** @psalm-check-type-exact $q = "d" */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'emptyOffsetOfAnArrayThatCannotBeIsNotRedundant' => [
                'code' => '<?php
                    /** @param array{t: null} $a */
                    function f(array $a): void {
                        if ($a["t"] !== null) {
                            if (empty($a["o"])) {
                                echo "x";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'listIsKeptWhenAnOffsetIsWrittenWhereItCannotBe' => [
                'code' => '<?php
                    /** @param list{null, int} $a */
                    function f(array $a): void {
                        if ($a[0] !== null) {
                            $a[2] = 1;
                        }
                        /** @psalm-check-type-exact $a = list{null, int} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'arrayIsKeptWhenOffsetsAreWrittenWhereItCannotBe' => [
                'code' => '<?php
                    /** @param array{test: null} $a */
                    function f(array $a): void {
                        if ($a["test"] !== null) {
                            $a["other"] = 1;
                            $a["x"]["y"] = 2;
                        }
                        /** @psalm-check-type-exact $a = array{test: null} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'arrayIsKeptWhenAnOffsetOfAnItemIsWrittenWhereTheItemCannotBe' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int<0, max>, list{"", int}> $t
                     * @param int<0, max> $i
                     */
                    function f(array $t, int $i): void {
                        if ($t[$i][0] !== "") {
                            $t[$i][0] = "g";
                        }
                        $item = $t[$i];
                        /** @psalm-check-type-exact $t = non-empty-array<int<0, max>, list{"", int}> */
                        /** @psalm-check-type-exact $item = list{"", int} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'offsetOfAnEmptyArrayIsCreatedByAWriteToItsItem' => [
                'code' => '<?php
                    function f(): void {
                        $a = [];
                        if (isset($a["k"])) {}
                        $a["k"]["y"] = 1;
                        /** @psalm-check-type-exact $a = array{k: array{y: 1}} */
                    }',
            ],
            'offsetThatIsNotSetIsCreatedByAWriteToItsItem' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a): void {
                        if (!isset($a["k"])) {
                            if (rand(0, 1)) {
                                $a["k"]["y"] = 1;
                            }
                            /** @psalm-check-type-exact $a = array{k?: array{y: 1}|null, ...<string, mixed>} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
            ],
            'offsetThatDoesNotExistIsCreatedByAWriteToItsItem' => [
                'code' => '<?php
                    /** @param array<string, array<string, string>> $a */
                    function f(array $a): void {
                        if (!isset($a["k"]["n"]) && !array_key_exists("k", $a)) {
                            $a["k"]["x"] = "y";
                            /** @psalm-check-type-exact $a = array{k: array{x: "y"}, ...<string, array<string, string>>} */
                        }
                    }',
            ],
            'variableIsKeptWhenAnOffsetIsWrittenWhereItCannotBe' => [
                'code' => '<?php
                    /** @param array{x: int} $a */
                    function f(array $a): void {
                        if (!is_array($a)) {
                            $a["y"] = 1;
                        }
                        /** @psalm-check-type-exact $a = array{x: int} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'propertyNotInitializedYetIsInitializedByAnOffsetWrite' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, int> */
                        private array $cache;

                        /** @return array<string, int> */
                        public function get(): array {
                            if (!isset($this->cache)) {
                                $this->cache["a"] = 1;
                                /** @psalm-check-type-exact $this->cache = array{a: 1} */
                            }

                            return $this->cache;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'RedundantPropertyInitializationCheck'],
            ],
            'offsetKnownFromTheConditionIsKeptWhenTheArrayIsNotReassigned' => [
                'code' => '<?php
                    $a = ["test" => rand(0, 1) ? null : "x"];

                    if ($a["test"] === null) {
                        $a["other"] = 1;
                    }

                    $var = $a["test"];',
                'assertions' => [
                    '$var===' => "'x'|null",
                ],
            ],
            'intTruthinessIsNotParadoxicalAfterReassignment' => [
                'code' => '<?php
                    function f(int $n): void {
                        if ($n) {
                            $n = $n - 1;

                            if (!$n) {
                                echo "zero";
                            }
                        }
                    }',
            ],
            'clauseIsKeptByANestedScopeAfterAnEarlierReassignment' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        $a = load();

                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c) {
                            echo "c";
                        }

                        while ($c) {
                            $c = rand(0, 1) === 1;
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseIsKeptWhenANestedScopeAssignsAnotherVar' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c, bool $d): ?int {
                        $z = null;

                        if ($a === null && $b === null) {
                            return null;
                        }

                        while ($c) {
                            $z = load();
                            $c = rand(0, 1) === 1;
                        }

                        $y = $d ? ($z = load()) : 1;

                        if ($a === null) {
                            takesInt($b);
                        }

                        return $y ?? $z;
                    }',
            ],
            'clauseIsKeptWhenAMethodCallWritesAnotherProperty' => [
                'code' => '<?php
                    final class C {
                        public ?int $foo = 1;
                        public ?int $other = 1;

                        public function resetOther(): void {
                            $this->other = null;
                        }
                    }

                    function takesInt(int $_i): void {}

                    function f(C $o, ?int $b): void {
                        if ($o->foo === null && $b === null) {
                            return;
                        }

                        $o->resetOther();

                        if ($o->foo === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseIsKeptWhenAReferenceToAnotherVarIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(?int $a, ?int $b, ?int $c): ?int {
                        $r = &$c;

                        if ($a === null && $b === null) {
                            return null;
                        }

                        $r = null;

                        if ($a === null) {
                            takesInt($b);
                        }

                        return $c;
                    }',
            ],
            'clauseIsKeptWhenAReferenceToTheVarIsUnset' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;

                        if ($a === null && $b === null) {
                            return;
                        }

                        unset($r);

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
            ],
            'clauseIsKeptWhenOnlyAThrowingTernaryArmReassignsTheVar' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $v = $c ? throw new RuntimeException((string) ($a = load())) : 0;
                        echo $v;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'clauseIsKeptWhenAMethodCallInANestedScopeNarrowsTheVar' => [
                'code' => '<?php
                    final class A {
                        public function foo(): bool {
                            return true;
                        }
                    }

                    final class B {
                        public function foo(): bool {
                            return true;
                        }
                    }

                    function takesInt(int $_i): void {}

                    /** @param A|B $o */
                    function f($o, ?int $b, bool $c): void {
                        if ($o instanceof B && $b === null) {
                            return;
                        }

                        $x = $c ? $o->foo() : false;
                        echo (int) $x;

                        if ($o instanceof B) {
                            takesInt($b);
                        }
                    }',
            ],
            'truthinessOfANullableIntIsForgottenWhenItChanges' => [
                'code' => '<?php
                    final class B {
                        public ?int $p = null;

                        public function reset(): void {
                            $this->p = 0;
                        }
                    }

                    function reassigned(?int $x): void {
                        if ($x) {
                            $x = rand(0, 1);
                            if (!$x) {
                                echo "zero";
                            }
                        }
                    }

                    function decremented(?int $x): void {
                        if ($x) {
                            $x--;
                            if (!$x) {
                                echo "zero";
                            }
                        }
                    }

                    function byReference(?int $x): void {
                        if ($x) {
                            settype($x, "int");
                            if (!$x) {
                                echo "zero";
                            }
                        }
                    }

                    function property(B $b): void {
                        if ($b->p) {
                            $b->reset();
                            if (!$b->p) {
                                echo "zero";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'notNullClauseOfANullableIntIsLeftToItsType' => [
                'code' => '<?php
                    function f(?int $x): void {
                        if ($x !== null) {
                            if ($x === null) {
                                echo "never";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainNull'],
            ],
            'flagOnAnArrayOffsetNarrowsItInAnIfOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element)) {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInAnIfOnItsIsset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = isset($element["#value"]) && is_array($element["#value"]);
                        if (isset($element["#value"])) {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInTheElseOfAnIfOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (!array_key_exists("#value", $element)) {
                            return false;
                        } else {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItAfterAnIfOnTheOffsetReturned' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (!array_key_exists("#value", $element)) {
                            return false;
                        }
                        if ($isArray) {
                            return in_array($key, $element["#value"], false);
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInAnElseifOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key, bool $b): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if ($b) {
                            return true;
                        } elseif (array_key_exists("#value", $element)) {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInTheElseOfATernaryOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        return !array_key_exists("#value", $element)
                            ? false
                            : ($isArray ? in_array($key, $element["#value"], false) : false);
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItAfterAnAssertOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        assert(array_key_exists("#value", $element));
                        if ($isArray) {
                            return in_array($key, $element["#value"], false);
                        }
                        return false;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInASwitchCaseOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        switch (true) {
                            case array_key_exists("#value", $element):
                                if ($isArray) {
                                    return in_array($key, $element["#value"], false);
                                }
                        }
                        return false;
                    }',
            ],
            'flagOnTwoArrayOffsetsNarrowsBothInAnIfOnOne' => [
                'code' => '<?php
                    /** @param array{a?: mixed, b?: mixed} $arr */
                    function f(array $arr): int {
                        $ok = isset($arr["a"]) && is_int($arr["a"]) && isset($arr["b"]) && is_int($arr["b"]);
                        if (isset($arr["a"])) {
                            if ($ok) {
                                return $arr["a"] + $arr["b"];
                            }
                        }
                        return 0;
                    }',
            ],
            'flagOnAnArrayOffsetNarrowsItInAnIfOnTheOffsetAndAnotherCondition' => [
                'code' => '<?php
                    function f(array $element, string $key, bool $c): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element) && $c) {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
            ],
            'flagOnAVariableTheIfMakesCertainIsNotReported' => [
                'code' => '<?php
                    function f(mixed $x, bool $y): void {
                        $flag = is_string($x) && $y;
                        if (is_string($x)) {
                            if ($flag) {
                                echo $x;
                            }
                            if (!$flag) {
                                echo $x;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'truthyCheckOfAGlobalIsForgottenWhenAFunctionWritesIt' => [
                'code' => '<?php
                    function resetG(): void {
                        global $g;
                        $g = 0;
                    }

                    function f(): void {
                        global $g;
                        /** @var int $g */
                        if ($g) {
                            resetG();
                            if (!$g) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'truthyCheckOfAGlobalIsForgottenWhenAMethodWritesIt' => [
                'code' => '<?php
                    final class G {
                        public function reset(): void {
                            global $g;
                            $g = 0;
                        }
                    }

                    function f(G $o): void {
                        global $g;
                        /** @var int $g */
                        if ($g) {
                            $o->reset();
                            if (!$g) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'truthyCheckOfAGlobalIsForgottenWhenAConstructorWritesIt' => [
                'code' => '<?php
                    final class G {
                        public function __construct() {
                            global $g;
                            $g = 0;
                        }
                    }

                    function f(): void {
                        global $g;
                        /** @var int $g */
                        if ($g) {
                            new G();
                            if (!$g) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'truthyCheckOfAGlobalIsForgottenWhenAStaticMethodWritesIt' => [
                'code' => '<?php
                    final class G {
                        public static function reset(): void {
                            global $g;
                            $g = 0;
                        }
                    }

                    function f(): void {
                        global $g;
                        /** @var int $g */
                        if ($g) {
                            G::reset();
                            if (!$g) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'truthyCheckOfAGlobalStoredInVariableIsForgottenWhenAFunctionWritesIt' => [
                'code' => '<?php
                    function resetG(): void {
                        global $g;
                        $g = 0;
                    }

                    function f(): void {
                        global $g;
                        /** @var int $g */
                        $t = $g !== 0;
                        if ($t) {
                            resetG();
                            if ($g === 0) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'nullCheckStoredInVariableIsKeptWhenAClosureCapturingItByValueIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): int {
                        $f = function () use ($x): void {
                            echo (string) $x;
                        };
                        $notNull = $x !== null;
                        run($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
            ],
            'nullCheckStoredInVariableIsKeptWhenAClosureCapturingAnotherVariableByReferenceIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x, ?string $y): int {
                        $f = function () use (&$y): void {
                            $y = null;
                        };
                        $notNull = $x !== null;
                        run($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return (int) $y;
                    }',
            ],
            'nullCheckStoredInVariableIsKeptWhenAClosureCapturingItByReferenceIsNotPassed' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        run("rand");

                        if ($notNull) {
                            return strlen($x);
                        }

                        $f();

                        return 0;
                    }',
            ],
            'nullCheckThatABooleanAssignmentPassesByReferenceIsForgotten' => [
                'code' => '<?php
                    function setNull(?int &$x): bool {
                        $x = null;
                        return true;
                    }

                    function f(?int $a): void {
                        $r = ($a !== null && setNull($a));
                        if ($r) {
                            if ($a === null) {
                                echo "reached";
                            }
                        }
                    }',
            ],
            'nullCheckOfAParameterIsKeptWhenAClosureCapturingAVariableOfTheSameNameByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function (?string $x) use ($f): int {
                            $notNull = $x !== null;
                            $f();

                            if ($notNull) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
            ],
            'nullCheckOfAParameterIsKeptWhenAClosureCapturingAVariableOfTheSameNameByReferenceIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function (?string $x) use ($f): int {
                            $notNull = $x !== null;
                            run($f);

                            if ($notNull) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
            ],
            'nullCheckOfAParameterIsKeptWhenAssignedWithACallOfAClosureCapturingAVariableOfTheSameNameByReference' => [
                'code' => '<?php
                    function f(?string $x): Closure {
                        $f = function () use (&$x): bool {
                            $x = null;
                            return (bool) rand(0, 1);
                        };

                        return function (?string $x) use ($f): int {
                            $r = $x !== null && $f();

                            if ($r) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
            ],
            'nullCheckOfAParameterIsKeptWhenOredWithACallTakingAClosureCapturingAVariableOfTheSameNameByReference' => [
                'code' => '<?php
                    function run(callable $c): bool {
                        $c();
                        return (bool) rand(0, 1);
                    }

                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function (?string $x) use ($f): int {
                            if ($x === null || run($f)) {
                                return 0;
                            }

                            return strlen($x);
                        };
                    }',
            ],
            'nullCheckOfAVariableCapturedByValueIsKeptWhenAClosureCapturingItByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function () use ($x, $f): int {
                            $notNull = $x !== null;
                            $f();

                            if ($notNull) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
            ],
            'nullCheckIsKeptWhenAReturnedClosureCapturingAVariableOfTheSameNameByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $makeResetter = function () {
                            $x = "a";
                            return function () use (&$x): void {
                                $x = null;
                            };
                        };
                        $f = $makeResetter();
                        $notNull = $x !== null;
                        $f();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'nullCheckIsKeptWhenAClosureCapturingAStaticVariableOfTheSameNameByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $mk = function (): Closure {
                            static $x = null;
                            return function () use (&$x): void {
                                $x = null;
                            };
                        };
                        $k = $mk();
                        $notNull = $x !== null;
                        $k();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
            ],
            'nullCheckIsKeptWhenAClosureReturningAClosureCapturingItByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $g = function () use (&$x): void {
                            $x = null;
                        };
                        $mk = function () use ($g): Closure {
                            return $g;
                        };
                        $notNull = $x !== null;
                        $h = $mk();

                        if ($notNull) {
                            return strlen($x);
                        }

                        $h();

                        return 0;
                    }',
            ],
            'nullCheckIsKeptWhenAssignedWithACallOfAClosureReturningAClosureCapturingItByReference' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $g = function () use (&$x): void {
                            $x = null;
                        };
                        $mk = function () use ($g): Closure {
                            return $g;
                        };
                        $r = $x !== null && $mk() !== $g;

                        if ($r) {
                            return strlen($x);
                        }

                        $g();

                        return 0;
                    }',
            ],
            'orOfANegatedAndAPositiveDocblockArrayAssertionKeepsTheNonArrays' => [
                'code' => '<?php
                    /** @psalm-assert-if-true list<mixed> $x */
                    function isList(mixed $x): bool {
                        return is_array($x) && array_is_list($x);
                    }

                    /** @psalm-assert-if-true array<string, int> $x */
                    function isMapInt(mixed $x): bool {
                        return is_array($x);
                    }

                    /** @param array<array-key, mixed>|bool $x */
                    function f(array|bool $x): void {
                        if (!isList($x) || isMapInt($x)) {
                            /** @psalm-check-type-exact $x = array<string, int>|bool */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'elseOfAnIfTrueIfFalseArrayAssertionIsTheIfFalseType' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true list<string> $arg
                     * @psalm-assert-if-false array<string, string> $arg
                     */
                    function is_list_or_map(mixed $arg): bool {
                        return is_array($arg) && array_is_list($arg);
                    }

                    /** @param array<string, string>|list<string>|null $foo */
                    function f($foo): void {
                        if (!is_list_or_map($foo)) {
                            /** @psalm-check-type-exact $foo = array<string, string> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'xorNarrowsBothOperandsInTheBranchesThatFollow' => [
                'code' => '<?php
                    interface Runner {
                        public function run(): void;
                    }

                    function process(object $a, object $b): void {
                        if ($a instanceof Runner xor $b instanceof Runner) {
                            return;
                        }

                        if ($a instanceof Runner) {
                            $b->run();
                        }
                    }

                    function bothOrNone(?string $a, ?int $b): int {
                        if ($a === null xor $b === null) {
                            return 0;
                        }

                        if ($a === null) {
                            return 1;
                        }

                        return strlen($a) + $b;
                    }',
            ],
            'xorNarrowsTheOtherOperandInsideItsBranch' => [
                'code' => '<?php
                    /** @return true */
                    function onlyOne(bool $a, bool $b): bool {
                        if ($a xor $b) {
                            if ($a) {
                                return !$b;
                            }

                            return $b;
                        }

                        return true;
                    }

                    /** @return true */
                    function negated(bool $a, bool $b): bool {
                        if (!($a xor $b)) {
                            return true;
                        }

                        return $a ? !$b : $b;
                    }',
            ],
            'xorWithAnAssignmentInAnOperandKeepsBothTypes' => [
                'code' => '<?php
                    function f(bool $c, ?string $s): string {
                        if ($c xor ($t = $s) !== null) {
                            return $t ?? "a";
                        }

                        return $t ?? "b";
                    }',
            ],
            'xorChainOfSixOperandsIsAnalysed' => [
                'code' => '<?php
                    function chain6(bool $a, bool $b, bool $c, bool $d, bool $e, bool $f): int {
                        if ($a xor $b xor $c xor $d xor $e xor $f) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'xorOfOperandsWhoseDisjunctionIsKnownIsNotRedundant' => [
                'code' => '<?php
                    function wp(string $element): string {
                        $noopen  = !str_contains($element, "[");
                        $noclose = !str_contains($element, "]");
                        if ($noopen || $noclose) {
                            if ($noopen xor $noclose) {
                                return "stray";
                            }
                            return "none";
                        }
                        return "both";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'xorOfTwoChecksOfOneVariableNarrowsIt' => [
                'code' => '<?php
                    /** @return int|string */
                    function f(int|string|bool $x) {
                        if (is_int($x) xor is_string($x)) {
                            return $x;
                        }
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'xorOfOperandsWhoseNegatedDisjunctionIsKnownIsNotRedundant' => [
                'code' => '<?php
                    function negatedSide(bool $a, bool $b): string {
                        if (!$a || !$b) {
                            if ($a xor $b) {
                                return "one";
                            }
                            return "none";
                        }
                        return "both";
                    }',
            ],
            'boolVarNarrowingKeptAfterUnrelatedReassignmentInElseifCondition' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }
                    function f(?Bag $b, ?Bag $x, ?Bag $y, bool $c, bool $d): void {
                        $has = $x !== null;
                        if ($c) {
                            echo 1;
                        } elseif ($d && (($y = $b) !== null)) {
                            echo 2;
                        }
                        if ($has) {
                            echo $x->get();
                        }
                    }',
            ],
            'boolVarNarrowingKeptAfterUnrelatedReassignmentInConjunctionBeforeOr' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }
                    function f(?Bag $b, ?Bag $x, ?Bag $y, bool $c): bool {
                        $has = $x !== null;
                        return ($c && (($y = $b) !== null)) || ($has && $x->get() > 0);
                    }',
            ],
            'boolVarNarrowingKeptAfterReferenceAssignmentOfAnotherVariable' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }
                    function f(?Bag $b, ?Bag $x, ?Bag $y, bool $c): void {
                        $has = $x !== null;
                        if ($c) {
                            $y = &$b;
                        }
                        if ($has) {
                            echo $x->get();
                        }
                    }',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'copyingAPropertyToAnotherObjectKeepsTheClausesAboutIt' => [
                'code' => '<?php
                    final class A {
                        public ?int $p = null;
                    }

                    function f(A $a, A $other, bool $b): void {
                        if ($b && $other->p === null) {
                            return;
                        }
                        $a->p = $other->p;
                        if ($b && $other->p === null) {
                            echo "null";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'aWriteUnderAVariableKeyKeepsTheClausesAboutTheItemsItCannotWrite' => [
                'code' => '<?php
                    /**
                     * @param array{k: ?int, l: ?int, m: ?int} $a
                     * @param "l"|"m" $key
                     */
                    function f(array $a, string $key, bool $b): void {
                        if ($b && $a["k"] === null) {
                            return;
                        }
                        echo (int) $a[$key];
                        $a[$key] = null;
                        if ($b && $a["k"] === null) {
                            echo "null";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'anItemPassedByReferenceKeepsTheClausesAboutAnotherItem' => [
                'code' => '<?php
                    function set(?int &$x): void {
                        $x = null;
                    }

                    /** @param array{k: ?int, other: ?int} $a */
                    function f(array $a, bool $b): void {
                        if ($b && $a["other"] === null) {
                            return;
                        }
                        set($a["k"]);
                        if ($b && $a["other"] === null) {
                            echo "null";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'propertyNarrowedBeforeATryIsForgottenInFinallyWhenTheTryReassignsItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    function f(O $o): string {
                        if ($o->p === null) {
                            return "";
                        }

                        try {
                            $o = new O();
                        } finally {
                            echo $o->p->imm();
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyNarrowedBeforeATryIsForgottenAfterAContinuingCatchReassigningItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    function maybeThrow(): void {}

                    function f(O $o): string {
                        if ($o->p === null) {
                            return "";
                        }

                        try {
                            maybeThrow();
                        } catch (Exception $e) {
                            $o = new O();
                        }

                        return $o->p->imm();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyNarrowedBeforeATryIsForgottenAfterItsCatchWhenTheTryReassignsItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    function f(O $o): string {
                        if ($o->p === null) {
                            return "";
                        }

                        try {
                            $o = new O();
                            throw new Exception();
                        } catch (Exception $e) {
                        }

                        return $o->p->imm();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyNarrowedBeforeATernaryIsForgottenAfterABranchReassigningItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    function f(O $o): string {
                        if ($o->p === null) {
                            return "";
                        }

                        $_ = rand(0, 1) ? ($o = new O()) : null;

                        return $o->p->imm();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetAssignedBeforeATryIsForgottenInItsCatchWhenTheTryCallsAMethodWritingIt' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, string|null> */
                        public array $a = [];

                        public function f(): void {
                            $this->a["k"] = "a";

                            try {
                                $this->reset();
                            } catch (Exception $e) {
                                echo strlen($this->a["k"]);
                            }
                        }

                        public function reset(): void {
                            $this->a["k"] = null;

                            if (rand(0, 1)) {
                                throw new Exception();
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignedAlwaysTrueCallKeepsItsClauses' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-assert-if-true string $m
                     * @return ($m is string ? true : false)
                     */
                    function isStr(mixed $m): bool {
                        return is_string($m);
                    }

                    function f(string $s): void {
                        $y = isStr($s);
                        if (!$y) {
                            echo strlen($s);
                        }
                    }
                    PHP,
                'error_message' => 'NoValue',
                'error_levels' => ['DocblockTypeContradiction'],
                'php_version' => '8.0',
            ],
            'identityWithTrueOfTrueVarReportsTheIdentity' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): void {
                        if ($b) {
                            if ($b === true) {}
                        }
                    }
                    PHP,
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:13 - Type true for $b is always true',
            ],
            'identityWithFalseOfFalseVarReportsTheIdentity' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): void {
                        if (!$b) {
                            if ($b !== false) {}
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:13 - Type false for $b is always false, so its negation can never be true',
            ],
            'propertyNotInitializedYetIsCheckedWhenAnOffsetWriteInitializesIt' => [
                'code' => '<?php
                    interface EntityType {}
                    interface ContentEntityType extends EntityType {}

                    final class A {
                        /** @var ContentEntityType[] */
                        private $moderated = [];

                        /** @param array<string, EntityType> $definitions */
                        public function f(array $definitions): void {
                            if (!isset($this->moderated)) {
                                foreach ($definitions as $id => $definition) {
                                    $this->moderated[$id] = $definition;
                                }
                            }
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
                'error_levels' => ['DocblockTypeContradiction', 'RedundantPropertyInitializationCheck'],
            ],
            'staticPropertyOffsetIsForgottenWhenTheVariableOfItsKeyIsAssigned' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, ?int> */
                        public static array $x = [];
                    }

                    function f(string $x): int {
                        if (A::$x[$x] === null) {
                            return 0;
                        }

                        $x = strrev($x);

                        return A::$x[$x];
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'staticPropertyPropertyIsForgottenWhenTheStaticPropertyIsAssigned' => [
                'code' => '<?php
                    final class A {
                        public static ?A $x = null;
                        public ?int $y = null;
                    }

                    function f(A $x): int {
                        if (A::$x === null || A::$x->y === null) {
                            return 0;
                        }

                        A::$x = $x;

                        return A::$x->y;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'staticPropertyOfANamespacedClassIsForgottenWhenTheConditionAssignsIt' => [
                'code' => '<?php
                    namespace N;

                    final class A {
                        public function onlyA(): void {}
                    }
                    final class B {}
                    final class C {
                        public static A|B|null $p = null;
                    }

                    function f(A|B|null $value): void {
                        if (C::$p instanceof A && (C::$p = $value)) {
                            C::$p->onlyA();
                        }
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyOffsetIsRedundantlyCheckedAfterAVariableOfTheSameNameIsAssigned' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, bool> */
                        public static array $x = [];
                    }

                    function f(string $k): void {
                        if (A::$x[$k] && ($x = rand(0, 1)) && A::$x[$k]) {
                            echo $x;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'offsetOfAnArrayThatCannotBeIsNever' => [
                'code' => '<?php
                    /** @param array{test: null, other: int} $a */
                    function f(array $a): void {
                        if ($a["test"] !== null) {
                            $b = $a["other"];
                            echo $b;
                        }
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'offsetOfAVariableThatCannotBeIsNever' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;

                        if ($a !== null) {
                            $b = $a["x"];
                            echo $b;
                        }
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'contradictionAfterAnIfThatConditionallyDefinesAVariable' => [
                'code' => '<?php
                    function a(array $l): bool {
                        if (is_array($l) && isset($l["a"])) {
                            $after = $l["a"];
                        }

                        if (!is_array($l)) {
                            return false;
                        }

                        return true;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['RedundantCondition', 'MixedAssignment'],
            ],
            'contradictionAfterAnIfThatLeavesWhenItsConditionHolds' => [
                'code' => '<?php
                    function a(array $l, bool $b): bool {
                        if (is_array($l) && $b) {
                            return true;
                        }

                        if (!is_array($l)) {
                            return false;
                        }

                        return true;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['RedundantCondition'],
            ],
            'contradictionInAnElseIfAfterAnIfOnTheSameVariable' => [
                'code' => '<?php
                    function a(array $l, bool $b): void {
                        if (is_array($l) && $b) {
                        } elseif (!is_array($l)) {
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['RedundantCondition'],
            ],
            'aTernaryConditionReassigningAVariableDropsTheEarlierClausesOfIt' => [
                'code' => '<?php
                    function g(): ?int {
                        return rand(0, 1) ? 5 : null;
                    }

                    function f(?int $m, ?int $y): int {
                        if ($m !== null && $y === null) {
                            return 0;
                        }

                        return ($m = g()) !== null || rand(0, 1) ? ($m !== null ? $y : 1) : 1;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'onlyTheOperandOfAnOrContradictedByAnEarlierConditionIsAParadox' => [
                'code' => '<?php
                    final class A {}

                    function f(?A $a, ?A $b, string $s, string $t): void {
                        if ($a && $b) {
                            return;
                        }
                        if ($s === $t || ($a && $b)) {
                            echo "reached";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43',
                'error_levels' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'anOperandOfAnOrRepeatingAStringComparisonOfAnEarlierOneIsReported' => [
                'code' => '<?php
                    function f(string $s): int {
                        if ($s === "a" || $s === "b" || $s === "a") {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:57',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anOperandOfAnOrRepeatingAnIntComparisonOfAnEarlierOneIsReported' => [
                'code' => '<?php
                    function f(int $i): int {
                        if ($i === 1 || $i === 2 || $i === 1) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:53',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anOperandOfAnElseifOrRepeatingAnEarlierOneIsReported' => [
                'code' => '<?php
                    function f(int $i, bool $b): int {
                        if ($b) {
                            return 0;
                        } elseif ($i === 1 || $i === 2 || $i === 1) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:59',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anOperandOfAnOrKeywordRepeatingAnEarlierOneIsReported' => [
                'code' => '<?php
                    function f(int $i): int {
                        if ($i === 1 or $i === 2 or $i === 1) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:53',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anOrOperandRepeatingAnEarlierOneAfterAPureOperandIsReported' => [
                'code' => '<?php
                    function f(string $s, bool $b): int {
                        if ($s === "a" || $b || $s === "a") {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:49',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'aConditionThatContradictsItselfIsReported' => [
                'code' => '<?php
                    function f(?int $a, bool $b): void {
                        if ($a === null && $a !== null && $b) {
                            echo "unreachable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anIfConditionTestingAVariableBeforeAssigningItIsCheckedAgainstTheEnclosingIf' => [
                'code' => '<?php
                    function f(string $m): void {
                        if ($m !== "a") {
                            if (($m === "a") || (($m = strtolower($m)) && rand(0, 1))) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
            ],
            'aVariableReassignedInATernaryConditionMayBeNullInAnAndInItsElse' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $x, bool $y, bool $w): void {
                        $tag = get("a");

                        if ($tag === null && $w) {
                            echo 1;
                        } elseif (($x && ($tag = get("b")) === "b") ? $y : ($w && check($tag))) {
                            echo 2;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'aVariableReassignedInAnOrAfterAnotherMayBeNullInTheNextOperandOfAnAnd' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $y): void {
                        $tag = get("a");
                        $has = $tag !== null;

                        if ((($other = get("c")) === null || ($tag = get("b")) !== "b") && ($has && check($tag))) {
                            echo 1;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'aVariableReassignedInATernaryConditionAfterAnotherMayBeNullInItsElse' => [
                'code' => '<?php
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function check(string $value): bool {
                        return $value === "b";
                    }

                    function f(bool $y): void {
                        $tag = get("a");
                        $has = $tag !== null;

                        if ((($other = get("c")) === null || ($tag = get("b")) === "b") ? $y : ($has && check($tag))) {
                            echo 1;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'aTernaryConditionInAnAndContradictingTheIfBeforeAssigningItsVariableIsParadoxical' => [
                'code' => '<?php
                    function f(int $a, bool $x, bool $w, bool $c): void {
                        if ($a > 3 && $x) {
                            echo 1;
                        } elseif ($w && ((($a > 3 && $x) || ($a = rand(0, 9)) > 5) ? $w : $c) && rand(0, 1)) {
                            echo 2;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'anOperandContradictingAVariableReassignedInTheMiddleOfAnElseifAndIsReported' => [
                'code' => '<?php
                    /** @return non-empty-string|null */
                    function get(string $name): ?string {
                        return $name === "" ? null : $name;
                    }

                    function f(bool $x, bool $y): void {
                        if ($tag = get("a")) {
                            echo $tag;
                        } elseif ($x && ($tag = get("b")) && !$tag && $y) {
                            echo 2;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'instanceofStoredInVariableIsForgottenWhenTheVariableIsReassigned' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(): void;
                    }
                    class Baz implements Foo {}

                    function f(Foo $obj): void {
                        $isBar = $obj instanceof Bar;
                        $obj = new Baz();

                        if ($isBar) {
                            $obj->bar();
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'instanceofStoredInVariableDoesNotNarrowTheElseBranch' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(): void;
                    }

                    function f(Foo $obj): void {
                        $isBar = $obj instanceof Bar;

                        if ($isBar) {
                            echo "bar";
                        } else {
                            $obj->bar();
                        }
                    }',
                'error_message' => 'UndefinedInterfaceMethod',
            ],
            'functionCallStoredInVariableIsForgottenWhenTheVariableIsReassigned' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function f($x): string {
                        $isString = is_string($x);
                        $x = 1;

                        if ($isString) {
                            return $x;
                        }

                        return "";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'aFalsyStringMayNotBeTheNullOneOfTwo' => [
                'code' => '<?php
                    function f(?string $a, ?string $b): string {
                        if ($a !== null || $b !== null) {
                            if (!$a) {
                                return $b;
                            }
                        }

                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'anOffsetOfAnArrayAccessThatIsSetMayBeNull' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, ?DateTime> */
                    final class Dates implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        public function offsetGet(mixed $offset): ?DateTime {
                            return null;
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Dates $dates, ?DateTime $b): DateTime {
                        if (isset($dates["k"]) || $b) {
                            if ($dates["k"] === null) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'aVariableThatIsNotOfAnUnknownTypeMayBeNull' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Guard {
                        /**
                         * @psalm-mutation-free
                         * @psalm-assert-if-true !T $v
                         */
                        abstract public function isNot(mixed $v): bool;
                    }

                    /** @param Guard<covariant null> $g */
                    function f(Guard $g, ?DateTime $a, ?DateTime $b): DateTime {
                        if ($a === null || $b) {
                            if ($g->isNot($a)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'aStringThatIsOneOfTwoMayBeTheOneCheckedBefore' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t === "x" || $b) {
                            if ($t === "x" || $t === "y") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'aNumericStringMayLooselyEqualAnotherOne' => [
                'code' => '<?php
                    function f(string $t, ?DateTime $b): DateTime {
                        if ($t == "1" || $b) {
                            if ($t == "01") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'aNumericValueMayBeAString' => [
                'code' => '<?php
                    /** @param int|string|null $t */
                    function f($t, ?DateTime $b): DateTime {
                        if (is_string($t) || $b) {
                            if (is_numeric($t)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'anArrayMayBeCallable' => [
                'code' => '<?php
                    /** @param array<string>|int $t */
                    function f($t, ?DateTime $b): DateTime {
                        if (is_array($t) || $b) {
                            if (is_callable($t)) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'anObjectOfAnInterfaceMayBeFalsy' => [
                'code' => '<?php
                    function f(?Countable $t, ?DateTime $b): DateTime {
                        if (!$t || $b) {
                            if ($t instanceof Countable) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'anEmptyMagicPropertyMayHaveAValue' => [
                'code' => '<?php
                    /** @property string $p */
                    final class Options {
                        public function __get(string $name): string {
                            return "x";
                        }
                    }

                    function f(Options $o, ?DateTime $b): DateTime {
                        if (empty($o->p) || $b) {
                            if ($o->p === "x") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'anEmptyOffsetOfAnArrayAccessMayHaveADefaultValue' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, string> */
                    final class Options implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool {
                            return false;
                        }

                        public function offsetGet(mixed $offset): string {
                            return "x";
                        }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    function f(Options $o, ?DateTime $b): DateTime {
                        if (empty($o["k"]) || $b) {
                            if ($o["k"] === "x") {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'aNullIntMayBeAtLeastZero' => [
                'code' => '<?php
                    function f(?int $t, ?DateTime $b): DateTime {
                        if ($t === null || $b) {
                            if ($t >= 0) {
                                return $b;
                            }
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'aVariableAtTheEndOfAChainMayBeNullOnceTheOneInTheMiddleIsReassigned' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, ?DateTime $c): DateTime {
                        if ($a === null && $b === null) {
                            return new DateTime();
                        }

                        $b = null;

                        if ($b !== null && $c === null) {
                            return new DateTime();
                        }

                        return $a === null ? $c : new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['LooseEqualityComparison', 'RiskyTruthyFalsyComparison', 'RedundantCondition', 'TypeDoesNotContainType', 'TypeDoesNotContainNull', 'PossiblyNullArgument'],
            ],
            'coalesceOfTwoObjectsOfWhichOneWasTruthyBeforeItsReassignmentMayBeNull' => [
                'code' => '<?php
                    function f(?DateTime $a, ?DateTime $b, ?DateTime $c): DateTime {
                        if ($a || $b) {
                            $b = $c;

                            return $b ?? $a;
                        }

                        return new DateTime();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'nullCheckStoredInVariableIsForgottenWhenABranchMayAssignNull' => [
                'code' => '<?php
                    function f(?array $l): int {
                        $notNull = $l !== null;

                        if ($notNull) {
                            $l = rand(0, 1) ? [1] : null;
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenABranchAssignsNull' => [
                'code' => '<?php
                    function f(?array $l): int {
                        $notNull = $l !== null;

                        if (rand(0, 1)) {
                            $l = null;
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenAfterACatchWhenABranchOfTheTryAssignsNull' => [
                'code' => '<?php
                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(?array $l): int {
                        $notNull = $l !== null;

                        try {
                            if (rand(0, 1)) {
                                $l = null;
                                mayThrow();
                                $l = [1];
                            }
                        } catch (Exception $e) {}

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenInAFinallyWhenABranchOfTheTryAssignsNull' => [
                'code' => '<?php
                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(?array $l): void {
                        $notNull = $l !== null;

                        try {
                            if (rand(0, 1)) {
                                $l = null;
                                mayThrow();
                                $l = [1];
                            }
                        } finally {
                            if ($notNull) {
                                echo count($l);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'callAssertionOnPropertyStoredInVariableIsForgottenWhenThePropertyIsAssigned' => [
                'code' => '<?php
                    final class C {
                        public ?string $s = null;

                        /** @psalm-assert-if-true !null $this->s */
                        public function has(): bool {
                            return $this->s !== null;
                        }
                    }

                    function f(C $c): int {
                        $has = $c->has();
                        $c->s = null;

                        if ($has) {
                            return strlen($c->s);
                        }

                        return 0;
                    }',
                'error_message' => 'NullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturesItByReference' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $notNull = $x !== null;
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $f();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'issetStoredInVariableIsForgottenWhenABranchMayUnsetTheVariable' => [
                'code' => '<?php
                    function f(bool $init, bool $c, bool $d): void {
                        if ($init) {
                            $x = "a";
                        }

                        $hasX = isset($x);

                        if ($c) {
                            unset($x);

                            if ($d) {
                                $x = "b";
                            }
                        }

                        if ($hasX) {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'callAssertionOnPropertyStoredInVariableIsForgottenWhenThePropertyIsPassedByReference' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;

                        /** @psalm-assert-if-true !null $this->p */
                        public function hasP(): bool {
                            return $this->p !== null;
                        }
                    }

                    function setNull(?string &$s): void {
                        $s = null;
                    }

                    function f(C $c): int {
                        $has = $c->hasP();
                        setNull($c->p);

                        if ($has) {
                            return strlen($c->p);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckOfPropertyStoredInVariableIsForgottenWhenThePropertyIsPassedByReference' => [
                'code' => '<?php
                    final class C {
                        public ?string $p = null;

                        /** @psalm-assert-if-true !null $this->p */
                        public function hasP(): bool {
                            return $this->p !== null;
                        }
                    }

                    function setNull(?string &$s): void {
                        $s = null;
                    }

                    function f(C $c): int {
                        $has = $c->p !== null;
                        setNull($c->p);

                        if ($has) {
                            return strlen($c->p);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'functionCallStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = is_string($x);
                        $f();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        $f();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        run($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureLiteralCapturingItByReferenceIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): int {
                        $notNull = $x !== null;
                        run(function () use (&$x): void {
                            $x = null;
                        });

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsPassedToAMethod' => [
                'code' => '<?php
                    final class Runner {
                        public function run(callable $c): void {
                            $c();
                        }
                    }

                    function f(?string $x, Runner $r): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        $r->run($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsPassedToAStaticMethod' => [
                'code' => '<?php
                    final class Runner {
                        public static function run(callable $c): void {
                            $c();
                        }
                    }

                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        Runner::run($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckStoredInVariableIsForgottenWhenAClosureCapturingItByReferenceIsPassedToAConstructor' => [
                'code' => '<?php
                    final class Runner {
                        public function __construct(callable $c) {
                            $c();
                        }
                    }

                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };
                        $notNull = $x !== null;
                        new Runner($f);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckAssignedWithACallOfAClosureCapturingItByReferenceIsForgotten' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $f = function () use (&$x): bool {
                            $x = null;
                            return (bool) rand(0, 1);
                        };
                        $r = $x !== null && $f();

                        if ($r) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckOredWithACallOfAClosureCapturingItByReferenceIsForgotten' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $f = function () use (&$x): bool {
                            $x = null;
                            return (bool) rand(0, 1);
                        };

                        if ($x === null || $f()) {
                            return 0;
                        }

                        return strlen($x);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckOredWithACallTakingAClosureCapturingItByReferenceIsForgotten' => [
                'code' => '<?php
                    function run(callable $c): bool {
                        $c();
                        return (bool) rand(0, 1);
                    }

                    function f(?string $x): int {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        if ($x === null || run($f)) {
                            return 0;
                        }

                        return strlen($x);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckIsForgottenWhenAClosureCapturingItByReferenceIsCalledInAnotherClosureCapturingItByReference' => [
                'code' => '<?php
                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function () use (&$x, $f): int {
                            $notNull = $x !== null;
                            $f();

                            if ($notNull) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckIsForgottenWhenAClosureCapturingItByReferenceIsPassedInAnotherClosureCapturingItByReference' => [
                'code' => '<?php
                    function run(callable $c): bool {
                        $c();
                        return (bool) rand(0, 1);
                    }

                    function f(?string $x): Closure {
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function () use (&$x, $f): int {
                            if ($x === null || run($f)) {
                                return 0;
                            }

                            return strlen($x);
                        };
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckOfAGlobalIsForgottenWhenAClosureCapturingItByReferenceIsCalledInAnotherClosureBindingIt' => [
                'code' => '<?php
                    function f(): Closure {
                        global $x;
                        $f = function () use (&$x): void {
                            $x = null;
                        };

                        return function () use ($f): int {
                            global $x;
                            /** @var ?string $x */
                            $notNull = $x !== null;
                            $f();

                            if ($notNull) {
                                return strlen($x);
                            }

                            return 0;
                        };
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckIsForgottenWhenAClosureMadeInAClosureCapturingItByReferenceIsCalled' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $mk = function () use (&$x): Closure {
                            return function () use (&$x): void {
                                $x = null;
                            };
                        };
                        $g = $mk();
                        $notNull = $x !== null;
                        $g();

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckIsForgottenWhenAClosureMadeInAClosureCapturingItByReferenceIsPassedToAFunction' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    function f(?string $x): int {
                        $mk = function () use (&$x): Closure {
                            return function () use (&$x): void {
                                $x = null;
                            };
                        };
                        $g = $mk();
                        $notNull = $x !== null;
                        run($g);

                        if ($notNull) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'nullCheckIsForgottenWhenAssignedWithACallOfAClosureMadeInAClosureCapturingItByReference' => [
                'code' => '<?php
                    function f(?string $x): int {
                        $mk = function () use (&$x): Closure {
                            return function () use (&$x): bool {
                                $x = null;
                                return (bool) rand(0, 1);
                            };
                        };
                        $g = $mk();
                        $r = $x !== null && $g();

                        if ($r) {
                            return strlen($x);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'truthyCheckOfAGlobalIsKeptByACallThatDoesNotWriteIt' => [
                'code' => '<?php
                    function noop(): void {}

                    function f(): void {
                        global $g;
                        /** @var int $g */
                        if ($g) {
                            noop();
                            if (!$g) {
                                echo "unreachable";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'clauseOnAnotherVariableIsKeptByACallWritingAGlobal' => [
                'code' => '<?php
                    function resetG(): void {
                        global $g;
                        $g = 0;
                    }

                    function f(?int $x): void {
                        global $g;
                        /** @var ?int $g */
                        if ($g !== null && $x !== null) {
                            resetG();
                            if ($x === null) {
                                echo "unreachable";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'returnOfAVariableSetToNullThroughAReferenceIsNullable' => [
                'code' => '<?php
                    function f(?string $s, bool $b): string {
                        $r = &$s;
                        if ($s === null && !$b) {
                            return "";
                        }
                        $r = null;
                        if (!$b) {
                            return $s;
                        }
                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'nullCheckStoredInVariableIsForgottenWhenALoopAssignsNull' => [
                'code' => '<?php
                    function f(?array $l): int {
                        $notNull = $l !== null;

                        while (rand(0, 1)) {
                            $l = null;
                        }

                        if ($notNull) {
                            return count($l);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'booleanVariableNarrowingNotKeptInElseOfOr' => [
                'code' => <<<'PHP'
                    <?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $b, bool $c): void {
                        $has = $b !== null;
                        if ($has || $c) {
                            echo 1;
                        } else {
                            echo $b->get();
                        }
                    }
                    PHP,
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:18',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowingOfOrLeftOperandNotKeptAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $b, bool $c): void {
                        if ($b !== null || $c) {
                            echo 1;
                        }

                        echo $b->get();
                    }
                    PHP,
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deadOperandOnTheRightOfAnOrIsParadoxical' => [
                'code' => '<?php
                    final class Model {
                        public const A = "MODEL_A";
                        public const B = "MODEL_B";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== Model::A && $m !== Model::B) {
                            if ($flag || $m === Model::A) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:42',
            ],
            'deadOperandOnTheLeftOfAnOrIsParadoxical' => [
                'code' => '<?php
                    final class Model {
                        public const A = "MODEL_A";
                        public const B = "MODEL_B";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== Model::A && $m !== Model::B) {
                            if ($m === Model::A || $flag) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33',
            ],
            'deadOperandInAChainOfOrsIsParadoxical' => [
                'code' => '<?php
                    final class Model {
                        public const A = "MODEL_A";
                        public const B = "MODEL_B";
                    }

                    function pick(string $m, bool $flag, bool $other): int {
                        if ($m !== Model::A && $m !== Model::B) {
                            if ($flag || $other || $m === Model::B) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:52',
            ],
            'deadOperandAfterAnotherKeyIsReassignedIsParadoxical' => [
                'code' => '<?php
                    /** @param array<int, int> $a */
                    function g(array $a, int $i, int $j, int $k): void {
                        if ($a[$i] === 1 || ($j = $k) > 5 || $a[$i] === 1 || $a[$j] === 1) {
                            echo 1;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:62',
            ],
            'itemOfAKeyReassignedInAnElseifIsNotTheCheckedOne' => [
                'code' => '<?php
                    /** @param array<int, ?ArrayObject> $a */
                    function f(array $a, int $i, int $j, bool $b): void {
                        if ($a[$i] === null && $b) {
                            echo 1;
                        } elseif (($i = $j) > 5 && $b) {
                            $a[$i]->count();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
            ],
            'elseifRepeatingAConditionAfterItsKeyIsNarrowedIsParadoxical' => [
                'code' => '<?php
                    function takesInt(int $i): bool {
                        return $i > 0;
                    }

                    /** @param array<int, int> $a */
                    function f(array $a, ?int $i): void {
                        if ($a[$i] === 1) {
                            echo 1;
                        } elseif (takesInt($i) && $a[$i] === 1) {
                            echo 2;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:35',
                'error_levels' => ['PossiblyNullArgument', 'PossiblyNullArrayOffset'],
            ],
            'elseifRepeatingAConditionAfterAnotherKeyIsReassignedIsParadoxical' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a, string $k, string $l, string $m): void {
                        if (isset($a[$k])) {
                            echo 1;
                        } elseif (($l = $m) !== "" && isset($a[$k])) {
                            echo $l;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:35',
            ],
            'deadOperandNextToAnotherValueOfTheSameVariableIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if ("term_id" === $o) {
                            return "a";
                        }

                        if ("id" === $o || "term_id" === $o) {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:44',
            ],
            'deadLeftOperandNextToAnotherValueOfTheSameVariableIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if ($o === "a") {
                            return "a";
                        }

                        if ($o === "a" || $o === "b") {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'deadOperandOfTheSameVariableInAnElseIfIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if ($o === "a") {
                            return "a";
                        } elseif ($o === "b" || $o === "a") {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:49',
            ],
            'conditionRepeatedInTheBodyOfAnElseIfIsRedundant' => [
                'code' => '<?php
                    function f(int $a, bool $b, bool $c): int {
                        if ($b) {
                            return 1;
                        } elseif ($a > 5 && $c) {
                            if ($a > 5) {
                                return 2;
                            }
                        }
                        return 3;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
            ],
            'deadOperandOfAnElseIfAssigningAnotherVariableIsParadoxical' => [
                'code' => '<?php
                    function f(string $o, ?int $i): ?int {
                        if ($o === "a") {
                            return 1;
                        } elseif (($j = $i) !== null && $o === "a") {
                            return $j;
                        }

                        return null;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:35',
            ],
            'deadOperandOfAnElseIfAfterALongChainOfOrsIsParadoxical' => [
                'code' => '<?php
                    function f(string $s): void {
                        if ($s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e") {
                        } elseif ($s === "f" || $s === "c") {}
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:49',
            ],
            'deadOperandOfAValueAnInArrayExcludedIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if (in_array($o, ["term_id", "slug"], true)) {
                            return "a";
                        }

                        if ($o === "id" || $o === "term_id") {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:44',
            ],
            'deadOperandOfTheSameVariableInAChainOfOrsIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if ($o === "c") {
                            return "a";
                        }

                        if ($o === "a" || $o === "c" || $o === "b") {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:43',
            ],
            'deadOperandDeepInALongChainOfOrsIsParadoxical' => [
                'code' => '<?php
                    function f(string $o): string {
                        if ($o === "c") {
                            return "a";
                        }

                        if ($o === "a" || $o === "b" || $o === "d" || $o === "e" || $o === "f" || $o === "c" || $o === "g") {
                            return "b";
                        }

                        return "c";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:99',
            ],
            'deadOperandOfAnOrOfAndsTooLargeToNegateIsParadoxical' => [
                'code' => '<?php
                    /** @param mixed $a */
                    function f($a, int $x1, int $y1, int $x2, int $y2, int $x3, int $y3, int $x4, int $y4, int $x5, int $y5, int $x6, int $y6): void {
                        if (is_string($a)) {
                            return;
                        }

                        if ($x1 > 1 && $y1 > 1
                            || $x2 > 1 && $y2 > 1
                            || is_string($a)
                            || $x3 > 1 && $y3 > 1
                            || $x4 > 1 && $y4 > 1
                            || $x5 > 1 && $y5 > 1
                            || $x6 > 1 && $y6 > 1
                        ) {
                            echo "if";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'orOfAndsTooLargeToNegateWithOnlyDeadOperandsIsParadoxical' => [
                'code' => '<?php
                    /**
                     * @param mixed $a1
                     * @param mixed $a2
                     * @param mixed $a3
                     * @param mixed $a4
                     * @param mixed $a5
                     * @param mixed $a6
                     */
                    function f($a1, $a2, $a3, $a4, $a5, $a6, int $x1, int $x2, int $x3, int $x4, int $x5, int $x6): void {
                        if (is_string($a1) || is_string($a2) || is_string($a3) || is_string($a4) || is_string($a5) || is_string($a6)) {
                            return;
                        }

                        if (is_string($a1) && $x1 > 1
                            || is_string($a2) && $x2 > 1
                            || is_string($a3) && $x3 > 1
                            || is_string($a4) && $x4 > 1
                            || is_string($a5) && $x5 > 1
                            || is_string($a6) && $x6 > 1
                        ) {
                            echo "if";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - Condition (($a1 is string) && ($x1 is >1)) contradicts',
            ],
            'operandOfAnImpossibleTypeAtTheEndOfALongChainOfOrs' => [
                'code' => '<?php
                    function f(int $i): void {
                        if ($i === 1 || $i === 2 || $i === 3 || $i === 4 || $i === 5 || is_string($i)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:89',
            ],
            'operandAfterALongChainOfOrsSeesTheLiteralsItExcluded' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function f(string $s): bool {
                        return $s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e" || takesInt($s);
                    }',
                'error_message' => "InvalidScalarArgument - src" . DIRECTORY_SEPARATOR . "somefile.php:6:111 - Argument 1 of takesInt expects int, but 'f'|'g' provided",
            ],
            'operandAfterAShortChainOfOrsSeesTheLiteralsItExcluded' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function f(string $s): bool {
                        return $s === "a" || $s === "b" || takesInt($s);
                    }',
                'error_message' => "InvalidScalarArgument - src" . DIRECTORY_SEPARATOR . "somefile.php:6:69 - Argument 1 of takesInt expects int, but 'c'|'d'|'e'|'f'|'g' provided",
            ],
            'literalExcludedAgainDeepInALongChainOfOrs' => [
                'code' => '<?php
                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function f(string $s): bool {
                        return $s === "a" || $s === "b" || $s === "c" || $s === "d" || $s === "e" || $s === "b";
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:102',
            ],
            'operandAfterALongChainOfOrsOnALiteralAssignedInIt' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g" $s */
                    function f(string $s): bool {
                        return $s === "a" || $s === "b" || ($t = $s) === "c" || $s === "d" || $s === "e" || takesInt($t);
                    }',
                'error_message' => "InvalidScalarArgument - src" . DIRECTORY_SEPARATOR . "somefile.php:6:118 - Argument 1 of takesInt expects int, but 'd'|'e'|'f'|'g' provided",
            ],
            'operandAfterALongChainOfOrsOnTwoVariablesSeesTheLiteralsItExcluded' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @param "a"|"b"|"c"|"d"|"e" $s
                     * @param "a"|"b"|"c"|"d"|"e" $u
                     */
                    function f(string $s, string $u): bool {
                        return $s === "a" || $u === "a" || $s === "b" || $u === "b" || $s === "c" || $u === "d"
                            || takesInt($u);
                    }',
                'error_message' => "InvalidScalarArgument - src" . DIRECTORY_SEPARATOR . "somefile.php:10:41 - Argument 1 of takesInt expects int, but 'c'|'e' provided",
            ],
            'deadOperandNextToAnAssignmentOfAnotherVariableIsParadoxical' => [
                'code' => '<?php
                    function h(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function pick(string $m, bool $flag): string {
                        if ($m !== "a") {
                            if ($flag || ($n = h()) === "b" || $m === "a") {
                                return $n ?? "";
                            }
                        }

                        return "";
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:64',
            ],
            'deadOperandBeforeAnOperandAssigningItsVariableIsParadoxical' => [
                'code' => '<?php
                    function h(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== "a") {
                            if ($flag || $m === "a" || ($m = h()) === "b") {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:42',
            ],
            'deadOperandNextToAnArrowFunctionAssigningItsVariableIsParadoxical' => [
                'code' => '<?php
                    function accepts(callable $c): bool {
                        return (bool) $c();
                    }

                    function pick(string $m, bool $flag): int {
                        if ($m !== "a") {
                            if ($flag || accepts(static fn(): string => $m = "a") || $m === "a") {
                                return 1;
                            }
                        }

                        return 0;
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:86',
            ],
            'conditionOfOnlyValuesAnEarlierConditionExcludedIsParadoxical' => [
                'code' => '<?php
                    function test(string $value): int {
                        if ($value === "a" || $value === "b") {
                            return 1;
                        }

                        if ($value === "a" || $value === "b") {
                            return 2;
                        }

                        return 3;
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'staticPropertyNarrowedToDeclaredTypeAfterEarlyReturn' => [
                'code' => '<?php
                    final class A {
                        public static ?int $x = null;
                    }

                    function f(): string {
                        if (A::$x === null) {
                            return "";
                        }

                        return A::$x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'threeVarLogicWithChange' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    function foo(?string $a, ?string $b, ?string $c): void {
                        if ($a !== null || $b !== null || $c !== null) {
                            $c = null;

                            if ($a !== null) {
                                $d = $a;
                            } elseif ($b !== null) {
                                $d = $b;
                            } else {
                                $d = $c;
                            }

                            takesString($d);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'threeVarLogicWithException' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b, ?string $c): void {
                        if ($a !== null || $b !== null || $c !== null) {
                            if ($c !== null) {
                                throw new \Exception("bad");
                            }

                            if ($a !== null) {
                                $d = $a;
                            } elseif ($b !== null) {
                                $d = $b;
                            } else {
                                $d = $c;
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'invertedTwoVarLogicNotNestedWithVarChange' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a !== null || $b !== null) {
                            $b = null;
                        } else {
                            return "bad";
                        }

                        if ($a !== null) return $b;
                        return $a;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'invertedTwoVarLogicNotNestedWithElseif' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if (rand(0, 1)) {
                            // do nothing
                        } elseif ($a || $b) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'threeVarLogicWithElseifAndAnd' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b, ?string $c): string {
                        if ($a) {
                            // do nothing
                        } elseif ($b && $c) {
                            // do nothing here
                        } else {
                            return "bad";
                        }

                        if (!$a && !$b) return $c;
                        if (!$a) return $b;
                        return $a;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'twoVarLogicNotNestedWithElseifIncorrectlyReinforcedInIf' => [
                'code' => '<?php
                    function foo(?string $a, ?string $b): string {
                        if ($a) {
                            $a = "";
                        } elseif ($b) {
                            // do nothing
                        } else {
                            return "bad";
                        }

                        if (!$a) return $b;
                        return $a;
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'repeatedIfStatements' => [
                'code' => '<?php
                    /** @return string|null */
                    function foo(?string $a) {
                        if ($a) {
                            return $a;
                        }

                        if ($a) {

                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'repeatedConditionals' => [
                'code' => '<?php
                    function foo(?object $a): void {
                        if ($a) {
                            // do something
                        } elseif ($a) {
                            // can never get here
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'repeatedAndConditional' => [
                'code' => '<?php
                    class C {}
                    function foo(?C $a, ?C $b): void {
                        if ($a && $b) {
                            echo "a";
                        } elseif ($a && $b) {
                            echo "b";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'andConditionalAfterOrConditional' => [
                'code' => '<?php
                    function foo(string $a, string $b): void {
                        if ($a || $b) {
                            echo "a";
                        } elseif ($a && $b) {
                            echo "b";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'repeatedVarFromOrConditional' => [
                'code' => '<?php
                    function foo(string $a, string $b): void {
                        if ($a || $b) {
                            echo "a";
                        } elseif ($a) {
                            echo "b";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'typeDoesntEqualType' => [
                'code' => '<?php
                    $a = "hello";
                    $b = 5;
                    if ($a !== $b) {}',
                'error_message' => 'RedundantCondition',
            ],
            'stringConcatenationTrackedInvalid' => [
                'code' => '<?php
                    $x = "a";
                    $x = "_" . $x;
                    $array = [$x => 2];
                    echo $array["other"];',
                'error_message' => 'InvalidArrayOffset',
            ],
            'redundantTwoVarInElseif' => [
                'code' => '<?php
                    class A {}

                    $from = rand(0, 1) ? new A() : null;
                    $to = rand(0, 1) ? new A() : null;

                    if ($from === null && $to === null) {
                    } elseif ($from !== null) {
                    } elseif ($to !== null) {}',
                'error_message' => 'RedundantCondition',
            ],
            'paradoxInTernary' => [
                'code' => '<?php
                    function foo(string $input) : string {
                        return $input === "a" ? "bar" : ($input === "a" ? "foo" : "b");
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
            'mismatchingChecks' => [
                'code' => '<?php
                    function doesntFindBug(?string $old, ?string $new): void {
                        if (empty($old) && empty($new)) {
                            return;
                        }

                        if (($old && empty($new)) || ($new && empty($old))) {
                            return;
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'dependentTypeInvalidated' => [
                'code' => '<?php
                    class A {
                        public function isValid() : bool {
                            return (bool) rand(0, 1);
                        }

                        public function foo() : void {}
                    }

                    function takesA(?A $a) : void {
                        $is_valid_a = $a && $a->isValid();

                        if (rand(0, 1)) {
                            $is_valid_a = true;
                        }

                        if ($is_valid_a) {
                            $a->foo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'possiblyNullAfterFalsyNullsafeMethodCall' => [
                'code' => '<?php
                    interface X {
                        public function a(): bool;
                        public function b(): string;
                    }

                    function foo(?X $x): void {
                        if (!($x?->a())) {
                            echo $x->b();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayShapeListCanBeEmpty' => [
                'code' => '<?php
                    /** @param non-empty-list<mixed> $_list */
                    function foobar(array $_list): void {}

                    $list = random_int(0, 1) ? [] : ["foobar"];

                    foobar($list);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'clauseOnVarReassignedInWhileIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        while ($n-- > 0) {
                            $a = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInDoWhileIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        do {
                            $a = load();
                        } while ($n-- > 0);

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInForIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        for ($i = 0; $i < $n; $i++) {
                            $a = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInForeachIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        foreach ($list as $_) {
                            $a = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInTernaryIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $x = $c ? ($a = load()) : 1;
                        echo (int) $x;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInCoalesceIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $x = $list[0] ?? ($a = load());
                        echo (int) $x;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInAndOperandIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $x = $c && ($a = load()) !== 2;
                        echo (int) $x;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInOrOperandIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $x = $c || ($a = load()) !== 2;
                        echo (int) $x;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInSwitchCaseIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        switch ($n) {
                            case 1:
                                $a = load();
                                break;
                            default:
                                echo 1;
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInMatchArmIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        $x = match ($n) {
                            1 => ($a = load()),
                            default => 2,
                        };
                        echo (int) $x;

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'clauseOnVarReassignedInCatchIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        try {
                            mayThrow();
                        } catch (Exception) {
                            $a = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'clauseOnVarReassignedInFinallyIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, int $n, bool $c, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        try {
                            mayThrow();
                        } finally {
                            $a = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnIntTruthinessIsDroppedOnReassignment' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function zero(): int {
                        return 0;
                    }

                    function f(int $a, ?int $b): void {
                        if (!$a && $b === null) {
                            return;
                        }

                        $a = zero();

                        if (!$a) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnFloatTruthinessIsDroppedOnReassignment' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function zero(): float {
                        return 0.0;
                    }

                    function f(float $a, ?int $b): void {
                        if (!$a && $b === null) {
                            return;
                        }

                        $a = zero();

                        if (!$a) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnInArrayIsDroppedOnReassignment' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): int {
                        return rand(0, 5);
                    }

                    /** @param list<int> $list */
                    function f(int $a, ?int $b, array $list): void {
                        if (!in_array($a, $list, true) && $b === null) {
                            return;
                        }

                        $a = load();

                        if (!in_array($a, $list, true)) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOfElseifConditionIsDroppedWhenItsBodyReassignsTheVar' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(?int $x, bool $a): void {
                        if ($a) {
                            echo "a";
                        } elseif ($x !== null) {
                            $x = null;
                        } else {
                            return;
                        }

                        if (!$a) {
                            takesInt($x);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnPropertyIsDroppedWhenAMethodCallWritesIt' => [
                'code' => '<?php
                    final class C {
                        public ?int $foo = 1;

                        public function reset(): void {
                            $this->foo = null;
                        }
                    }

                    function takesInt(int $_i): void {}

                    function f(C $o, ?int $b): void {
                        if ($o->foo === null && $b === null) {
                            return;
                        }

                        $o->reset();

                        if ($o->foo === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAssignedThroughAReference' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;

                        if ($a === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnReferenceIsDroppedWhenTheVarItIsBoundToIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;

                        if ($r === null && $b === null) {
                            return;
                        }

                        $a = load();

                        if ($r === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAssignedThroughAReferenceInANestedScope' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        $r = &$a;

                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c) {
                            $r = load();
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInTheRightOfAnAndInAnIfConditionIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c && ($a = load()) !== 2) {
                            echo "c";
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInTheRightOfAnOrInAnIfConditionIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c || ($a = load()) !== 2) {
                            echo "c";
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInATernaryInAnIfConditionIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        if (($c ? ($a = load()) : 1) !== 3) {
                            echo "c";
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInAnElseifConditionIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c) {
                            echo "c";
                        } elseif (($a = load()) !== 2) {
                            echo "a";
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInACatchThatContinuesIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<int> $list */
                    function f(?int $a, ?int $b, array $list): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        foreach ($list as $_) {
                            try {
                                if (rand(0, 1)) {
                                    throw new Exception();
                                }
                            } catch (Exception $e) {
                                $a = load();
                                continue;
                            }
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAnElseifBodyAssignsItThroughAReference' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c, bool $d): void {
                        $r = &$a;

                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($c) {
                            echo "c";
                        } elseif ($d) {
                            $r = load();
                        } else {
                            return;
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAReferenceToItIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;

                        if ($a === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnReferenceIsDroppedWhenItsTargetIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;

                        if ($r === null && $b === null) {
                            return;
                        }

                        $a = load();

                        if ($r === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnReferenceIsDroppedWhenAnotherReferenceToTheSameVarIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;
                        $s = &$a;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnAReferenceToAReferenceIsDroppedWhenTheVarIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;
                        $s = &$r;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $a = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAChainOfReferencesIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;
                        $s = &$r;
                        $t = &$s;

                        if ($a === null && $b === null) {
                            return;
                        }

                        $t = load();

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnAReferenceToAReferenceIsDroppedWhenTheVarIsAssignedAfterTheMiddleReferenceIsRebound' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, ?int $c): void {
                        $r = &$a;
                        $s = &$r;
                        $r = &$c;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $a = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnAReferenceToAReferenceIsDroppedWhenTheMiddleReferenceIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;
                        $s = &$r;

                        if ($s === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($s === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReboundToItsOwnReferenceIsDroppedWhenTheReferenceIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b): void {
                        $r = &$a;
                        $a = &$r;

                        if ($a === null && $b === null) {
                            return;
                        }

                        $r = load();

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarIsDroppedWhenAReferenceFromAForeachByReferenceIsAssigned' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    /** @param list<?int> $list */
                    function f(array $list, ?int $b): void {
                        foreach ($list as &$v) {
                            $r = &$v;

                            if ($v === null && $b === null) {
                                return;
                            }

                            $r = load();

                            if ($v === null) {
                                takesInt($b);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'clauseOnVarReassignedInTheRightOfAnAndInAnElseifConditionIsDropped' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function load(): ?int {
                        return rand(0, 1) ? null : 1;
                    }

                    function f(?int $a, ?int $b, bool $c, bool $d): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        if ($d) {
                            echo "d";
                        } elseif ($c && ($a = load()) !== 5) {
                            echo "c";
                        }

                        if ($a === null) {
                            takesInt($b);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'truthyResultOfAnAssignedNullsafeCallContradictsItsNegation' => [
                'code' => '<?php
                    final class A {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    function f(?A $a): void {
                        if ($r = $a?->foo()) {
                            if (!$r) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'truthyNullableIntContradictsItsNegationInTheIf' => [
                'code' => '<?php
                    function f(?int $x): void {
                        if ($x) {
                            if (!$x) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyNullableIntOnTheLeftOfAndContradictsItsNegationInTheIf' => [
                'code' => '<?php
                    function f(?int $x, ?int $y): void {
                        if ($x && $y) {
                            if (!$x) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyNullableIntIsRedundantInTheIf' => [
                'code' => '<?php
                    function f(?int $x): void {
                        if ($x) {
                            if ($x) {
                                echo "always";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyIntOrFalseContradictsItsNegationInTheIf' => [
                'code' => '<?php
                    function f(int|false $x): void {
                        if ($x) {
                            if (!$x) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'truthyNullableIntContradictsItsNegationInTheElse' => [
                'code' => '<?php
                    function f(?int $x): void {
                        if (!$x) {
                            echo "falsy";
                        } else {
                            if (!$x) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyNullableIntContradictsItsNegationInTheElseif' => [
                'code' => '<?php
                    function f(bool $y, ?int $x): void {
                        if ($y) {
                            echo "y";
                        } elseif ($x) {
                            if (!$x) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyNullableIntContradictsItsNegationInTheTernaryElse' => [
                'code' => '<?php
                    function f(?int $x): int {
                        return !$x ? 0 : (!$x ? 1 : 2);
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'truthyNullableIntContradictsItsNegationAfterAssert' => [
                'code' => '<?php
                    function f(?int $x): void {
                        assert((bool) $x);
                        if (!$x) {
                            echo "never";
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'noValueIsLeftWhereTheNegationOfAnAlwaysTrueConditionHolds' => [
                'code' => '<?php
                    function f(int|string|null $x, bool $y): void {
                        if (!((!is_int($x) && !$y) || (!is_int($x) && $y) || is_int($x))) {
                            echo $x;
                        }
                    }',
                'error_message' => 'NoValue',
                'error_levels' => ['RedundantCondition', 'TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'truthyNullableIntContradictsItsNegationInASwitchCase' => [
                'code' => '<?php
                    function f(?int $x): void {
                        switch (true) {
                            case (bool) $x:
                                if (!$x) {
                                    echo "never";
                                }
                                break;
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:37',
                'error_levels' => ['RiskyTruthyFalsyComparison'],
            ],
            'flagOnAnArrayOffsetIsForgottenWhenTheOffsetIsReassignedInTheIf' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element)) {
                            $element["#value"] = rand(0, 1) ? "a" : [];
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:55',
            ],
            'reassignedFlagOnAnArrayOffsetDoesNotNarrowItInAnIfOnTheOffset' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element)) {
                            $isArray = (bool) rand(0, 1);
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:55',
            ],
            'flagOnAnArrayOffsetIsForgottenWhenTheRightOfAnAndReassignsTheArray' => [
                'code' => '<?php
                    function f(array $element, string $key): bool {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element) && ($element = ["#value" => "a"])) {
                            if ($isArray) {
                                return in_array($key, $element["#value"], false);
                            }
                        }
                        return false;
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:55',
                'error_levels' => ['InvalidLiteralArgument'],
            ],
            'nullOrNarrowedObjectWithPropertyCheckForgottenWhenObjectIsReassigned' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?Node $key): void {
                        if ($key === null || $key instanceof Variable && is_string($key->name)) {
                            $key = new Variable(new Node());
                            takeString($key->name);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullOrNarrowedObjectWithPropertyCheckForgottenWhenPropertyIsReassigned' => [
                'code' => '<?php
                    class Node {}
                    final class Variable extends Node {
                        public function __construct(public string|Node $name) {}
                    }
                    function takeString(?string $s): void {}
                    function f(?Node $key): void {
                        if ($key === null || $key instanceof Variable && is_string($key->name)) {
                            if ($key !== null) {
                                $key->name = new Node();
                                takeString($key->name);
                            }
                        }
                    }',
                'error_message' => 'expects null|string, but Node provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'flagOnAnArrayOffsetMakesItsTestRedundantInAnIfOnTheOffset' => [
                'code' => '<?php
                    function f(array $element): void {
                        $isArray = array_key_exists("#value", $element) && is_array($element["#value"]);
                        if (array_key_exists("#value", $element)) {
                            if (!$isArray || is_array($element["#value"])) {
                                echo "always";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:46',
            ],
            'xorTrueOperandMakesTheOtherOneFalse' => [
                'code' => '<?php
                    /** @return true */
                    function f(bool $a, bool $b): bool {
                        if ($a xor $b) {
                            if ($a) {
                                return $b;
                            }
                        }

                        return true;
                    }',
                'error_message' => 'FalsableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:40',
            ],
            'boolVarNarrowingDroppedAfterReferenceAssignment' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $b, ?Bag $x, bool $c): void {
                        $has = $x !== null;
                        if ($c) {
                            $x = &$b;
                        }
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolVarNarrowingDroppedByReassignmentInConjunctionBeforeOr' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $b, ?Bag $x, bool $c): bool {
                        $has = $x !== null;
                        return ($c && (($x = $b) !== null)) || ($has && $x->get() > 0);
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolVarNarrowingDroppedAfterReassignmentInElseifCondition' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $b, ?Bag $x, bool $c, bool $d): void {
                        $has = $x !== null;
                        if ($c) {
                            echo 1;
                        } elseif ($d && (($x = $b) !== null)) {
                            echo 2;
                        }
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'boolVarNarrowingDroppedAfterReassignmentOfAssignedVariableInElseifCondition' => [
                'code' => '<?php
                    final class Slot {
                        public string $attributes = "";
                    }

                    function f(?Slot $source, ?Slot $other, bool $b, bool $c): void {
                        $action = $source;
                        $hasAction = $action !== null;
                        if ($b) {
                            echo 1;
                        } elseif ($c && (($action = $other) !== null)) {
                            echo 2;
                        }
                        if ($hasAction) {
                            echo $action->attributes;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
        ];
    }
}
