<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class PureAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'simplePureFunction' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-pure */
                    function filterOdd(int $i) : ?int {
                        if ($i % 2 === 0) {
                            return $i;
                        }

                        return null;
                    }',
            ],
            'purityAnnotationOnClosureVariableAppliesToClosure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    $double = function (int $a): int {
                        return $a * 2;
                    };
                    echo $double(2);',
            ],
            'purityAnnotationOnClosureVariableMergesWithClosureOwnDocblock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    $double =
                        /** @param int $a */
                        function ($a): int {
                            return $a * 2;
                        };
                    echo $double(2);',
            ],
            'propertyMutationIsExternalMutationFree' => [
                'code' => '<?php
                    class A {
                        /** @var list<int> */
                        public array $params = [];

                        /**
                         * @psalm-external-mutation-free
                         */
                        public function addParam(): void
                        {
                            usort($this->params, static function (int $a, int $b): int {
                                return $a <=> $b;
                            });
                        }
                    }',
            ],
            'pureCallReturningNewObjectCanBeWritten' => [
                'code' => '<?php
                    class Counter {
                        public int $n = 0;
                    }

                    /**
                     * @psalm-pure
                     * @psalm-return-fresh
                     */
                    function make(int $n): Counter {
                        $c = new Counter();
                        $c->n = $n;

                        return $c;
                    }

                    /**
                     * @psalm-pure
                     */
                    function viaMake(): int {
                        return make(1)->n = 3;
                    }',
            ],
            'pureFunctionCallingBuiltinFunctions' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-pure */
                    function lower(string $s) : string {
                        return substr(strtolower($s), 0, 10);
                    }',
            ],
            'pureWithStrReplace' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function highlight(string $needle, string $output) : string {
                        $needle = preg_quote($needle, \'#\');
                        $needles = str_replace([\'"\', \' \'], [\'\', \'|\'], $needle);
                        $output = (string) preg_replace("#({$needles})#im", "<mark>$1</mark>", $output);

                        return $output;
                    }',
            ],
            'implicitAnnotations' => [
                'code' => '<?php
                    abstract class Foo {
                        private array $options;
                        private array $defaultOptions;

                        /**
                         * @psalm-mutation-free
                         */
                        function __construct(array $options) {
                            $this->setOptions($options);
                            $this->setDefaultOptions($this->getOptions());
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        function getOptions(): array {
                            return $this->options;
                        }

                        /**
                         * @psalm-external-mutation-free
                         */
                        public final function setOptions(array $options): void {
                            $this->options = $options;
                        }

                        /**
                         * @psalm-external-mutation-free
                         */
                        public final function setDefaultOptions(array $defaultOptions): void {
                            $this->defaultOptions = $defaultOptions;
                        }
                    }',
            ],
            'canCreateObjectWithNoExternalMutationsOk' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    class Counter {
                        private int $count = 0;

                        /** @psalm-mutation-free */
                        public function __construct(int $count) {
                            $this->count = $count;
                        }

                        public function increment() : void {
                            $this->count++;
                        }

                        public function incrementByTwo() : void {
                            $this->count = $this->count + 2;
                        }

                        public function incrementByFive() : void {
                            $this->count += 5;
                        }
                    }

                    /** @psalm-pure */
                    function makesACounter(int $i) : Counter {
                        $c = new Counter($i);
                        $c->increment();
                        $c->incrementByTwo();
                        $c->incrementByFive();
                        return $c;
                    }',
            ],
            'propertiesOfAnObjectWithoutAClassThatTheFunctionCreatesAreFreeToAccess' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function created(): int {
                        $o = new stdClass();
                        $o->n = 1;
                        return (int) $o->n;
                    }

                    /** @psalm-pure */
                    function cast(): int {
                        $o = (object) ["n" => 1];
                        $o->n = 2;
                        return $o->n;
                    }

                    /**
                     * @psalm-pure
                     * @param array<string, int> $a
                     */
                    function castOfAnArray(array $a): bool {
                        $o = (object) $a;
                        return isset($o->n);
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCast'],
                'php_version' => '8.0',
            ],
            'propertiesOfAnObjectCastFromAScalarOrATemplateOfOneAreFreeToAccess' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function fromInt(int $i): int {
                        $o = (object) $i;
                        return $o->scalar;
                    }

                    /** @psalm-pure */
                    function fromStringOrNull(?string $s): bool {
                        $o = (object) $s;
                        return isset($o->scalar);
                    }

                    /**
                     * @template T of int
                     * @param T $t
                     * @psalm-pure
                     */
                    function fromTemplate(int $t): int {
                        $o = (object) $t;
                        return $o->scalar;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'varDocblockOnAssignmentKeepsTheFreshnessOfANewObject' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     * @template T
                     */
                    final class Box {
                        /**
                         * @psalm-mutation-free
                         * @param T $v
                         */
                        public function __construct(private mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }

                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    /** @psalm-pure */
                    function f(int $i): int {
                        /** @var Box<int> */
                        $b = new Box($i);
                        $b->set($i + 1);
                        return $b->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'canCreateImmutableObject' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class A {
                        private string $s;

                        public function __construct(string $s) {
                            $this->s = $s;
                        }

                        public function getShort() : string {
                            return substr($this->s, 0, 5);
                        }
                    }

                    /** @psalm-pure */
                    function makeA(string $s) : A {
                        $a = new A($s);

                        if ($a->getShort() === "bar") {
                            return new A("foo");
                        }

                        return $a;
                    }',
            ],
            'assertIsPureInProductionn' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function toDateTime(?DateTime $dateTime) : DateTime {
                        assert($dateTime instanceof DateTime);
                        return $dateTime;
                    }',
            ],
            'allowArrayMapClosure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param string[] $arr
                     */
                    function foo(array $arr) : array {
                        return \array_map(function(string $s) { return $s;}, $arr);
                    }',
            ],
            'pureBuiltinCall' => [
                'code' => '<?php
                    final class Date
                    {
                        /**
                         * @param non-empty-string $tzString
                         * @psalm-pure
                         */
                        public static function timeZone(string $tzString) : DateTimeZone
                        {
                            return new \DateTimeZone($tzString);
                        }
                    }',
            ],
            'intlGettersOfAnObject' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function calendar(IntlCalendar $calendar, IntlGregorianCalendar $gregorian): array {
                        return [
                            $calendar->getTime(),
                            $calendar->get(IntlCalendar::FIELD_YEAR),
                            $calendar->getTimeZone(),
                            $calendar->before($gregorian),
                            $gregorian->getTime(),
                            $gregorian->isLeapYear(2024),
                        ];
                    }

                    /** @psalm-pure */
                    function timeZone(IntlTimeZone $zone, IntlTimeZone $other): array {
                        return [
                            $zone->getRawOffset(),
                            $zone->getID(),
                            $zone->useDaylightTime(),
                            $zone->getDSTSavings(),
                            $zone->hasSameRules($other),
                            $zone->getDisplayName(false, IntlTimeZone::DISPLAY_LONG, "en"),
                        ];
                    }

                    /** @psalm-pure */
                    function formatters(
                        IntlDateFormatter $date,
                        NumberFormatter $number,
                        Collator $collator
                    ): array {
                        return [
                            $date->getPattern(),
                            $date->getTimeZoneId(),
                            $number->getPattern(),
                            $number->getSymbol(NumberFormatter::CURRENCY_SYMBOL),
                            $collator->getStrength(),
                        ];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intlMutatorsOfANewObject' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function price(float $amount): string|false {
                        $formatter = new NumberFormatter("en", NumberFormatter::CURRENCY);
                        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, 0);
                        $formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, "E");
                        return $formatter->formatCurrency($amount, "EUR");
                    }

                    /** @psalm-pure */
                    function number(string $number): array {
                        $formatter = new NumberFormatter("en", NumberFormatter::DECIMAL);
                        $offset = 0;
                        $value = $formatter->parse($number, NumberFormatter::TYPE_DOUBLE, $offset);
                        return [$value, $offset];
                    }

                    /**
                     * @param list<string> $words
                     * @psalm-pure
                     */
                    function sorted(array $words): array {
                        $collator = new Collator("fr");
                        $collator->setStrength(Collator::PRIMARY);
                        $collator->sort($words);
                        return $words;
                    }

                    /** @psalm-capabilities read-globals */
                    function day(): float|false {
                        $calendar = new IntlGregorianCalendar(2024, 0, 1);
                        $calendar->clear();
                        $calendar->set(2025, 1, 2);
                        $calendar->add(IntlCalendar::FIELD_DATE, 1);
                        $calendar->setTimeZone("UTC");
                        return $calendar->getTime();
                    }

                    /** @psalm-capabilities time */
                    function tomorrow(): float|false {
                        $calendar = new IntlGregorianCalendar("UTC", "en");
                        $calendar->setFirstDayOfWeek(IntlCalendar::DOW_MONDAY);
                        $calendar->roll(IntlCalendar::FIELD_DATE, 1);
                        return $calendar->getTime();
                    }

                    /** @psalm-capabilities time */
                    function formatted(IntlCalendar $calendar, int $timestamp): string|false {
                        $formatter = new IntlDateFormatter("en", timezone: "UTC");
                        $formatter->setCalendar($calendar);
                        $formatter->setPattern("yyyy");
                        return $formatter->format($timestamp);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.1',
            ],
            'intlMutatorsOnlyWriteTheObjectTheyAreGiven' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props */
                    function calendar(IntlCalendar $calendar): void {
                        $calendar->setTime(1.0);
                        $calendar->setTimeZone("UTC");
                        $calendar->setTimeZone(null);
                    }

                    /** @psalm-capabilities write-props|read-globals */
                    function defaultTimeZone(IntlDateFormatter $formatter): void {
                        $formatter->setTimeZone(null);
                    }

                    /** @psalm-capabilities write-props */
                    function formatters(NumberFormatter $number, Collator $collator): array {
                        return [$number->format(1), $collator->compare("a", "b")];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'collatorSortChangesTheTypeOfTheArray' => [
                'code' => '<?php
                    $collator = new Collator("en");
                    $sorted = ["x" => "b", "y" => "a"];
                    $collator->sort($sorted);
                    $ordered = ["b", "a"];
                    $collator->asort($ordered);',
                'assertions' => [
                    '$sorted===' => 'array<array-key, mixed>',
                    '$ordered===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intlFactoriesReadWhatTheirArgumentsLeaveOut' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function calendar(DateTime $date): ?IntlCalendar {
                        return IntlCalendar::fromDateTime($date, "en");
                    }

                    /** @psalm-pure */
                    function text(DateTimeInterface $date): string|false {
                        return IntlDateFormatter::formatObject($date, "yyyy", "en");
                    }

                    /** @psalm-capabilities time */
                    function now(): ?IntlCalendar {
                        return IntlCalendar::createInstance("UTC", "en");
                    }

                    /** @psalm-capabilities time */
                    function formatter(): ?IntlDateFormatter {
                        return IntlDateFormatter::create("en", timezone: "UTC");
                    }

                    /** @psalm-capabilities time */
                    function formatterOfACalendar(IntlCalendar $calendar): IntlDateFormatter {
                        return new IntlDateFormatter("en", calendar: $calendar);
                    }

                    /** @psalm-pure */
                    function number(): ?NumberFormatter {
                        return NumberFormatter::create("en", NumberFormatter::DECIMAL);
                    }

                    /**
                     * @param non-empty-string $locale
                     * @psalm-pure
                     */
                    function collator(string $locale): ?Collator {
                        return Collator::create($locale);
                    }

                    /** @psalm-capabilities read-globals */
                    function defaults(): array {
                        return [locale_get_default(), intltz_create_default()];
                    }

                    /** @psalm-pure */
                    function pureFunctions(DateTime $date): array {
                        return [
                            numfmt_create("en", NumberFormatter::DECIMAL),
                            collator_create("fr"),
                            intlcal_from_date_time($date, "en"),
                            datefmt_format_object($date, "yyyy", "en"),
                            datefmt_format_object($date, locale: "en"),
                        ];
                    }

                    /** @psalm-capabilities time */
                    function functionsReadingTheClock(IntlCalendar $calendar): array {
                        return [
                            datefmt_create("en", 0, 0, "UTC"),
                            datefmt_create("en", calendar: $calendar),
                            intlcal_create_instance("UTC", "en"),
                            intlgregcal_create_instance("UTC", "en"),
                        ];
                    }

                    /** @psalm-capabilities write-props */
                    function setters(IntlDateFormatter $formatter, IntlGregorianCalendar $calendar): void {
                        datefmt_set_timezone($formatter, "UTC");
                        datefmt_set_calendar($formatter, $calendar);
                    }

                    /** @psalm-capabilities time|write-props */
                    function changedAfterItsCreation(): ?IntlCalendar {
                        $calendar = intlcal_create_instance("UTC", "en");
                        if ($calendar) {
                            intlcal_set_time($calendar, 0.0);
                        }
                        return $calendar;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intlStaticMethodsReadingTheirArguments' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function locale(string $locale): array {
                        return [
                            Locale::getRegion($locale),
                            Locale::getPrimaryLanguage($locale),
                            Locale::getScript($locale),
                            Locale::parseLocale($locale),
                            Locale::getDisplayLanguage($locale, "en"),
                            Locale::isRightToLeft($locale),
                        ];
                    }

                    /** @psalm-pure */
                    function timeZone(string $id): array {
                        return [
                            IntlTimeZone::createTimeZone($id),
                            IntlTimeZone::getRegion($id),
                            IntlTimeZone::getCanonicalID($id),
                            IntlTimeZone::getCanonicalID($id, $is_system_id),
                        ];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'intlGettersAreReadAgainAfterAChange' => [
                'code' => '<?php
                    function calendar(IntlCalendar $calendar): void {
                        if ($calendar->getTime() === 0.0) {
                            $calendar->setTime(1.0);
                            if ($calendar->getTime() === 1.0) {
                                echo "set";
                            }
                        }
                    }

                    function procedural(IntlCalendar $calendar): void {
                        if ($calendar->getTime() === 0.0) {
                            intlcal_set_time($calendar, 1.0);
                            if ($calendar->getTime() === 1.0) {
                                echo "set";
                            }
                        }
                        if ($calendar->getTime() === 2.0) {
                            intlcal_field_difference($calendar, 86400000.0, IntlCalendar::FIELD_DATE);
                            if ($calendar->getTime() === 86400000.0) {
                                echo "advanced";
                            }
                        }
                    }

                    function advance(IntlCalendar $calendar): void {
                        $calendar->add(IntlCalendar::FIELD_DATE, 1);
                    }

                    function untilWeekday(IntlCalendar $calendar): void {
                        if ($calendar->isWeekend()) {
                            advance($calendar);
                            if ($calendar->isWeekend()) {
                                advance($calendar);
                            }
                        }
                    }

                    function setPattern(NumberFormatter $formatter): void {
                        $formatter->setPattern("b");
                    }

                    function formatter(NumberFormatter $formatter): void {
                        if ($formatter->getPattern() === "a") {
                            setPattern($formatter);
                            if ($formatter->getPattern() === "b") {
                                echo "set";
                            }
                        }
                    }

                    function errors(IntlTimeZone $zone): void {
                        if ($zone->getErrorCode() !== 0) {
                            return;
                        }
                        echo (string) $zone->getDisplayName(false, 99);
                        if ($zone->getErrorCode() !== 0) {
                            echo "failed";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'gettersAreReadAgainAfterAUserFunctionCallsANativeSetter' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, mixed> $storage */
                    function fill(SplObjectStorage $storage): void {
                        $storage->offsetSet(new stdClass());
                    }

                    /** @param SplObjectStorage<object, mixed> $storage */
                    function nativeStorage(SplObjectStorage $storage): void {
                        if ($storage->count() === 0) {
                            fill($storage);
                            if ($storage->count() === 1) {
                                echo "filled";
                            }
                        }
                    }

                    function reset_time(IntlCalendar $calendar): void {
                        intlcal_set_time($calendar, 1.0);
                    }

                    function viaFunction(IntlCalendar $calendar): void {
                        if ($calendar->getTime() === 0.0) {
                            reset_time($calendar);
                            if ($calendar->getTime() === 1.0) {
                                echo "set";
                            }
                        }
                    }

                    final class Mover {
                        public function __construct(IntlCalendar $calendar) {
                            $calendar->setTime(1.0);
                        }

                        public static function move(IntlCalendar $calendar): void {
                            $calendar->setTime(1.0);
                        }
                    }

                    function viaConstructor(IntlCalendar $calendar): void {
                        if ($calendar->getTime() === 0.0) {
                            $mover = new Mover($calendar);
                            if ($calendar->getTime() === 1.0) {
                                echo $mover::class;
                            }
                        }
                    }

                    function viaStaticMethod(IntlCalendar $calendar): void {
                        if ($calendar->getTime() === 0.0) {
                            Mover::move($calendar);
                            if ($calendar->getTime() === 1.0) {
                                echo "set";
                            }
                        }
                    }

                    function viaClosure(IntlCalendar $calendar): void {
                        $move = function () use ($calendar): void {
                            $calendar->setTime(1.0);
                        };
                        $moveWithFunction = function () use ($calendar): void {
                            intlcal_set_time($calendar, 2.0);
                        };
                        if ($calendar->getTime() === 0.0) {
                            $move();
                            if ($calendar->getTime() === 1.0) {
                                $moveWithFunction();
                                if ($calendar->getTime() === 2.0) {
                                    echo "set";
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'gettersOfEachVariadicArgumentAreReadAgainAfterACall' => [
                'code' => '<?php
                    interface Mover {
                        /** @psalm-impure */
                        public static function move(IntlCalendar ...$calendars): void;
                    }

                    /** @param class-string<Mover> $mover */
                    function second(string $mover, IntlCalendar $a, IntlCalendar $b): void {
                        if ($b->getTime() === 0.0) {
                            $mover::move($a, $b);
                            if ($b->getTime() === 1.0) {
                                echo "moved";
                            }
                        }
                    }

                    /** @param class-string<Mover> $mover */
                    function named(string $mover, IntlCalendar $b): void {
                        if ($b->getTime() === 0.0) {
                            $mover::move(b: $b);
                            if ($b->getTime() === 1.0) {
                                echo "moved";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeSetterKeepsThePropertiesOfUserCode' => [
                'code' => '<?php
                    function reset_date(DateTime $date): void {
                        date_timestamp_set($date, 1);
                    }

                    function set_date(DateTime $date): void {
                        $date->setTimestamp(1);
                    }

                    final class Direct extends DateTime {
                        public string $name;
                        public function __construct() {
                            parent::__construct();
                            $this->name = "a";
                            date_timestamp_set($this, 1);
                        }
                    }

                    final class ViaFunction extends DateTime {
                        public string $name;
                        public function __construct() {
                            parent::__construct();
                            $this->name = "a";
                            reset_date($this);
                        }
                    }

                    final class ViaMethod extends DateTime {
                        public string $name;
                        public ?string $label = null;
                        public function __construct() {
                            parent::__construct();
                            $this->name = "a";
                            set_date($this);
                        }

                        public function change(): void {
                            date_timestamp_set($this, 1);
                        }

                        public function changeViaFunction(): void {
                            set_date($this);
                        }

                        public function changed(): string {
                            if ($this->label === null) {
                                return "";
                            }
                            $this->change();
                            return $this->label;
                        }
                    }

                    function changed(ViaMethod $date): string {
                        if ($date->label === null) {
                            return "";
                        }
                        $date->change();
                        $date->changeViaFunction();
                        return $date->label;
                    }

                    function label(ViaMethod $date): string {
                        if ($date->label === null) {
                            return "";
                        }
                        set_date($date);
                        return $date->label;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'builtinThatMayDoAnythingIsNotKnownToChangeItsArguments' => [
                'code' => '<?php
                    final class Label {
                        public ?string $text = null;

                        /** @psalm-mutation-free */
                        public function getText(): ?string {
                            return $this->text;
                        }
                    }

                    function dump_label(Label $label): void {
                        call_user_func("var_dump", $label);
                    }

                    function text(Label $label): string {
                        if ($label->getText() === null) {
                            return "";
                        }
                        dump_label($label);
                        return $label->getText();
                    }',
                'assertions' => [],
                'ignored_issues' => ['ForbiddenCode'],
                'php_version' => '8.1',
            ],
            'intlStubsKeepTheReturnTypesOfTheCallMap' => [
                'code' => '<?php
                    $calendar = new IntlGregorianCalendar(2024, 0, 1);
                    $calendar->set(IntlCalendar::FIELD_YEAR, 2025);
                    $time = $calendar->getTime();
                    $zone = IntlTimeZone::createTimeZone("Europe/Paris");
                    $id = IntlTimeZone::getCanonicalID("Europe/Paris", $is_system_id);',
                'assertions' => [
                    '$time===' => 'false|float',
                    '$zone===' => 'IntlTimeZone|null',
                    '$id===' => 'false|string',
                    '$is_system_id===' => 'bool',
                ],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.1',
            ],
            'sortFunctionPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     *
                     * @param int[] $ar
                     */
                    function foo(array $ar): int
                    {
                        usort($ar, static function (int $a, int $b): int {
                            return $a <=> $b;
                        });

                        return $ar[0] ?? 0;
                    }',
            ],
            'exitFunctionWithNoArgumentIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        exit;
                    }
                ',
            ],
            'exitFunctionWithIntegerArgumentIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        exit(0);
                    }
                ',
            ],
            'dieFunctionWithNoArgumentIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        die;
                    }
                ',
            ],
            'dieFunctionWithIntegerArgumentIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        die(0);
                    }
                ',
            ],
            'allowPureToString' => [
                'code' => '<?php
                    class A {
                        /** @psalm-pure */
                        public function __toString() {
                            return "bar";
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function foo(string $s, A $a) : string {
                        if ($a == $s) {}
                        return $s;
                    }',
            ],
            'exceptionGetMessage' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getMessage(Throwable $e): string {
                        return $e->getMessage();
                    }

                    echo getMessage(new Exception("test"));',
            ],
            'exceptionGetCode' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     *
                     * @return int|string https://www.php.net/manual/en/throwable.getcode.php
                     */
                    function getCode(Throwable $e) {
                        return $e->getCode();
                    }

                    echo getCode(new Exception("test"));',
            ],
            'exceptionGetFile' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getFile(Throwable $e): string {
                        return $e->getFile();
                    }

                    echo getFile(new Exception("test"));',
            ],
            'exceptionGetLine' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getLine(Throwable $e): int {
                        return $e->getLine();
                    }

                    echo getLine(new Exception("test"));',
            ],
            'exceptionGetTrace' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getTrace(Throwable $e): array {
                        return $e->getTrace();
                    }

                    echo count(getTrace(new Exception("test")));',
            ],
            'exceptionGetTraceAlwaysHasTheFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     *
                     * @return list<string>
                     */
                    function getFunctions(Throwable $e): array {
                        $functions = [];
                        foreach ($e->getTrace() as $frame) {
                            $functions[] = $frame["function"];
                        }
                        foreach ((new Exception("test"))->getTrace() as $frame) {
                            $functions[] = $frame["function"];
                        }
                        foreach ((new Error("test"))->getTrace() as $frame) {
                            $functions[] = $frame["function"];
                        }

                        return $functions;
                    }',
            ],
            'exceptionGetPrevious' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getPrevious(Throwable $e): ?Throwable {
                        return $e->getPrevious();
                    }

                    echo gettype(getPrevious(new Exception("test")));',
            ],
            'exceptionGetTraceAsString' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function getTraceAsString(Throwable $e): string {
                        return $e->getTraceAsString();
                    }

                    echo getTraceAsString(new Exception("test"));',
            ],
            'callingMethodInThrowStillPure' => [
                'code' => '<?php
                    final class MyException extends \Exception {
                        /** @psalm-pure */
                        public static function hello(): self
                        {
                            return new self();
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function sumExpectedToNotBlowPowerFuse(int $first, int $second): int {
                        $sum = $first + $second;
                        if ($sum > 9000) {
                            throw MyException::hello();
                        }
                        if ($sum > 900) {
                            throw new MyException();
                        }
                        return $sum;
                    }',
            ],
            'countMethodCanBePure' => [
                'code' => '<?php
                    class A implements Countable {
                        private array $items = [];

                        /** @psalm-mutation-free */
                        public function __construct(array $items) {
                            $this->items = $items;
                        }

                        /** @psalm-mutation-free */
                        public function count(): int {
                            return count($this->items);
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function thePurest(A $countable): int {
                        return count($countable);
                    }',
            ],
            'countMethodInheritedCanBePure' => [
                'code' => '<?php
                    class A implements Countable {
                        /** @psalm-pure */
                        public function count(): int {
                            return 2;
                        }
                    }

                    final class B extends A {}

                    interface Marker {}

                    /**
                     * @template T of A
                     * @param T $template
                     * @param Marker&A $intersection
                     * @psalm-pure
                     */
                    function thePurest(B $inherited, A $template, Marker $intersection, stdClass|array $other): int {
                        return count($inherited) + count($template) + count($intersection)
                            + (is_array($other) ? count($other) : 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'existenceOfAClassLikeWithoutAutoloadingIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function isLoaded(string $name): bool {
                        return class_exists($name, false)
                            || interface_exists($name, false)
                            || trait_exists($name, false)
                            || enum_exists($name, false);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callbackAfterSeveralArraysCanBePure' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     * @psalm-pure
                     */
                    function diff(array $a, array $b): array {
                        return [
                            array_udiff($a, $b, fn(string $x, string $y): int => $x <=> $y),
                            array_udiff($a, $b, $a, $b, $a, "strcmp"),
                            array_uintersect($a, $b, ["a", "b"], "strcmp"),
                        ];
                    }',
            ],
            'mutationFreeAssertion' => [
                'code' => '<?php
                    class A {
                        private ?A $other = null;

                        /**
                         * @psalm-external-mutation-free
                         */
                        public function setVar(A $other): void {
                            $this->other = $other;
                        }

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->other
                         */
                        public function checkNotNullNested(): bool {
                            if ($this->other === null) {
                                throw new RuntimeException("oops");
                            }

                            return !!$this->other->other;
                        }

                        /** @psalm-mutation-free */
                        public function foo() : void {}

                        /** @psalm-mutation-free */
                        public function doSomething(): void {
                            $this->checkNotNullNested();
                            $this->other->foo();
                        }
                    }',
            ],
            'allowPropertyAccessOnImmutableClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-immutable */
                    class A {
                        public int $a;

                        public function __construct(int $a) {
                            $this->a = $a;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(A $a) : bool {
                        if ($a->a % 2 === 0) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'allowPureInConstrucctorThis' => [
                'code' => '<?php
                    class Port {
                       private int $portNumber;

                       /** @psalm-mutation-free */
                       public function __construct(int $portNumber) {
                          if (!$this->isValidPort($portNumber)) {
                             throw new Exception();
                          }

                          $this->portNumber = $portNumber;
                       }

                       /**
                        * @psalm-pure
                        */
                       private function isValidPort(int $portNumber): bool {
                          return $portNumber >= 1 && $portNumber <= 1000;
                       }
                    }',
            ],
            'pureThroughCallStatic' => [
                'code' => '<?php

                    /**
                     * @method static self FOO()
                     * @method static static BAR()
                     * @method static static BAZ()
                     *
                     * @psalm-immutable
                     */
                    class MyEnum
                    {
                        const FOO = "foo";
                        const BAR = "bar";
                        const BAZ = "baz";

                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $params): static
                        {
                            throw new BadMethodCallException("not implemented");
                        }
                    }

                    /** @psalm-pure */
                    function gimmeFoo(): MyEnum
                    {
                        return MyEnum::FOO();
                    }',
            ],
            'pureThroughCallStaticInTrait' => [
                'code' => '<?php
                    /**
                     * @method static static foo()
                     */
                    trait TestTrait {
                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $params): static
                        {
                            throw new BadMethodCallException("not implemented");
                        }
                    }

                    class Test {
                        use TestTrait;
                    }

                    /** @psalm-pure */
                    function gimmeFoo(): Test
                    {
                        return Test::foo();
                    }',
            ],
            'magicStaticMethodThatRefinesAPureMethodDoesNotRunCallStatic' => [
                'code' => '<?php
                    class Base {
                        /** @psalm-pure */
                        public static function name(): string { return "a"; }

                        public static function __callStatic(string $name, array $params)
                        {
                            echo $name;
                            return null;
                        }
                    }

                    /** @method static non-empty-string name() */
                    class Child extends Base {}

                    /** @psalm-pure */
                    function getName(): string
                    {
                        return Child::name();
                    }',
            ],
            'magicStaticMethodCostsWhatTheMethodItRefinesDoesWithTheArguments' => [
                'code' => '<?php
                    class Base {
                        /** @psalm-capabilities ($value is scalar|null ? pure : io) */
                        public static function show(mixed $value): string {
                            if (is_array($value)) { echo "array"; }
                            return "a";
                        }

                        /** @psalm-capabilities write-refs */
                        public static function set(int &$value): string { $value = 1; return "a"; }
                    }

                    /**
                     * @method static non-empty-string show(mixed $value)
                     * @method static non-empty-string set(int &$value)
                     */
                    final class Child extends Base {}

                    /** @psalm-pure */
                    function show(): string { return Child::show(1); }

                    /** @psalm-pure */
                    function set(): string { $value = 0; return Child::set($value); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureThroughCallStaticInNestedTrait' => [
                'code' => '<?php
                    /**
                     * @method static static foo()
                     */
                    trait InnerTestTrait {
                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $params): static
                        {
                            throw new BadMethodCallException("not implemented");
                        }
                    }

                    trait TestTrait {
                        use InnerTestTrait;
                    }

                    class Test {
                        use TestTrait;
                    }

                    /** @psalm-pure */
                    function gimmeFoo(): Test
                    {
                        return Test::foo();
                    }',
            ],
            'voidFunctionThatReturnsNeverIsNotImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(int $a): void {
                        die;
                    }
                ',
            ],
            'voidFunctionThatThrowsIsNotImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(int $a): void {
                        throw new \Exception("error");
                    }
                ',
            ],
            'pureThroughAliasedCallStaticInTrait' => [
                'code' => '<?php
                    /**
                     * @method static static foo()
                     */
                    trait TestTrait {
                        /** @psalm-pure */
                        public static function toBeCallStatic(string $name, array $params): static
                        {
                            throw new BadMethodCallException("not implemented");
                        }
                    }

                    class Test {
                        use TestTrait {
                            TestTrait::toBeCallStatic as __callStatic;
                        }
                    }

                    /** @psalm-pure */
                    function gimmeFoo(): Test
                    {
                        return Test::foo();
                    }',
            ],
            'unsetIsMutationFree' => [
                'code' => '<?php
                    class A {
                        public string $key;

                        /** @psalm-mutation-free */
                        public function __construct(string $key) {
                            $this->key = $key;
                        }

                        /** @psalm-mutation-free */
                        public function unsetSomething(array $v) : array {
                            unset($v[$this->key]);
                            return $v;
                        }
                    }',
            ],
            'dontCrashWhileCheckingPurityOnCallStaticInATrait' => [
                'code' => '<?php
                    /**
                     * @method static static tt()
                     */
                    trait Date {
                        public static function __callStatic(string $_method, array $_parameters){
                            echo "called";
                        }
                    }

                    class Date2{
                        use Date;
                    }

                    Date2::tt();
                    ',
            ],
            'noSuggestionBelowTheLowerBoundOfAPurityTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-purity-template write-this-props <= P
                     */
                    final class Wrapper {
                        /**
                         * @param Iterator[P]<int, T> $source
                         * @psalm-capabilities read-props
                         */
                        public function __construct(private Iterator $source) {}

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function valid(): bool {
                            return $this->source->valid();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'impurePropertyAssignment' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public int $a = 5;
                    }

                    /** @psalm-pure */
                    function filterOdd(int $i, A $a) : ?int {
                        $a->a = $i;

                        if ($i % 2 === 0 || $a->a === 2) {
                            return $i;
                        }

                        return null;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'magicStaticMethodThatRefinesAMethodRunningAnImpureClosure' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @param Closure[_](): int $f
                         * @psalm-pure
                         */
                        public static function run(Closure $f): int { return $f(); }
                    }

                    /** @method static positive-int run(Closure $f) */
                    final class Child extends Base {}

                    /** @psalm-pure */
                    function run(): int
                    {
                        return Child::run(function (): int { echo "a"; return 1; });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'magicStaticMethodThatRefinesAnImpureMethod' => [
                'code' => '<?php
                    class Base {
                        public static function name(): string { echo "called"; return "a"; }
                    }

                    /** @method static non-empty-string name() */
                    class Child extends Base {}

                    /** @psalm-pure */
                    function getName(): string
                    {
                        return Child::name();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'conflictingParamTagsBetweenClosureVariableAndClosureAreReported' => [
                'code' => '<?php
                    /** @param string $a */
                    $f =
                        /** @param int $a */
                        function ($a): void {};
                    $f(1);',
                'error_message' => 'InvalidDocblock',
            ],
            'impureMethodCall' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public int $a = 5;

                        public function foo() : void {
                            $this->a++;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(int $i, A $a) : ?int {
                        $a->foo();

                        if ($i % 2 === 0 || $a->a === 2) {
                            return $i;
                        }

                        return null;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureFunctionCall' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-capabilities read-globals|write-globals */
                    function impure() : ?string {
                        /** @var int */
                        static $i = 0;

                        ++$i;

                        return $i % 2 ? "hello" : null;
                    }

                    /** @psalm-pure */
                    function filterOdd(array $a) : void {
                        impure();
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'impureConstructorCall' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public int $a = 5;
                    }

                    class B {
                        public function __construct(A $a) {
                            $a->a++;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(int $i, A $a) : ?int {
                        $b = new B($a);

                        if ($i % 2 === 0 || $a->a === 2) {
                            return $i;
                        }

                        return null;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'canCreateObjectWithNoExternalMutationsFail' => [
                'code' => '<?php
                    class Counter {
                        private int $count = 0;

                        /** @psalm-mutation-free */
                        public function __construct(int $count) {
                            $this->count = $count;
                        }

                        public function increment() : void {
                            $this->count += rand(0, 5);
                        }
                    }

                    /** @psalm-pure */
                    function makesACounter(int $i) : Counter {
                        $c = new Counter($i);
                        $c->increment();
                        return $c;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'varDocblockOnAssignmentFromParameterDoesNotMakeItFresh' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     * @template T
                     */
                    final class Box {
                        /**
                         * @psalm-mutation-free
                         * @param T $v
                         */
                        public function __construct(private mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }

                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param Box<int> $b
                     */
                    function f(Box $b, int $i): int {
                        /** @var Box<int> */
                        $c = $b;
                        $c->set($i);
                        return $c->get();
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'varDocblockOnAssignmentFromPropertyDoesNotMakeItFresh' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     * @template T
                     */
                    final class Box {
                        /**
                         * @psalm-mutation-free
                         * @param T $v
                         */
                        public function __construct(private mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }

                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    final class Holder {
                        /** @param Box<int> $box */
                        public function __construct(public Box $box) {}
                    }

                    /** @psalm-mutation-free */
                    function f(Holder $h, int $i): int {
                        /** @var Box<int> */
                        $c = $h->box;
                        $c->set($i);
                        return $c->get();
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'useOfStaticMakesFunctionImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function addCumulative(int $left) : int {
                        /** @var int */
                        static $i = 0;
                        $i += $left;
                        return $left;
                    }',
                'error_message' => 'ImpureStaticVariable',
            ],
            'useOfGlobalMakesFunctionImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function addCumulative(int $left) : int {
                        /** @var int */
                        global $i;
                        $i ??= 0;
                        $i += $left;
                        return $left;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'useOfGlobalsMakesFunctionImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function addCumulativeGlobals(int $left) : int {
                        $GLOBALS["i"] ??= 0;
                        $GLOBALS["i"] += $left;
                        return $left;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'useOfSuperGlobalsMakesFunctionImpureReadOnly' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function getFromSuperglobal() : int {
                        return (int) $_GET["v"];
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'useOfSuperGlobalsMakesFunctionImpureWriteOnly' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function writeToSuperGlobal(int $v) : void {
                        $_GET["v"] = $v;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'preventImpureArrayMapClosure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param string[] $arr
                     */
                    function foo(array $arr) : array {
                        return \array_map(function(string $s) { return $s . rand(0, 1);}, $arr);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'sortFunctionImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     *
                     * @param int[] $ar
                     */
                    function foo(array $ar): int
                    {
                        usort($ar, static function (int $a, int $b): int {
                            session_start();
                            return $a <=> $b;
                        });

                        return $ar[0] ?? 0;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'printFunctionIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        print("x");
                    }
                ',
                'error_message' => 'ImpureFunctionCall',
            ],
            'evalIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(string $code): int {
                        eval($code);
                        return 1;
                    }
                ',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:25 - The context is pure but eval requires impure',
            ],
            'evalIsImpureInAMutationFreeFunction' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function foo(): int {
                        eval(\'echo 1;\');
                        return 1;
                    }
                ',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:25 - The context is read-props but eval requires impure',
            ],
            'voidFunctionIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(int $a): void {
                    }
                ',
                'error_message' => 'ImpureFunctionCall',
            ],
            'exitFunctionWithNonIntegerArgumentIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        exit("x");
                    }
                ',
                'error_message' => 'ImpureFunctionCall',
            ],
            'dieFunctionWithNonIntegerArgumentIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function foo(): void {
                        die("x");
                    }
                ',
                'error_message' => 'ImpureFunctionCall',
            ],
            'impureByRef' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function foo(string &$a): string {
                        $a = "B";
                        return $a;
                    }',
                'error_message' => 'ImpureByReferenceAssignment',
            ],
            'staticPropertyFetch' => [
                'code' => '<?php
                    final class Number1 {
                        public static ?string $zero = null;

                        /**
                         * @psalm-pure
                         */
                        public static function zero(): ?string {
                            return self::$zero;
                        }
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'staticPropertyAssignment' => [
                'code' => '<?php
                    final class Number1 {
                        /** @var string|null */
                        private static $zero;

                        /**
                         * @psalm-pure
                         */
                        public static function zero(): string {
                            self::$zero = "Zero";
                            return "hello";
                        }
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'preventImpureToStringViaComparison' => [
                'code' => '<?php
                    class A {
                        public function __toString() {
                            echo "hi";
                            return "bar";
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function foo(string $s, A $a) : string {
                        if ($a == $s) {}
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'preventImpureToStringViaConcatenation' => [
                'code' => '<?php
                    class A {
                        public function __toString() {
                            echo "hi";
                            return "bar";
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function foo(string $s, A $a) : string {
                        return $a . $s;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'countCanBeImpure' => [
                'code' => '<?php
                    class A implements Countable {
                        public function count(): int {
                            echo "oops";
                            return 2;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function thePurest(A $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'countMethodInheritedCanBeImpure' => [
                'code' => '<?php
                    class A implements Countable {
                        public function count(): int {
                            echo "oops";
                            return 2;
                        }
                    }

                    final class B extends A {}

                    /**
                     * @psalm-pure
                     */
                    function thePurest(B $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'countMethodOfAnInterfaceExtendingCountableCanBeImpure' => [
                'code' => '<?php
                    interface Items extends Countable {}

                    /**
                     * @psalm-pure
                     */
                    function thePurest(Items $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'countMethodOfATemplateCanBeImpure' => [
                'code' => '<?php
                    class A implements Countable {
                        public function count(): int {
                            echo "oops";
                            return 2;
                        }
                    }

                    /**
                     * @template T of A
                     * @param T $countable
                     * @psalm-pure
                     */
                    function thePurest(A $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'countMethodOfAnIntersectionCanBeImpure' => [
                'code' => '<?php
                    interface Marker {}

                    class A implements Countable {
                        public function count(): int {
                            echo "oops";
                            return 2;
                        }
                    }

                    /**
                     * @param Marker&A $countable
                     * @psalm-pure
                     */
                    function thePurest(Marker $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'countMethodOfAnObjectIntersectedWithATemplateCanBeImpure' => [
                'code' => '<?php
                    interface Marker {}

                    class A implements Countable {
                        public function count(): int {
                            echo "oops";
                            return 2;
                        }
                    }

                    /**
                     * @template T of A
                     * @param Marker&T $countable
                     * @psalm-pure
                     */
                    function thePurest(Marker $countable): int {
                        return count($countable);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'callbackAfterTwoArraysCanBeImpure' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     * @psalm-pure
                     */
                    function diff(array $a, array $b): array {
                        return array_udiff($a, $b, function (string $x, string $y): int {
                            echo "oops";
                            return $x <=> $y;
                        });
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'callbackAfterFiveArraysCanBeImpure' => [
                'code' => '<?php
                    /**
                     * @param list<string> $a
                     * @param list<string> $b
                     * @psalm-pure
                     */
                    function diff(array $a, array $b): array {
                        return array_uintersect($a, $b, $a, $b, $a, function (string $x, string $y): int {
                            echo "oops";
                            return $x <=> $y;
                        });
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'existenceOfAClassRunsTheAutoloader' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function exists(string $name): bool {
                        return class_exists($name);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'existenceOfAnInterfaceRunsTheAutoloader' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function exists(string $name): bool {
                        return interface_exists($name);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'existenceOfATraitRunsTheAutoloader' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function exists(string $name): bool {
                        return trait_exists($name, true);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'propertyFetchIsNotPure' => [
                'code' => '<?php
                    class A {
                        public string $foo = "hello";

                        /** @psalm-pure */
                        public static function getFoo(A $a) : string {
                            return $a->foo;
                        }
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'fetchOfAPropertyOfAStdClassIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function dynamic(stdClass $o): string {
                        return (string) $o->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'fetchOfAPropertyOfAnObjectIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function untyped(object $o): string {
                        return (string) $o->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'fetchOfAPropertyOfAnObjectShapeIsNotPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param object{n: int} $o
                     */
                    function shape(object $o): int {
                        return $o->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'fetchOfAPropertyOfMixedIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function f(mixed $o): string {
                        /** @psalm-suppress MixedPropertyFetch */
                        return (string) $o->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOfAPropertyOfAStdClassIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function f(stdClass $o): bool {
                        return isset($o->n);
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'unsetOfAPropertyOfAStdClassIsNotPure' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function f(stdClass $o): stdClass {
                        unset($o->n);
                        return $o;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'fetchOfAPropertyOfAnObjectCastToAnObjectIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function f(stdClass|array $p): mixed {
                        $o = (object) $p;
                        return $o->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'fetchOfAPropertyOfAnObjectCastFromATemplateThatMayBeAnObjectIsNotPure' => [
                'code' => '<?php
                    /**
                     * @template T of int|stdClass
                     * @param T $t
                     * @psalm-pure
                     */
                    function f(int|stdClass $t): mixed {
                        $o = (object) $t;
                        return $o->scalar;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'fetchOfAPropertyTagOfAnArrayObjectIsNotPure' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Bag extends ArrayObject {}

                    /** @psalm-pure */
                    function f(Bag $bag): string {
                        return $bag->name;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'issetOfAPropertyTagOfAnArrayObjectIsNotPure' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Bag extends ArrayObject {}

                    /** @psalm-pure */
                    function f(Bag $bag): bool {
                        return isset($bag->name);
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'writeOfAPropertyTagOfAnArrayObjectIsNotPure' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Bag extends ArrayObject {}

                    /** @psalm-pure */
                    function f(Bag $bag): void {
                        $bag->name = "a";
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'fetchOfAPropertyTagWithAllowDynamicPropertiesIsNotPure' => [
                'code' => '<?php
                    /** @property string $name */
                    #[AllowDynamicProperties]
                    final class Bag {}

                    /** @psalm-pure */
                    function f(Bag $bag): string {
                        return $bag->name;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'fetchOfADynamicPropertyIsNotPure' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Bag {}

                    /** @psalm-pure */
                    function f(Bag $bag): string {
                        return (string) $bag->name;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'unsetOfADynamicPropertyIsNotPure' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Bag {}

                    /** @psalm-pure */
                    function f(Bag $bag): int {
                        unset($bag->name);

                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'propertySetIsNotMutationFree' => [
                'code' => '<?php
                    class A {
                        public array $params = [];
                        public array $param_lookup = [];

                        /**
                         * @internal
                         * @psalm-mutation-free
                         */
                        public function addParam(int $param, ?bool $lookup_value = null): void
                        {
                            $this->params[] = $param;
                            $this->param_lookup[$param->name] = $lookup_value ?? true;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'propertyUnsetIsNotMutationFree' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, string> */
                        public array $foo = [];

                        /** @psalm-mutation-free */
                        public function unsetSomething(string $key) : void {
                            unset($this->foo[$key]);
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'propertyUnsetOnOtherIsNotExternalMutationFree' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, string> */
                        public array $foo = [];

                        /** @psalm-external-mutation-free */
                        public static function unsetSomething(A $a, string $key) : void {
                            unset($a->foo[$key]);
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'propertyWriteIsNotMutationFree' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, string> */
                        public array $foo = [];

                        /** @psalm-mutation-free */
                        public function writeSomething(string $key, string $value) : void {
                            $this->foo[$key] = $value;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'propertyWriteIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    class A {
                        /** @var array<string, string> */
                        public array $foo = [];
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'preventPropertyAccessOnMutableClass' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public int $a;

                        /** @psalm-mutation-free */
                        public function __construct(int $a) {
                            $this->a = $a;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(A $a) : bool {
                        if ($a->a % 2 === 0) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'preventIssetOnMutableClassKnownProperty' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public ?int $a;

                        /** @psalm-mutation-free */
                        public function __construct(?int $a) {
                            $this->a = $a;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(A $a) : bool {
                        if (isset($a->a)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'preventIssetOnMutableClassUnknownProperty' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public ?int $a;

                        /** @psalm-mutation-free */
                        public function __construct(?int $a) {
                            $this->a = $a;
                        }
                    }

                    /** @psalm-pure */
                    function filterOdd(A $a) : bool {
                        if (isset($a->b)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'pureClassCannotContainLowerPurityMethods' => [
                'code' => '<?php
                    /** @psalm-pure */
                    class A {
                        /** @psalm-impure */
                        public static function test(int $a): void {
                            echo "test";
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'pureClassCannotContainLowerPurityAbstractMethods' => [
                'code' => '<?php
                    /** @psalm-pure */
                    abstract class A {
                        /** @psalm-impure */
                        abstract public static function test(int $a): void;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'impureThis' => [
                'code' => '<?php
                    class A {
                        public int $a = 5;

                        /**
                         * @psalm-pure
                         */
                        public function foo() : self {
                            return $this;
                        }
                    }',
                'error_message' => 'ImpureVariable',
            ],
            'impureGlobal' => [
                'code' => '<?php
                    /**
                     * @global string $bar
                     *
                     * @psalm-pure
                     */
                    function foo() : string {
                        global $bar;
                        return $bar;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'impureGlobal2' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function foo() : string {
                        global $bar;
                        if (is_string($bar)) {
                            return $bar;
                        }

                        return "";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'impureSuperglobal' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function foo() : string {
                        return $_SERVER["foo"] ?? "";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'impureSuperglobal2' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     */
                    function foo() : string {
                        if (isset($_SERVER["foo"])) {
                            return $_SERVER["foo"];
                        };

                        return "";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'iterableIsNotPure' => [
                'code' => '<?php
                    namespace Test;

                    /**
                     * @param iterable<string> $pieces
                     *
                     * @psalm-pure
                     */
                    function foo(iterable $pieces): string
                    {
                        foreach ($pieces as $piece) {
                            return $piece;
                        }

                        return "jello";
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureThroughCallStatic' => [
                'code' => '<?php
                    /**
                     * @method static void test()
                     */
                    final class Impure
                    {
                        public static function __callStatic(string $name, array $arguments)
                        {
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function testImpure(): void
                    {
                        Impure::test();
                    }
                    ',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureCallableInImmutableContext' => [
                'code' => '<?php

                    /**
                     * @psalm-immutable
                     */
                    class Either
                    {
                        /**
                         * @psalm-param callable $_
                         */
                        public function fold($_): void
                        {
                            $_();
                        }
                    }

                    class Whatever
                    {
                        public function __construct()
                        {
                            $either = new Either();
                            $either->fold(
                                function (): void {}
                            );
                        }
                    }

                    new Whatever();
                    ',
                'error_message' => 'ImpureFunctionCall',
            ],
        ];
    }
}
