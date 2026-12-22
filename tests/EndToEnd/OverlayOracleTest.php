<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function sort;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;

use const JSON_THROW_ON_ERROR;

/**
 * `psalm --overlay` reports what two real runs differ in
 *
 * @psalm-import-type OracleResult from OverlayOracle
 */
final class OverlayOracleTest extends TestCase
{
    use PsalmRunnerTrait;

    /** The projects that are not fixtures: the files their autoloader loads, and the contents of the files */
    private const PROJECTS = [
        // constants the process has from the files Composer loads
        'boot' => [
            [
                'vendor/acme/lib/boot.php',
                'src/boot.php',
                'src/functions.php',
                'src/units.php',
                'src/mode.php',
                'src/speed.php',
                'src/first.php',
                'src/second.php',
                'src/half.php',
                'src/size.php',
                'src/helpers.php',
                'src/imports.php',
                'src/defaults.php',
                'src/limits.php',
                'src/asked.php',
                'src/asks.php',
                'src/whole.php',
                'src/parts.php',
                'src/renames.php',
                'src/quarter.php',
                'src/inline.php',
            ],
            [
                'vendor/acme/lib/boot.php' => <<<'PHP'
                    <?php
                    function acmeSize(): int { return 7; }
                    if (!function_exists('negate')) { define('ACME_SIZE', acmeSize()); }
                    PHP,
                'src/boot.php' => <<<'PHP'
                    <?php
                    define('ROOT', dirname(__DIR__));
                    const LETTER = \App\Letters::ALL[0];
                    PHP,
                'src/functions.php' => <<<'PHP'
                    <?php
                    const NUMBER = 1; // NUMBER is used in a body only
                    define('ACCESS', '1');
                    function negate(int $i): int { return $i; }
                    function twice(int $i): int { return (static fn(int $j): int => $j * 2)($i); }
                    function number(): int { return NUMBER; }
                    if (!class_exists('App\Glyphs')) {
                        class_alias(\App\Letters::class, 'App\Glyphs');
                    }
                    PHP,
                'src/units.php' => '<?php const MINUTE = 60; const PER_MINUTE = 120 / MINUTE;',
                'src/mode.php' => <<<'PHP'
                    <?php
                    if (getenv('PSALM_TEST_MODE') === 'dev') { define('MODE', 1); } else { define('MODE', 2); }
                    PHP,
                'src/speed.php' => <<<'PHP'
                    <?php
                    function early(): void { define('SPEED', 1); }
                    function late(): void { define('SPEED', 4); }
                    early();
                    PHP,
                'src/first.php' => <<<'PHP'
                    <?php
                    if (getenv('PSALM_TEST_MODE') === 'dev') { return; }
                    define('SHARED', 1);
                    PHP,
                'src/second.php' => "<?php defined('SHARED') || define('SHARED', 2);",
                'src/half.php' => '<?php function half(): int { return 30; }',
                'src/size.php' => "<?php define('SIZE', (int) half());",
                'src/helpers.php' => <<<'PHP'
                    <?php
                    namespace App\Shorten;
                    if (!defined('SEPARATOR')) { define('SEPARATOR', DIRECTORY_SEPARATOR); }
                    const UNLIMITED = PHP_INT_MAX;
                    define('SHORTEN', UNLIMITED);
                    if (!function_exists('App\Shorten\shorten')) {
                        function shorten(string $s): string { return trim($s); }
                    }
                    final class Shortener { public static function run(): string { return shorten(' a'); } }
                    function unlimited(): string { return (string) UNLIMITED; }
                    function separator(): string { return SEPARATOR; }
                    PHP,
                'src/imports.php' => <<<'PHP'
                    <?php
                    namespace App;
                    use function App\Shorten\shorten;
                    function import(): string { return shorten(' b'); }
                    PHP,
                'src/defaults.php' => <<<'PHP'
                    <?php
                    /** @return ($i is 60 ? int : string) */
                    function limited(int $i = LIMIT): int|string { return $i === 60 ? 1 : 'more'; }
                    /** @return ($s is 'px' ? int : string) */
                    function inUnit(string $s = UNIT): int|string { return $s === 'px' ? 1 : 'more'; }
                    PHP,
                'src/limits.php' => "<?php const LIMIT = 60; const UNIT = 'px';",
                'src/asked.php' => '<?php function asked(): int { return 1; }',
                'src/asks.php' => <<<'PHP'
                    <?php
                    if (function_exists('asked')) { define('ANSWER', 1); } else { define('ANSWER', 2); }
                    PHP,
                'src/whole.php' => '<?php function whole(): int { return 60; }',
                'src/renames.php' => <<<'PHP'
                    <?php
                    use function parts as entire;
                    define('ALL_OF_IT', entire());
                    PHP,
                'src/parts.php' => '<?php function parts(): int { return whole(); }',
                'src/inline.php' => <<<'PHP'
                    <?php
                    define('OF_CLOSURE', (static fn(): int => 3)());
                    define('OF_CLASS', (new class { public function get(): int { return quarter(); } })->get());
                    PHP,
                'src/quarter.php' => '<?php function quarter(): int { return 15; }',
                'src/Letters.php' => "<?php namespace App; final class Letters { public const ALL = 'abc'; }",
                'src/Base.php' => '<?php namespace App; const BASE = 1;',
                'src/Reader.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class Reader
                    {
                        public const COPY_OF_BASE = \App\BASE;
                        public function paths(): string { return \ROOT . \LETTER; }
                        /** @return 1 */
                        public function number(): int { return \NUMBER; }
                        /** @return int-mask<\NUMBER, 4> */
                        public function mask(): int { return 5; }
                        /** @return 1 */
                        public function base(): int { return self::COPY_OF_BASE; }
                        public function size(): int { return \ACME_SIZE; }
                        public function limit(): int { return \limited(); }
                        public function unit(): int { return \inUnit(); }
                    }
                    PHP,
                'src/Access.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class Access
                    {
                        /** @param int-mask<\ACCESS, 4> $mode */
                        public function set(int $mode): int { return $mode; }
                        public function grant(): int { return $this->set(4); }
                    }
                    PHP,
            ],
        ],
        'level' => [
            ['src/functions.php', 'src/define.php'],
            [
                'src/functions.php' => '<?php function level(): int { return 1; }',
                'src/define.php' => <<<'PHP'
                    <?php
                    function defineLevel(int $level): void { define('LEVEL', $level); }
                    defineLevel(level() + (require __DIR__ . '/more.php')['more']);
                    PHP,
                'src/more.php' => "<?php return ['more' => 1];",
                'src/Reader.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class Reader { public function level(): int { return \LEVEL; } }
                    PHP,
            ],
        ],
        'classes' => [
            [],
            [
                'src/Original.php' => <<<'PHP'
                    <?php
                    namespace App;
                    abstract class Original implements One { public function one(): int { return 1; } }
                    PHP,
                'src/One.php' => '<?php namespace App; interface One { public function one(): int; }',
                'src/Other.php' => <<<'PHP'
                    <?php
                    namespace App;
                    abstract class Other { public function one(): string { return ''; } }
                    PHP,
                'src/aliases.php' => <<<'PHP'
                    <?php
                    class_alias(\App\Original::class, 'App\Alias');
                    PHP,
                'src/User.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class User { public function one(Alias $alias): int { return $alias->one(); } }
                    PHP,
                // scanned after aliases.php, so its parent is Original at once
                'src/z.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class Child extends Alias { public function two(): int { return $this->one() + 1; } }
                    PHP,
                'src/Factory.php' => <<<'PHP'
                    <?php
                    namespace App;
                    final class Factory
                    {
                        public function make(): Original
                        {
                            $one = 1;
                            echo $one + 1;

                            return new class extends Original { public function one(): int { return 2; } };
                        }
                    }
                    PHP,
            ],
        ],
    ];

