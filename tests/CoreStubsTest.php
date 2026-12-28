<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class CoreStubsTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testDateIntervalCreateFromDateStringThrowsFromPhp83(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'MissingThrowsDocblock - somefile.php:3:28 - DateMalformedIntervalStringException is thrown',
        );

        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                function f(string $s): DateInterval {
                    return DateInterval::createFromDateString($s);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDateIntervalCreateFromDateStringExceptionIsADateException(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws DateMalformedIntervalStringException */
                function a(string $s): DateInterval {
                    return DateInterval::createFromDateString($s);
                }

                /** @throws Exception */
                function b(string $s): DateInterval {
                    return DateInterval::createFromDateString($s);
                }

                function c(string $s): ?DateInterval {
                    try {
                        return DateInterval::createFromDateString($s);
                    } catch (DateException $e) {
                        return null;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDateIntervalCreateFromDateStringDoesNotThrowBeforePhp83(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @return DateInterval|false */
                function f(string $s) {
                    return DateInterval::createFromDateString($s);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testReflectionClassLookupsOfAnUnknownMemberThatReturnFalseDoNotThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param ReflectionClass<object> $r */
                function hasName(ReflectionClass $r): bool {
                    return $r->hasProperty("name");
                }

                /** @param ReflectionClass<object> $r */
                function getC(ReflectionClass $r): mixed {
                    return $r->getConstant("NAME");
                }

                /** @param ReflectionClass<object> $r */
                function getRC(ReflectionClass $r): ReflectionClassConstant|false {
                    return $r->getReflectionConstant("NAME");
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testReflectionClassGetMethodOfAnUnknownMethodThrows(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'MissingThrowsDocblock - somefile.php:4:32 - ReflectionException is thrown',
        );

        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param ReflectionClass<object> $r */
                function getM(ReflectionClass $r): ReflectionMethod {
                    return $r->getMethod("name");
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'RecursiveArrayIterator::CHILD_ARRAYS_ONLY (#6464)' => [
            'code' => '<?php

            new RecursiveArrayIterator([], RecursiveArrayIterator::CHILD_ARRAYS_ONLY);',
        ];
        yield 'ReflectionEnum is generic like ReflectionClass' => [
            'code' => '<?php
            enum Suit: string
            {
                case Hearts = "H";
            }

            /**
             * @template T of UnitEnum
             * @param ReflectionEnum<T> $enum
             * @return class-string<T>
             */
            function enumName(ReflectionEnum $enum): string
            {
                return $enum->getName();
            }

            $name = enumName(new ReflectionEnum(Suit::class));',
            'assertions' => ['$name===' => 'class-string<Suit>'],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'ReflectionEnum subclass with @extends ReflectionEnum<Suit> is a ReflectionClass of the enum' => [
            'code' => '<?php
            enum Suit: string
            {
                case Hearts = "H";
            }

            /**
             * @extends ReflectionEnum<Suit>
             * @psalm-immutable
             */
            final class SuitReflection extends ReflectionEnum
            {
                public function __construct()
                {
                    parent::__construct(Suit::class);
                }
            }

            /** @param ReflectionClass<UnitEnum> $class */
            function takesClass(ReflectionClass $class): string
            {
                return $class->getName();
            }

            $name = (new SuitReflection())->getName();
            $same = takesClass(new SuitReflection());',
            'assertions' => ['$name===' => 'class-string<Suit>'],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'ReflectionEnum takes a string, also one checked with enum_exists' => [
            'code' => '<?php
            function f(string $name): bool
            {
                if (enum_exists($name)) {
                    return (new ReflectionEnum($name))->isBacked();
                }

                return (new ReflectionEnum($name))->isBacked();
            }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'RegexIterator and RecursiveRegexIterator accept INVERT_MATCH as a flag' => [
            'code' => '<?php
            $regex = new RegexIterator(new ArrayIterator(["a"]), "/a/", RegexIterator::GET_MATCH, RegexIterator::INVERT_MATCH);
            $regex->setFlags(RegexIterator::USE_KEY | RegexIterator::INVERT_MATCH);
            $flags = $regex->getFlags();
            new RecursiveRegexIterator(
                new RecursiveArrayIterator(["a"]),
                "/a/",
                RecursiveRegexIterator::GET_MATCH,
                RecursiveRegexIterator::INVERT_MATCH,
            );',
            'assertions' => [
                '$flags===' => '0|1|2|3',
            ],
        ];
        yield 'SplPriorityQueue::compare() compares priorities' => [
            'code' => '<?php
            /**
             * @extends SplPriorityQueue<int, string>
             * @psalm-capabilities read-props|write-this-props
             */
            final class MinQueue extends SplPriorityQueue {
                /**
                 * @param int $priority1
                 * @param int $priority2
                 * @psalm-pure
                 */
                public function compare($priority1, $priority2): int {
                    return $priority2 <=> $priority1;
                }
            }

            /** @param SplPriorityQueue<int, string> $queue */
            function compareInQueue(SplPriorityQueue $queue): int {
                return $queue->compare(1, 2);
            }',
        ];
        yield 'MultipleIterator iterates over the keys and the values of its iterators' => [
            'code' => '<?php
            /** @return MultipleIterator<string, int> */
            function multiple(): MultipleIterator {
                $multiple = new MultipleIterator();
                $multiple->attachIterator(new ArrayIterator(["a" => 1]));
                return $multiple;
            }

            $keys = multiple()->key();
            $values = multiple()->current();
            $wrapped = new IteratorIterator(multiple());
            $wrappedKeys = $wrapped->key();',
            'assertions' => [
                '$keys===' => 'array<array-key, null|string>',
                '$values===' => 'array<array-key, int|null>',
                '$wrappedKeys===' => 'array<array-key, null|string>|null',
            ],
        ];
        yield 'RecursiveRegexIterator accepts each of its modes' => [
            'code' => '<?php
            $iterator = new RecursiveArrayIterator(["a"]);
            new RecursiveRegexIterator($iterator, "/a/", RecursiveRegexIterator::MATCH);
            new RecursiveRegexIterator($iterator, "/a/", RecursiveRegexIterator::GET_MATCH);
            new RecursiveRegexIterator($iterator, "/a/", RecursiveRegexIterator::REPLACE);',
        ];
        yield 'proc_open() named arguments' => [
            'code' => '<?php

            proc_open(
                command: "ls",
                descriptor_spec: [],
                pipes: $pipes,
                cwd: null,
                env_vars: null,
                options: null
            );',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'Iterating over \DatePeriod (#5954) PHP7 Traversable' => [
            'code' => '<?php

            $period = new DatePeriod(
                new DateTimeImmutable("now"),
                DateInterval::createFromDateString("1 day"),
                new DateTime("+1 week")
            );
            $dt = null;
            foreach ($period as $dt) {
                echo $dt->format("Y-m-d");
            }',
            'assertions' => [
                '$period' => 'DatePeriod<DateTimeImmutable, DateTimeImmutable>',
                '$dt' => 'DateTimeImmutable|null',
            ],
            'ignored_issues' => [],
            'php_version' => '7.3',
        ];
        yield 'Iterating over \DatePeriod (#5954) PHP8 IteratorAggregate' => [
            'code' => '<?php

            $period = new DatePeriod(
                new DateTimeImmutable("now"),
                DateInterval::createFromDateString("1 day"),
                new DateTime("+1 week")
            );
            $dt = null;
            foreach ($period as $dt) {
                echo $dt->format("Y-m-d");
            }',
            'assertions' => [
                '$period' => 'DatePeriod<DateTimeImmutable, DateTimeImmutable>',
                '$dt' => 'DateTimeImmutable|null',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'Iterating over \DatePeriod (#5954), ISO string' => [
            'code' => '<?php

            $period = new DatePeriod("R4/2012-07-01T00:00:00Z/P7D");
            $dt = null;
            foreach ($period as $dt) {
                echo $dt->format("Y-m-d");
            }',
            'assertions' => [
                '$period' => 'DatePeriod<string, DateTime>',
                '$dt' => 'DateTime|null',
            ],
            'ignored_issues' => ['DeprecatedMethod'],
            'php_version' => '8.0',
        ];
        yield 'DatePeriod has no end with a number of recurrences, and no current date before the iteration' => [
            'code' => '<?php
            $period = new DatePeriod(new DateTimeImmutable("2026-01-01"), new DateInterval("P1D"), 3);
            $end = $period->end;
            $current = $period->current;
            ',
            'assertions' => [
                '$end' => 'DateTimeInterface|null',
                '$current' => 'DateTimeInterface|null',
            ],
        ];
        yield 'ReflectionClassConstant::getValue() of an enum case' => [
            'code' => '<?php
            enum Status { case Active; }
            $value = (new ReflectionClassConstant(Status::class, "Active"))->getValue();
            if ($value instanceof Status) {
                echo $value->name;
            }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'DOMElement::getAttributeNodeNS() of an attribute that is not there' => [
            'code' => '<?php
            function hasLang(DOMElement $element): bool {
                return $element->getAttributeNodeNS("urn:x", "lang") !== null;
            }

            function appendsNodes(DOMDocument $document, DOMElement $element): void {
                $document->append($element);
            }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'DatePeriod implements only Traversable on PHP 7' => [
            'code' => '<?php

            $period = new DatePeriod("R4/2012-07-01T00:00:00Z/P7D");
            if ($period instanceof IteratorAggregate) {}',
            'assertions' => [],
            'ignored_issues' => ['DeprecatedMethod'],
            'php_version' => '7.3',
        ];
        yield 'a class extending DatePeriod implements only Traversable on PHP 7' => [
            'code' => '<?php
            /**
             * @extends DatePeriod<string, DateTime>
             * @psalm-immutable
             */
            class Period extends DatePeriod {}

            $period = new Period("R4/2012-07-01T00:00:00Z/P7D");
            if ($period instanceof IteratorAggregate) {}',
            'assertions' => [],
            'ignored_issues' => ['DeprecatedMethod'],
            'php_version' => '7.3',
        ];
        yield 'DatePeriod implements IteratorAggregate on PHP 8' => [
            'code' => '<?php

            $period = new DatePeriod("R4/2012-07-01T00:00:00Z/P7D");
            if ($period instanceof IteratorAggregate) {}',
            'assertions' => [],
            'ignored_issues' => ['RedundantCondition', 'DeprecatedMethod'],
            'php_version' => '8.0',
        ];
        yield 'DatePeriod with TDate template param does not trigger TooManyTemplateParams' => [
            'code' => '<?php

            /** @param DatePeriod<DateTimeImmutable, DateTimeImmutable> $period */
            function foo(DatePeriod $period): void {
                foreach ($period as $dt) {
                    echo $dt->format("Y-m-d");
                }
            }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];
        yield 'DatePeriod with DateTime start binds TDate to DateTime' => [
            'code' => '<?php

            $period = new DatePeriod(
                new DateTime("now"),
                DateInterval::createFromDateString("1 day"),
                new DateTime("+1 week")
            );
            $dt = null;
            foreach ($period as $dt) {
                echo $dt->format("Y-m-d");
            }',
            'assertions' => [
                '$period' => 'DatePeriod<DateTime, DateTime>',
                '$dt' => 'DateTime|null',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];
        yield 'DateInterval::createFromDateString returns DateInterval|false on PHP 8.2' => [
            'code' => '<?php

            $i = DateInterval::createFromDateString("42 days");',
            'assertions' => [
                '$i' => 'DateInterval|false',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];
        yield 'DatePeriod getIterator returns correctly typed Iterator' => [
            'code' => '<?php

            $period = new DatePeriod(
                new DateTimeImmutable("now"),
                DateInterval::createFromDateString("1 day"),
                new DateTimeImmutable("+1 week")
            );
            $iterator = $period->getIterator();',
            'assertions' => [
                '$iterator' => 'Iterator<int, DateTimeImmutable>',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];
        yield 'DatePeriod getIterator with ISO string returns Iterator of DateTime' => [
            'code' => '<?php

            $period = new DatePeriod("R4/2012-07-01T00:00:00Z/P7D");
            $iterator = $period->getIterator();',
            'assertions' => [
                '$iterator' => 'Iterator<int, DateTime>',
            ],
            'ignored_issues' => ['DeprecatedMethod'],
            'php_version' => '8.2',
        ];
        yield 'DateInterval::createFromDateString returns DateInterval on PHP 8.3' => [
            'code' => '<?php

            $i = DateInterval::createFromDateString("42 days");
            echo $i->format("%d");',
            'assertions' => [
                '$i' => 'DateInterval',
            ],
            'ignored_issues' => [],
            'php_version' => '8.3',
        ];
        yield 'DateInterval::createFromDateString returns DateInterval on PHP 8.4' => [
            'code' => '<?php

            $i = DateInterval::createFromDateString("42 days");
            echo $i->format("%d");',
            'assertions' => [
                '$i' => 'DateInterval',
            ],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];
        yield 'sprintf yields a non-empty-string for non-empty-string value' => [
            'code' => '<?php

            /**
             * @param non-empty-string $foo
             * @return non-empty-string
             */
            function foo(string $foo): string
            {
                return sprintf("%s", $foo);
            }
            ',
        ];
        yield 'sprintf yields an empty string for an empty string param' => [
            'code' => '<?php

            $a = sprintf("%s", "");
            ',
            'assertions' => [
                '$a===' => "''",
            ],
        ];
        yield 'sprintf accepts Stringable values' => [
            'code' => '<?php

            $a = sprintf(
                "%s",
                new class implements Stringable { public function __toString(): string { return "hello"; } },
            );
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'json_encode returns a non-empty-string provided JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE' => [
            'code' => '<?php
                $a = json_encode([], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            ',
            'assertions' => [
                '$a===' => 'non-empty-string',
            ],
        ];
        yield 'json_encode returns a non-empty-string with JSON_THROW_ON_ERROR' => [
            'code' => '<?php
                $a = json_encode([], JSON_THROW_ON_ERROR | JSON_HEX_TAG);
                $b = json_encode([], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
                $c = json_encode([], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $d = json_encode([], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $e = json_encode([], JSON_PRESERVE_ZERO_FRACTION);
                $f = json_encode([], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            ',
            'assertions' => [
                '$a===' => 'non-empty-string',
                '$b===' => 'non-empty-string',
                '$c===' => 'non-empty-string',
                '$d===' => 'non-empty-string',
                '$e===' => 'false|non-empty-string',
                '$f===' => 'false|non-empty-string',
            ],
        ];
        yield 'str_starts_with/str_ends_with/str_contains redundant condition detection' => [
            'code' => '<?php
                $a1 = str_starts_with(uniqid(), "");
                /** @psalm-suppress InvalidLiteralArgument */
                $b1 = str_starts_with("", "random string");
                $c1 = str_starts_with(uniqid(), "random string");

                $a2 = str_ends_with(uniqid(), "");
                /** @psalm-suppress InvalidLiteralArgument */
                $b2 = str_ends_with("", "random string");
                $c2 = str_ends_with(uniqid(), "random string");

                $a3 = str_contains(uniqid(), "");
                /** @psalm-suppress InvalidLiteralArgument */
                $b3 = str_contains("", "random string");
                $c3 = str_contains(uniqid(), "random string");
            ',
            'assertions' => [
                '$a1===' => 'true',
                '$b1===' => 'false',
                '$c1===' => 'bool',
                '$a2===' => 'true',
                '$b2===' => 'false',
                '$c2===' => 'bool',
                '$a3===' => 'true',
                '$b3===' => 'false',
                '$c3===' => 'bool',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'PHP80-str_* function assert non-empty-string' => [
            'code' => '<?php
                /** @return non-empty-string */
                function after_str_contains(): string
                {
                    $string = file_get_contents("");
                    if (str_contains($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return non-empty-string */
                function after_str_starts_with(): string
                {
                    $string = file_get_contents("");
                    if (str_starts_with($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return non-empty-string */
                function after_str_ends_with(): string
                {
                    $string = file_get_contents("");
                    if (str_ends_with($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return non-empty-string */
                function after_strpos(): string
                {
                    $string = uniqid();
                    if (strpos($string, "foo") !== false) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return non-empty-string */
                function after_stripos(): string
                {
                    $string = uniqid();
                    if (stripos($string, "foo") !== false) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                $a = after_str_contains();
                $b = after_str_starts_with();
                $c = after_str_ends_with();
                $d = after_strpos();
                $e = after_stripos();
            ',
            'assertions' => [
                '$a===' => 'non-empty-string',
                '$b===' => 'non-empty-string',
                '$c===' => 'non-empty-string',
                '$d===' => 'non-empty-string',
                '$e===' => 'non-empty-string',
            ],
        ];
        yield 'str_starts_with/str_ends_with/str_contains with a non-falsy needle assert non-falsy-string' => [ // #9410
            'code' => '<?php
                /**
                 * @param non-empty-string $unknown
                 * @param non-falsy-string $needle
                 */
                function f(
                    string $a,
                    string $b,
                    string $c,
                    string $d,
                    string $e,
                    string $f,
                    string $g,
                    string $unknown,
                    string $needle,
                ): void {
                    if (str_starts_with($a, $needle)) {
                        /** @psalm-check-type-exact $a = non-falsy-string */;
                    }

                    if (str_ends_with($b, $needle)) {
                        /** @psalm-check-type-exact $b = non-falsy-string */;
                    }

                    if (str_contains($c, $needle)) {
                        /** @psalm-check-type-exact $c = non-falsy-string */;
                    }

                    // "0" starts with "0"
                    if (str_starts_with($d, "0")) {
                        /** @psalm-check-type-exact $d = non-empty-string */;
                    }

                    // the needle may be "0"
                    if (str_starts_with($e, $unknown)) {
                        /** @psalm-check-type-exact $e = non-empty-string */;
                    }

                    if (str_ends_with($f, "0")) {
                        /** @psalm-check-type-exact $f = non-empty-string */;
                    }

                    if (str_contains($g, "0")) {
                        /** @psalm-check-type-exact $g = non-empty-string */;
                    }
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'strpos and stripos found with a needle that may be empty assert nothing of the haystack' => [
            'code' => '<?php
                function contains(string $haystack, string $needle): bool {
                    if (strpos($haystack, $needle) !== false) {
                        if ($haystack === "") {
                            return true;
                        }
                    }
                    return false;
                }

                function containsCaseInsensitive(string $haystack, string $needle): bool {
                    if (stripos($haystack, $needle) !== false) {
                        if ($haystack === "") {
                            return true;
                        }
                    }
                    return false;
                }

                function haystack(): string {
                    return "";
                }

                /** @return non-empty-string */
                function needle(): string {
                    return "a";
                }

                $h = haystack();
                $with_empty_needle = strpos($h, "") !== false ? $h : "-";
                $with_non_empty_needle = strpos($h, needle()) !== false ? $h : "-";
                $case_insensitive_with_empty_needle = stripos($h, "") !== false ? $h : "-";
                $case_insensitive_with_non_empty_needle = stripos($h, needle()) !== false ? $h : "-";
                $truthy_with_needle_that_may_be_empty = strpos($h, haystack()) ? $h : "-";
                $with_non_falsy_needle = strpos($h, "ab") !== false ? $h : "-";
                $with_zero_needle = strpos($h, "0") !== false ? $h : "-";
                $case_insensitive_with_non_falsy_needle = stripos($h, "ab", 1) !== false ? $h : "-";
                $case_insensitive_with_zero_needle = stripos($h, "0") !== false ? $h : "-";
            ',
            'assertions' => [
                '$with_empty_needle===' => 'string',
                '$with_non_empty_needle===' => 'non-empty-string',
                '$case_insensitive_with_empty_needle===' => 'string',
                '$case_insensitive_with_non_empty_needle===' => 'non-empty-string',
                '$truthy_with_needle_that_may_be_empty===' => 'string',
                '$with_non_falsy_needle===' => 'non-falsy-string',
                '$with_zero_needle===' => 'non-empty-string',
                '$case_insensitive_with_non_falsy_needle===' => 'non-falsy-string',
                '$case_insensitive_with_zero_needle===' => 'non-empty-string',
            ],
            'ignored_issues' => ['RiskyTruthyFalsyComparison'],
        ];
        yield 'long || chain of str_starts_with asserts non-empty-string' => [
            'code' => '<?php
                /** @return non-empty-string */
                function quirks_doctype(string $public_id): string
                {
                    if (str_starts_with($public_id, "+//silmaril//dtd html pro v0r11 19970101//")
                        || str_starts_with($public_id, "-//as//dtd html 3.0 aswedit + extensions//")
                        || str_starts_with($public_id, "-//advasoft ltd//dtd html 3.0 aswedit + extensions//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0 level 1//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0 level 2//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0 strict level 1//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0 strict level 2//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0 strict//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.0//")
                        || str_starts_with($public_id, "-//ietf//dtd html 2.1e//")
                        || str_starts_with($public_id, "-//ietf//dtd html 3.0//")
                        || str_starts_with($public_id, "-//ietf//dtd html 3.2 final//")
                        || str_starts_with($public_id, "-//ietf//dtd html 3.2//")
                        || str_starts_with($public_id, "-//ietf//dtd html 3//")
                        || str_starts_with($public_id, "-//ietf//dtd html level 0//")
                        || str_starts_with($public_id, "-//ietf//dtd html level 1//")
                        || str_starts_with($public_id, "-//ietf//dtd html level 2//")
                    ) {
                        return $public_id;
                    }
                    throw new RuntimeException();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield "PHP80-str_* function doesn't subtract string after assertion" => [
            'code' => '<?php
                /** @return false|string */
                function after_str_contains()
                {
                    $string = file_get_contents("");
                    if (!str_contains($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return false|string */
                function after_str_starts_with()
                {
                    $string = file_get_contents("");
                    if (!str_starts_with($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }

                /** @return false|string */
                function after_str_ends_with()
                {
                    $string = file_get_contents("");
                    if (!str_ends_with($string, "foo")) {
                        return $string;
                    }
                    throw new RuntimeException();
                }
                $a = after_str_contains();
                $b = after_str_starts_with();
                $c = after_str_ends_with();
            ',
            'assertions' => [
                '$a===' => 'false|string',
                '$b===' => 'false|string',
                '$c===' => 'false|string',
            ],
        ];
        yield "str_contains doesn't yield InvalidLiteralArgument for __DIR__" => [
            'code' => '<?php
                $d = __DIR__;
                echo str_contains($d, "psalm");
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'glob return types' => [
            'code' => <<<'PHP'
                <?php
                /** @var int-mask<GLOB_NOCHECK> */
                $maybeNocheckFlag = 0;
                /** @var int-mask<GLOB_ONLYDIR> */
                $maybeOnlydirFlag = 0;

                /** @var string */
                $string = '';

                $emptyPatternNoFlags = glob( '' );
                $emptyPatternWithoutNocheckFlag1 = glob( '', GLOB_MARK );
                $emptyPatternWithoutNocheckFlag2 = glob( '' , GLOB_NOSORT | GLOB_NOESCAPE);
                $emptyPatternWithoutNocheckFlag3 = glob( '' , GLOB_MARK | GLOB_NOSORT  | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ONLYDIR | GLOB_ERR);
                $emptyPatternWithNocheckFlag1 = glob( ''  , GLOB_NOCHECK);
                $emptyPatternWithNocheckFlag2 = glob( '' , GLOB_NOCHECK | GLOB_MARK);
                $emptyPatternWithNocheckFlag3 = glob( '' , GLOB_NOCHECK | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $emptyPatternWithNocheckAndOnlydirFlag1 = glob( '' , GLOB_NOCHECK | GLOB_ONLYDIR);
                $emptyPatternWithNocheckAndOnlydirFlag2 = glob( '' , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK);
                $emptyPatternWithNocheckAndOnlydirFlag3 = glob( '' , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $emptyPatternWithNocheckFlagAndMaybeOnlydir = glob( '' , GLOB_NOCHECK | $maybeOnlydirFlag);
                $emptyPatternMaybeWithNocheckFlag = glob( '' , $maybeNocheckFlag);
                $emptyPatternMaybeWithNocheckFlagAndOnlydir = glob( '' , $maybeNocheckFlag | GLOB_ONLYDIR);
                $emptyPatternMaybeWithNocheckFlagAndMaybeOnlydir = glob( '' , $maybeNocheckFlag | $maybeOnlydirFlag);

                $nonEmptyPatternNoFlags = glob( 'pattern' );
                $nonEmptyPatternWithoutNocheckFlag1 = glob( 'pattern', GLOB_MARK );
                $nonEmptyPatternWithoutNocheckFlag2 = glob( 'pattern' , GLOB_NOSORT | GLOB_NOESCAPE);
                $nonEmptyPatternWithoutNocheckFlag3 = glob( 'pattern' , GLOB_MARK | GLOB_NOSORT  | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ONLYDIR | GLOB_ERR);
                $nonEmptyPatternWithNocheckFlag1 = glob( 'pattern'  , GLOB_NOCHECK);
                $nonEmptyPatternWithNocheckFlag2 = glob( 'pattern' , GLOB_NOCHECK | GLOB_MARK);
                $nonEmptyPatternWithNocheckFlag3 = glob( 'pattern' , GLOB_NOCHECK | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $nonEmptyPatternWithNocheckAndOnlydirFlag1 = glob( 'pattern' , GLOB_NOCHECK | GLOB_ONLYDIR);
                $nonEmptyPatternWithNocheckAndOnlydirFlag2 = glob( 'pattern' , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK);
                $nonEmptyPatternWithNocheckAndOnlydirFlag3 = glob( 'pattern' , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $nonEmptyPatternWithNocheckFlagAndMaybeOnlydir = glob( 'pattern' , GLOB_NOCHECK | $maybeOnlydirFlag);
                $nonEmptyPatternMaybeWithNocheckFlag = glob( 'pattern' , $maybeNocheckFlag);
                $nonEmptyPatternMaybeWithNocheckFlagAndOnlydir = glob( 'pattern' , $maybeNocheckFlag | GLOB_ONLYDIR);
                $nonEmptyPatternMaybeWithNocheckFlagAndMaybeOnlydir = glob( 'pattern' , $maybeNocheckFlag | $maybeOnlydirFlag);

                $stringPatternNoFlags = glob( $string );
                $stringPatternWithoutNocheckFlag1 = glob( $string, GLOB_MARK );
                $stringPatternWithoutNocheckFlag2 = glob( $string , GLOB_NOSORT | GLOB_NOESCAPE);
                $stringPatternWithoutNocheckFlag3 = glob( $string , GLOB_MARK | GLOB_NOSORT  | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ONLYDIR | GLOB_ERR);
                $stringPatternWithNocheckFlag1 = glob( $string  , GLOB_NOCHECK);
                $stringPatternWithNocheckFlag2 = glob( $string , GLOB_NOCHECK | GLOB_MARK);
                $stringPatternWithNocheckFlag3 = glob( $string , GLOB_NOCHECK | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $stringPatternWithNocheckAndOnlydirFlag1 = glob( $string , GLOB_NOCHECK | GLOB_ONLYDIR);
                $stringPatternWithNocheckAndOnlydirFlag2 = glob( $string , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK);
                $stringPatternWithNocheckAndOnlydirFlag3 = glob( $string , GLOB_NOCHECK | GLOB_ONLYDIR | GLOB_MARK | GLOB_NOSORT | GLOB_NOESCAPE | GLOB_BRACE | GLOB_ERR);
                $stringPatternWithNocheckFlagAndMaybeOnlydir = glob( $string , GLOB_NOCHECK | $maybeOnlydirFlag);
                $stringPatternMaybeWithNocheckFlag = glob( $string , $maybeNocheckFlag);
                $stringPatternMaybeWithNocheckFlagAndOnlydir = glob( $string , $maybeNocheckFlag | GLOB_ONLYDIR);
                $stringPatternMaybeWithNocheckFlagAndMaybeOnlydir = glob( $string , $maybeNocheckFlag | $maybeOnlydirFlag);
                PHP,
            'assertions' => [
                '$emptyPatternNoFlags===' => 'array<never, never>|false',
                '$emptyPatternWithoutNocheckFlag1===' => 'array<never, never>|false',
                '$emptyPatternWithoutNocheckFlag2===' => 'array<never, never>|false',
                '$emptyPatternWithoutNocheckFlag3===' => 'array<never, never>|false',
                '$emptyPatternWithNocheckFlag1===' => 'false|list{\'\'}',
                '$emptyPatternWithNocheckFlag2===' => 'false|list{\'\'}',
                '$emptyPatternWithNocheckFlag3===' => 'false|list{\'\'}',
                '$emptyPatternWithNocheckAndOnlydirFlag1===' => 'array<never, never>|false',
                '$emptyPatternWithNocheckAndOnlydirFlag2===' => 'array<never, never>|false',
                '$emptyPatternWithNocheckAndOnlydirFlag3===' => 'array<never, never>|false',
                '$emptyPatternWithNocheckFlagAndMaybeOnlydir===' => 'false|list{0?: \'\'}',
                '$emptyPatternMaybeWithNocheckFlag===' => 'false|list{0?: \'\'}',
                '$emptyPatternMaybeWithNocheckFlagAndOnlydir===' => 'array<never, never>|false',
                '$emptyPatternMaybeWithNocheckFlagAndMaybeOnlydir===' => 'false|list{0?: \'\'}',

                '$nonEmptyPatternNoFlags===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithoutNocheckFlag1===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithoutNocheckFlag2===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithoutNocheckFlag3===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithNocheckFlag1===' => 'false|non-empty-list<non-empty-string>',
                '$nonEmptyPatternWithNocheckFlag2===' => 'false|non-empty-list<non-empty-string>',
                '$nonEmptyPatternWithNocheckFlag3===' => 'false|non-empty-list<non-empty-string>',
                '$nonEmptyPatternWithNocheckAndOnlydirFlag1===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithNocheckAndOnlydirFlag2===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithNocheckAndOnlydirFlag3===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternWithNocheckFlagAndMaybeOnlydir===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternMaybeWithNocheckFlag===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternMaybeWithNocheckFlagAndOnlydir===' => 'false|list<non-empty-string>',
                '$nonEmptyPatternMaybeWithNocheckFlagAndMaybeOnlydir===' => 'false|list<non-empty-string>',

                '$stringPatternNoFlags===' => 'false|list<non-empty-string>',
                '$stringPatternWithoutNocheckFlag1===' => 'false|list<non-empty-string>',
                '$stringPatternWithoutNocheckFlag2===' => 'false|list<non-empty-string>',
                '$stringPatternWithoutNocheckFlag3===' => 'false|list<non-empty-string>',
                '$stringPatternWithNocheckFlag1===' => 'false|list{string, ...<non-empty-string>}',
                '$stringPatternWithNocheckFlag2===' => 'false|list{string, ...<non-empty-string>}',
                '$stringPatternWithNocheckFlag3===' => 'false|list{string, ...<non-empty-string>}',
                '$stringPatternWithNocheckAndOnlydirFlag1===' => 'false|list<non-empty-string>',
                '$stringPatternWithNocheckAndOnlydirFlag2===' => 'false|list<non-empty-string>',
                '$stringPatternWithNocheckAndOnlydirFlag3===' => 'false|list<non-empty-string>',
                '$stringPatternWithNocheckFlagAndMaybeOnlydir===' => 'false|list{0?: string, ...<non-empty-string>}',
                '$stringPatternMaybeWithNocheckFlag===' => 'false|list{0?: string, ...<non-empty-string>}',
                '$stringPatternMaybeWithNocheckFlagAndOnlydir===' => 'false|list<non-empty-string>',
                '$stringPatternMaybeWithNocheckFlagAndMaybeOnlydir===' => 'false|list{0?: string, ...<non-empty-string>}',
            ],
        ];
        yield 'glob return ignores false' => [
            'code' => <<<'PHP'
                <?php
                /**
                 * @param list $list
                 */
                function takesList(array $list): void {}
                takesList(glob( '' ));
                PHP,
        ];
        yield 'realpath() returns a path that is never falsy' => [
            'code' => <<<'PHP'
                <?php
                $path = realpath('.');
                $found = $path ? 'found' : 'missing';
                PHP,
            'assertions' => [
                '$path===' => 'false|non-falsy-string',
            ],
        ];
        yield 'glob accepts GLOB_BRACE' => [
            'code' => <<<'PHP'
                <?php
                $globBrace = glob('abc', GLOB_BRACE);
                PHP,
        ];
        yield "ownerDocument's type is nullable DOMDocument and always null on DOMDocument itself" => [
            'code' => '<?php
                $a = (new DOMDocument())->ownerDocument;
                $b = (new DOMNode())->ownerDocument;
                $c = (new DOMElement("p"))->ownerDocument;
                $d = (new DOMNameSpaceNode())->ownerDocument;
            ',
            'assertions' => [
                '$a===' => 'null',
                '$b===' => 'DOMDocument|null',
                '$c===' => 'DOMDocument|null',
                '$d===' => 'DOMDocument|null',
            ],
        ];
        yield 'saveXML() of a whole document is not empty' => [
            'code' => '<?php
                $doc = new DOMDocument();
                $whole = $doc->saveXML();
                $withoutDeclaration = $doc->saveXML(null, LIBXML_NOXMLDECL);
                $node = $doc->saveXML($doc->createTextNode(""));
            ',
            'assertions' => [
                '$whole===' => 'false|non-empty-string',
                '$withoutDeclaration===' => 'false|string',
                '$node===' => 'false|string',
            ],
        ];
        yield 'ownerDocument of a node without a document is checked before it is used' => [
            'code' => '<?php
                $node = new DOMElement("foo");
                assert($node->ownerDocument instanceof DOMDocument);
                $document = $node->ownerDocument;
            ',
            'assertions' => [
                '$document===' => 'DOMDocument',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'ReflectionEnum of a class that is not an enum' => [
            'code' => '<?php
            class NotAnEnum {}

            /** @param ReflectionEnum<NotAnEnum> $enum */
            function f(ReflectionEnum $enum): void {}',
            'error_message' => 'InvalidTemplateParam',
            'error_levels' => [],
            'php_version' => '8.1',
        ];
        yield 'MultipleIterator is no iterator of the keys and the values of its iterators' => [
            'code' => '<?php
            /** @param Iterator<string, int> $iterator */
            function takesIterator(Iterator $iterator): void {}

            /** @param MultipleIterator<string, int> $multiple */
            function f(MultipleIterator $multiple): void {
                takesIterator($multiple);
            }',
            'error_message' => 'InvalidArgument',
        ];
        yield 'RegexIterator rejects a flag it does not have' => [
            'code' => '<?php
            $regex = new RegexIterator(new ArrayIterator(["a"]), "/a/");
            $regex->setFlags(4);',
            'error_message' => 'InvalidArgument',
        ];
        yield 'strpos with an int haystack is an invalid scalar argument' => [
            'code' => '<?php
                function f(int $haystack): int|false {
                    return strpos($haystack, "a");
                }',
            'error_message' => 'InvalidScalarArgument',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'stripos with a string offset is an invalid scalar argument' => [
            'code' => '<?php
                function f(string $haystack, string $offset): int|false {
                    return stripos($haystack, "a", $offset);
                }',
            'error_message' => 'InvalidScalarArgument',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'json_decode invalid depth' => [
            'code' => '<?php
                json_decode("true", depth: -1);
            ',
            'error_message' => 'InvalidArgument',
        ];
        yield 'json_encode invalid depth' => [
            'code' => '<?php
                json_encode([], depth: 439877348953739);
            ',
            'error_message' => 'InvalidArgument',
        ];
        yield 'str_contains literal haystack' => [
            'code' => '<?php
                str_contains("literal", "");
            ',
            'error_message' => 'InvalidLiteralArgument',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'str_starts_with literal haystack' => [
            'code' => '<?php
                str_starts_with("literal", "");
            ',
            'error_message' => 'InvalidLiteralArgument',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'str_ends_with literal haystack' => [
            'code' => '<?php
                str_ends_with("literal", "");
            ',
            'error_message' => 'InvalidLiteralArgument',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
    }
}