    /** @var array<string, OverlayOracle> fixture or project => its copy, recorded */
    private static array $oracles = [];

    /** @var list<string> */
    private static array $directories = [];

    #[Override]
    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$directories);
        self::$directories = [];
        self::$oracles = [];
    }

    /**
     * @param array{string, string, string} $change see check()
     * @param list<string> $new_issues see OverlayOracle::describe()
     * @param list<string> $skipped what the real runs report besides, from a pass the overlay analysis skips
     */
    #[DataProvider('providerMutants')]
    public function testAnswerIsTheDifferenceOfTwoRuns(
        string $fixture,
        array $change,
        string $strategy,
        array $new_issues,
        array $skipped = [],
    ): void {
        $result = $this->check(self::$oracles[$fixture] ??= self::createOracle($fixture), $change);

        $this->assertSame([], self::describe($result['missing']), 'Only the real runs report these');
        $this->assertSame([], self::describe($result['unexpected']), 'Only the overlay analysis reports these');
        $this->assertSame($new_issues, self::describe($result['new_issues']));
        $this->assertSame($skipped, self::describe($result['skipped']));
        $this->assertSame([], self::describe($result['rests_on_message']));
        $this->assertTrue($result['agrees'], 'The exit status does not fit the new issues');
        $this->assertSame($strategy, $result['strategy']);
    }

    /**
     * @return iterable<string, array{0: string, 1: array{string, string, string}, 2: string, 3: list<string>, 4?: list<string>}>
     * @psalm-pure
     */
    public static function providerMutants(): iterable
    {
        yield 'changed literal' => [
            'shop', ['src/Cart.php', 'return 1;', 'return 0;'], 'S0',
            ['InvalidReturnStatement src/Cart.php:37', 'InvalidReturnType src/Cart.php:34'],
        ];
        yield 'changed literal, no new issue' => ['shop', ['src/Cart.php', 'return 1;', 'return 2;'], 'S0', []];
        yield 'changed literal in the message of an old issue' => [
            'edges', ['src/Cast.php', '"/foo"', '"/bar"'], 'S0', [],
        ];
        yield 'changed literal that ends like a type in the message of an old issue' => [
            'edges', ['src/Join.php', "'Error' . ': '", "': ' . 'Error'"], 'S0', [],
        ];
        yield 'swapped operator' => [
            'shop', ['src/Cart.php', '$price === null', '$price !== null'], 'S0',
            ['MixedReturnStatement src/Cart.php:25', 'NullReference src/Cart.php:25'],
        ];
        yield 'removed throw' => [
            'shop', ['src/Cart.php', 'throw new \OutOfBoundsException($name);', ''], 'S2',
            ['PossiblyNullReference src/Cart.php:25'],
        ];
        yield 'changed return value' => [
            'shop', ['src/Cart.php', 'return $price->cents();', '$price->cents(); return null;'], 'S0',
            [
                'InvalidNullableReturnType src/Cart.php:17',
                'NullableReturnStatement src/Cart.php:25',
                'info UnusedMethodCall src/Cart.php:25',
            ],
        ];
        yield 'removed statement, only removes an issue' => ['shop', ['src/Legacy.php', '$price->preload();', ''], 'S2', []];
        yield 'body of a trait' => [
            'shop', ['src/Rounding.php', '$cents - $cents % 5', '0.5'], 'S0',
            ['InvalidReturnType src/Rounding.php:9', 'UnusedParam src/Rounding.php:9'],
        ];
        yield 'issue of a trait that another class has already' => [
            'edges', ['src/Second.php', 'string { return ""; }', 'int { return 1; }'], 'S2', [],
        ];
        yield 'issue of an included file that another file has already' => [
            'edges', ['src/includes_b.php', '$x = "";', '$x = [];'], 'S0', [],
        ];
        yield 'issue reported once for all calls, at another call' => [
            'edges', ['src/CallsVendorToo.php', '/* no call */', '$v->get();'], 'S2', [],
        ];
        yield 'removed assignment' => [
            'shop', ['src/Cart.php', '$this->prices[$name] = $price;', ''], 'S2', [],
            ['MissingPureAnnotation src/Cart.php:12', 'UnusedParam src/Cart.php:12', 'UnusedParam src/Cart.php:12'],
        ];
        yield 'public to protected' => [
            'shop', ['src/Price.php', 'public function cents', 'protected function cents'], 'S1',
            [
                'InaccessibleMethod src/Cart.php:25',
                'InaccessibleMethod src/Checkout.php:16',
                'InaccessibleMethod src/Legacy.php:23',
            ],
        ];
        yield 'protected to private' => [
            'shop', ['src/Price.php', 'protected function rate', 'private function rate'], 'S1',
            ['MixedArgument src/Discount.php:13', 'UndefinedMethod src/Discount.php:13'],
            ['UnusedMethod src/Price.php:20'],
        ];
        yield 'changed return type' => [
            'shop', ['src/Price.php', 'function cents(): int', 'function cents(): ?int'], 'S2',
            [
                'InvalidNullableReturnType src/Cart.php:17',
                'InvalidNullableReturnType src/Checkout.php:14',
                'InvalidNullableReturnType src/Legacy.php:19',
                'NullableReturnStatement src/Cart.php:25',
                'NullableReturnStatement src/Checkout.php:16',
                'NullableReturnStatement src/Legacy.php:23',
            ],
        ];
        yield 'removed extends' => [
            'shop', ['src/Discount.php', ' extends Price', ''], 'S3',
            [
                'InvalidArgument src/Checkout.php:11',
                'MixedArgument src/Discount.php:13',
                'MixedReturnStatement src/Checkout.php:16',
                'TooManyArguments src/Factory.php:11',
                'UndefinedMethod src/Checkout.php:16',
                'UndefinedMethod src/Discount.php:13',
                'UndefinedThisPropertyFetch src/Discount.php:13',
            ],
            [
                'ClassMustBeFinal src/Price.php:7',
                'MissingImmutableAnnotation src/Price.php:7',
                'MissingPureAnnotation src/Checkout.php:14',
            ],
        ];
        // Consumer.php gets a Thing from Maker.php, without its name
        yield 'removed interface' => [
            'edges', ['src/Thing.php', 'implements Named, Holds', 'implements Holds'], 'S3',
            ['InvalidReturnStatement src/Consumer.php:4', 'InvalidReturnType src/Consumer.php:4'],
        ];
        yield 'other template argument of an interface' => [
            'edges', ['src/Thing.php', 'Holds<int>', 'Holds<string>'], 'S3',
            ['InvalidReturnStatement src/Consumer.php:6', 'InvalidReturnType src/Consumer.php:5'],
        ];
        yield 'signature of __invoke' => [
            'edges', ['src/Thing.php', '__invoke(): string { return ""; }', '__invoke(): int { return 1; }'], 'S3',
            ['InvalidReturnStatement src/Consumer.php:8', 'InvalidReturnType src/Consumer.php:7'],
        ];
        yield 'visibility of a property' => [
            'edges', ['src/Thing.php', 'public int $p', 'protected int $p'], 'S3',
            ['InvalidReturnStatement src/Consumer.php:10', 'InvalidReturnType src/Consumer.php:9'],
        ];
        yield 'removed constant' => [
            'shop', ['src/Price.php', 'public const MIN_CENTS = 1;', ''], 'S3',
            ['MixedReturnStatement src/Cart.php:31', 'UndefinedConstant src/Cart.php:31'],
        ];
        yield 'class renamed to what an undefined reference names' => [
            'shop', ['src/Tax.php', 'class Vat', 'class Tax'], 'S3-fresh',
            ['InvalidReturnStatement src/Report.php:27', 'InvalidReturnType src/Report.php:25'],
            [
                'MissingImmutableAnnotation src/Tax.php:7',
                'PossiblyUnusedMethod src/Price.php:20',
                'UnusedClass src/Tax.php:7',
            ],
        ];
        yield 'removed class that another file declares too' => [
            'edges', ['src/A.php', 'final class X { public function f(): int { return 1; } }', ''], 'S3-fresh', [],
        ];
        yield 'removed class that a dependency declares too' => [
            'edges', ['src/A2.php', 'final class Y { public function f(): int { return 1; } }', ''], 'S3-fresh', [],
        ];
        yield 'removed class of an autoload file' => [
            'edges', ['src/loaded.php', 'final class Kid {}', ''], 'S3', ['UndefinedClass src/UsesKid.php:3'],
        ];
        yield 'class constant' => [
            'shop', ['src/Price.php', 'MIN_CENTS = 1', 'MIN_CENTS = 0'], 'S3-fresh',
            ['InvalidReturnStatement src/Cart.php:31', 'InvalidReturnType src/Cart.php:28'],
        ];
        yield 'class constant in a file with bytes that are not UTF-8' => [
            'edges', ['src/Latin.php', 'X = 1', 'X = 2'], 'S3-fresh', [],
        ];
        yield 'signature of a function in an autoload file' => [
            'shop', ['lib/functions.php', ': string', ': int'], 'S3-fresh',
            [
                'InvalidReturnStatement lib/functions.php:9',
                'InvalidReturnStatement src/Cart.php:42',
                'InvalidReturnType lib/functions.php:7',
                'InvalidReturnType src/Cart.php:40',
            ],
        ];
        yield 'method body in an autoload file with functions' => [
            'edges', ['src/functions.php', '* 2', '* 3'], 'S0', [],
        ];
        yield 'issue of the scan, on another line' => [
            'edges', ['src/B.php', 'final class X', "\n\nfinal class X"], 'S3-fresh', [],
        ];
        yield 'rewritten code of a baselined issue' => ['shop', ['src/Legacy.php', 'return $id;', 'return -$id;'], 'S0', []];
        yield 'more issues than the baseline has entries' => [
            'shop', ['src/Legacy.php', "return 'legacy';", 'return 5;'], 'S2',
            ['InvalidReturnStatement src/Legacy.php:16', 'InvalidReturnType src/Legacy.php:14'],
        ];
        yield 'new issue an unused baseline entry covers' => [
            'shop', ['src/Legacy.php', "return 'legacy';", 'return null;'], 'S2',
            ['info InvalidNullableReturnType src/Legacy.php:14', 'info NullableReturnStatement src/Legacy.php:16'],
        ];
        yield 'int-mask bits' => [
            'shop', ['src/Price.php', '0|1|2|3', 'int-mask<1, 2>'], 'S2',
            ['IntMaskComparison src/Report.php:22'],
        ];
        yield 'file with a class_alias that stays' => [
            'shop', ['lib/aliases.php', 'declare(strict_types=1);', ''], 'S2', [],
        ];
        yield 'issue only a plugin reports' => [
            'billing', ['src/Account.php', "\$this->audit('charge');", ''], 'S2',
            ['UnauditedChange src/Account.php:14'],
        ];

        yield 'body beside constants whose value only PHP or a library gives' => [
            'boot', ['src/functions.php', 'return $i', 'return -$i'], 'S0', [],
        ];
        yield 'signature beside such constants, in a new process' => [
            'boot', ['src/functions.php', 'negate(int $i)', 'negate(int $i, int $j = 0)'], 'S3-fresh', [],
        ];
        yield 'body of a closure beside such constants' => [
            'boot', ['src/functions.php', '$j * 2', '$j * 3'], 'S0', [],
        ];
        yield 'body beside constants only running the file tells' => [
            'boot', ['src/helpers.php', 'trim($s)', '[trim($s)]'], 'S0',
            ['InvalidReturnStatement src/helpers.php:7', 'InvalidReturnType src/helpers.php:7'],
        ];
        yield 'builtin called in a body beside constants only running the file tells' => [
            'boot', ['src/helpers.php', 'trim($s)', 'strlen($s)'], 'S0',
            ['InvalidReturnStatement src/helpers.php:7', 'InvalidReturnType src/helpers.php:7'],
        ];
        yield 'method body beside constants only running the file tells' => [
            'boot', ['src/helpers.php', "shorten(' a')", "[shorten(' a')]"], 'S0',
            ['InvalidReturnStatement src/helpers.php:9', 'InvalidReturnType src/helpers.php:9'],
        ];
        yield 'body of a function another autoload file asks for' => [
            'boot', ['src/asked.php', 'return 1', 'return null'], 'S0',
            ['InvalidNullableReturnType src/asked.php:1', 'NullableReturnStatement src/asked.php:1'],
        ];
        yield 'constant that is the default of a parameter' => [
            'boot', ['src/limits.php', 'LIMIT = 60', 'LIMIT = 90'], 'S3-fresh',
            ['InvalidReturnStatement src/Reader.php:14', 'InvalidReturnType src/Reader.php:14'],
        ];
        yield 'string constant that is the default of a parameter' => [
            'boot', ['src/limits.php', "UNIT = 'px'", "UNIT = 'em'"], 'S3-fresh',
            ['InvalidReturnStatement src/Reader.php:15', 'InvalidReturnType src/Reader.php:15'],
        ];
        yield 'removed constant that is the default of a parameter' => [
            'boot', ['src/limits.php', 'const LIMIT = 60;', ''], 'S3-fresh',
            [
                'InvalidReturnStatement src/Reader.php:14',
                'InvalidReturnType src/Reader.php:14',
                'UndefinedConstant src/defaults.php:3',
            ],
        ];
        yield 'constant of an autoload file' => [
            'boot', ['src/functions.php', 'NUMBER = 1', 'NUMBER = 2'], 'S3-fresh',
            [
                'InvalidReturnStatement src/Reader.php:10',
                'InvalidReturnStatement src/Reader.php:8',
                'InvalidReturnType src/Reader.php:7',
                'InvalidReturnType src/Reader.php:9',
            ],
        ];
        yield 'string constant in an int-mask' => [
            'boot', ['src/functions.php', "'ACCESS', '1'", "'ACCESS', '2'"], 'S3-fresh', [],
        ];
        yield 'constant in an int-mask that is an int now' => [
            'boot', ['src/functions.php', "'ACCESS', '1'", "'ACCESS', 1"], 'S3-fresh', [],
        ];
        yield 'deprecated constant' => [
            'boot', ['src/functions.php', 'const NUMBER', '/** @deprecated */ const NUMBER'], 'S3-fresh',
            ['DeprecatedConstant src/Reader.php:8', 'DeprecatedConstant src/functions.php:6'],
        ];
        yield 'constant of a namespace' => [
            'boot', ['src/Base.php', 'BASE = 1', 'BASE = 2'], 'S3-fresh',
            ['InvalidReturnStatement src/Reader.php:12', 'InvalidReturnType src/Reader.php:11'],
        ];

        yield 'removed class_alias of a class of another file' => [
            'classes', ['src/aliases.php', "class_alias(\App\Original::class, 'App\Alias');", ''], 'S3-fresh',
            [
                'UnanalyzedCode src/User.php:3',
                'UnanalyzedCode src/z.php:3',
                'UndefinedClass src/User.php:3',
                'UndefinedClass src/z.php:3',
            ],
        ];
        yield 'class_alias of another class' => [
            'classes', ['src/aliases.php', 'Original::class', 'Other::class'], 'S3-fresh',
            [
                'InvalidOperand src/z.php:3',
                'InvalidReturnStatement src/User.php:3',
                'InvalidReturnStatement src/z.php:3',
                'InvalidReturnType src/User.php:3',
                'InvalidReturnType src/z.php:3',
            ],
        ];
        yield 'body before an anonymous class with a parent' => [
            'classes', ['src/Factory.php', '$one = 1;', '$one = [];'], 'S0', ['InvalidOperand src/Factory.php:8'],
        ];
    }

    /**
     * @param array{string, string, string} $change see check()
     * @param string $reason a part of the message
     */
    #[DataProvider('providerRefusedMutants')]
    public function testNoAnswerWhereOnlyRunningTheProjectTells(string $project, array $change, string $reason): void
    {
        $this->assertRefused('unsupported', $reason, $project, $change);
    }

    /**
     * @return iterable<string, array{string, array{string, string, string}, string}>
     * @psalm-pure
     */
    public static function providerRefusedMutants(): iterable
    {
        yield 'removed class_alias of an autoload file' => [
            'shop', ['lib/aliases.php', "class_alias(Shop\Price::class, 'Shop\Money');", ''],
            'lib/aliases.php, and a class_alias() in it cannot be undone',
        ];
        yield 'removed class_alias behind a condition' => [
            'boot', ['src/functions.php', "class_alias(\App\Letters::class, 'App\Glyphs');", ''],
            'src/functions.php, and a class_alias() in it cannot be undone',
        ];
        yield 'constant another autoload file is made of' => [
            'shop', ['lib/config.php', 'SHOP_MAX_ITEMS = 10', 'SHOP_MAX_ITEMS = 11'],
            'lib/derived.php uses SHOP_MAX_ITEMS',
        ];
        yield 'constant the same file divides by' => [
            'boot', ['src/units.php', 'MINUTE = 60', 'MINUTE = 0'], 'src/units.php uses MINUTE',
        ];
        yield 'removed constant the same file uses' => [
            'boot', ['src/units.php', 'const MINUTE = 60;', ''], 'src/units.php uses MINUTE',
        ];
        yield 'constant that is no int any more' => [
            'boot', ['src/functions.php', 'NUMBER = 1', "NUMBER = 'one'"], 'NUMBER is no int any more',
        ];
        yield 'condition of a definition' => [
            'boot', ['src/mode.php', '===', '!=='], 'src/mode.php tells the value of MODE',
        ];
        yield 'call of a function that defines a constant' => [
            'boot', ['src/speed.php', "\nearly();", "\nlate();"], 'src/speed.php tells which define() in it counts',
        ];
        yield 'function called while its file is loaded' => [
            'boot', ['src/speed.php', "'SPEED', 1", "'SPEED', 2"], 'src/speed.php tells which define() in it counts',
        ];
        yield 'closure called while its file is loaded' => [
            'boot', ['src/inline.php', '=> 3', '=> 5'], 'src/inline.php tells the value of OF_CLOSURE',
        ];
        yield 'anonymous class used while its file is loaded' => [
            'boot', ['src/inline.php', 'return quarter()', 'return 2 * quarter()'], 'src/inline.php tells the value of OF_CLOSURE',
        ];
        yield 'function only an anonymous class calls while its file is loaded' => [
            'boot', ['src/quarter.php', 'return 15', 'return 16'], 'src/inline.php tells the value of OF_CLOSURE',
        ];
        yield 'function another file calls through a third one, by an alias' => [
            'boot', ['src/whole.php', 'return 60', 'return 61'], 'src/renames.php tells the value of ALL_OF_IT',
        ];
        yield 'removed function another file asks for' => [
            'boot', ['src/asked.php', 'function asked(): int { return 1; }', ''],
            'src/asks.php tells the value of ANSWER',
        ];
        yield 'condition before a constant that another file defines too' => [
            'boot', ['src/first.php', '===', '!=='], 'src/second.php define SHARED',
        ];
        yield 'function that an int constant of another file is cast from' => [
            'boot', ['src/half.php', 'return 30', 'return 31'], 'src/size.php tells the value of SIZE',
        ];
        yield 'class constant an autoload file is made of' => [
            'boot', ['src/Letters.php', "'abc'", "'abd'"], 'src/boot.php uses ALL',
        ];
        yield 'file with a constant whose type the scan does not know' => [
            'boot', ['src/boot.php', 'dirname(__DIR__)', 'dirname(__FILE__)'], 'src/boot.php tells the value of ROOT',
        ];
        yield 'function that gives the value of a constant' => [
            'level', ['src/functions.php', 'return 1', 'return 2'], 'src/define.php tells the value of LEVEL',
        ];
        yield 'included file that gives the value of a constant' => [
            'level', ['src/more.php', "'more' => 1", "'more' => 2"], 'src/define.php tells the value of LEVEL',
        ];
    }

    public function testAPluginStubEditedAfterTheRecordingMakesTheIndexStale(): void
    {
        self::$oracles['edited stub'] = $oracle = self::createOracle('billing');
        $stub = '<?php namespace Vendor; class Gateway extends \Billing\Fees {}';
        file_put_contents($oracle->project . '/stubs/gateway.phpstub', $stub);

        $change = ['src/Fees.php', 'fee(): int', 'fee(): ?int'];
        $this->assertRefused('references_stale', 'gateway.phpstub changed', 'edited stub', $change);
    }

    /** @param array{string, string, string} $change see check() */
    private function assertRefused(string $kind, string $reason, string $project, array $change): void
    {
        $oracle = self::$oracles[$project] ??= self::createOracle($project);

        try {
            $this->check($oracle, $change);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"kind":"' . $kind . '"', $e->getMessage());
            // also those of Windows, escaped in the JSON
            $message = str_replace(['\\\\', '\\/', '\\'], '/', $e->getMessage());
            $this->assertStringContainsString($reason, $message);

            return;
        }

        $this->fail('There is an answer');
    }

    /**
     * @param array{string, string, string} $change a file, a text that occurs in it once, and what replaces it
     * @return OracleResult
     */
    private function check(OverlayOracle $oracle, array $change): array
    {
        [$file, $search, $replace] = $change;
        $contents = (string) file_get_contents($oracle->project . '/' . $file);
        $this->assertSame(1, substr_count($contents, $search));

        $mutant = $oracle->project . '/mutant';
        file_put_contents($mutant, str_replace($search, $replace, $contents));

        return $oracle->check($file, $mutant);
    }

    private static function createOracle(string $fixture): OverlayOracle
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('psalm-overlay-oracle-');
        self::$directories[] = $directory;
        $filesystem = new Filesystem();
        if (isset(self::PROJECTS[$fixture])) {
            [$autoloaded_files, $files] = self::PROJECTS[$fixture];
            foreach ($files as $path => $contents) {
                $filesystem->dumpFile($directory . '/' . $path, $contents);
            }
            $autoload = ['psr-4' => ['App\\' => 'src/'], 'files' => $autoloaded_files];
            $filesystem->dumpFile($directory . '/composer.json', json_encode(['autoload' => $autoload], JSON_THROW_ON_ERROR));
            $filesystem->dumpFile(
                $directory . '/psalm.xml',
                '<?xml version="1.0"?><psalm errorLevel="1" cacheDirectory="cache" findUnusedCode="false">'
                    . '<projectFiles><directory name="src" /></projectFiles></psalm>',
            );
        } else {
            $filesystem->mirror(__DIR__ . '/../fixtures/overlay-oracle/' . $fixture, $directory);
        }
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $directory)->mustRun();
        $oracle = new OverlayOracle($directory);
        $oracle->record();

        return $oracle;
    }

    /**
     * @param OracleResult['new_issues'] $issues
     * @return list<string>
     * @psalm-pure
     */
    private static function describe(array $issues): array
    {
        $descriptions = array_map(OverlayOracle::describe(...), $issues);
        sort($descriptions);

        return $descriptions;
    }
}
