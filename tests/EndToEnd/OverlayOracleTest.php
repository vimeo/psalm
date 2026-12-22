<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function sort;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;

/**
 * `psalm --overlay` reports what two real runs differ in
 *
 * @psalm-import-type OracleResult from OverlayOracle
 */
final class OverlayOracleTest extends TestCase
{
    use PsalmRunnerTrait;

    /** @var array<string, OverlayOracle> fixture => its copy, recorded */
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
        yield 'runtime constant derived in another autoload file' => [
            'shop', ['lib/config.php', 'SHOP_MAX_ITEMS = 10', 'SHOP_MAX_ITEMS = 11'], 'S3-fresh',
            ['InvalidReturnStatement src/Report.php:12', 'InvalidReturnType src/Report.php:9'],
        ];
        yield 'issue only a plugin reports' => [
            'billing', ['src/Account.php', "\$this->audit('charge');", ''], 'S2',
            ['UnauditedChange src/Account.php:14'],
        ];
        yield 'class constant, with a plugin that loads a class PHP deprecates' => [
            'billing', ['src/Services.php', 'TIMEOUT = 5', 'TIMEOUT = 9'], 'S3-fresh', [],
        ];
        yield 'use of a class that a plugin queues during the scan' => [
            'billing', ['src/Invoice.php', 'total(int $cents): int', 'total(int $cents): string'], 'S2',
            ['InvalidReturnStatement src/Invoice.php:11', 'InvalidReturnType src/Invoice.php:9'],
        ];
    }

    public function testAClassAPluginQueuesIsKnownAfterASecondRecording(): void
    {
        $oracle = self::createOracle('billing');
        // the plugin does not see the files that come from the cache
        $oracle->record();

        $result = $this->check($oracle, ['src/Services.php', 'rates(): object', 'rates(): \stdClass']);

        $this->assertSame([], self::describe($result['unexpected']), 'Both real runs report these');
        $this->assertSame([], self::describe($result['new_issues']));
        $this->assertTrue($result['agrees']);
    }

    /**
     * @param array{string, string, string} $change see check()
     * @param list<string> $missing see OverlayOracle::describe()
     */
    #[DataProvider('providerKnownFalseEscapes')]
    public function testKnownFalseEscape(string $fixture, array $change, string $strategy, array $missing): void
    {
        $result = $this->check(self::$oracles[$fixture] ??= self::createOracle($fixture), $change);

        $this->assertFalseEscape($strategy, $missing, $result);
    }

    /**
     * @return iterable<string, array{string, array{string, string, string}, string, list<string>}>
     * @psalm-pure
     */
    public static function providerKnownFalseEscapes(): iterable
    {
        yield 'removed class_alias' => [
            'shop', ['lib/aliases.php', "class_alias(Shop\Price::class, 'Shop\Money');", ''], 'S2',
            ['UndefinedClass src/Report.php:15', 'UndefinedClass src/Report.php:17'],
        ];
        yield 'int-mask bits' => [
            'shop', ['src/Price.php', '0|1|2|3', 'int-mask<1, 2>'], 'S0',
            ['IntMaskComparison src/Report.php:22'],
        ];
    }

    public function testKnownFalseEscapeOfAPluginStubEditedAfterTheRecording(): void
    {
        $oracle = self::createOracle('billing');
        $stub = '<?php namespace Vendor; class Gateway extends \Billing\Fees {}';
        file_put_contents($oracle->project . '/stubs/gateway.phpstub', $stub);

        $result = $this->check($oracle, ['src/Fees.php', 'fee(): int', 'fee(): ?int']);

        $this->assertFalseEscape('S2', ['PossiblyNullOperand src/Account.php:18'], $result);
    }

    /**
     * @param list<string> $missing
     * @param OracleResult $result
     */
    private function assertFalseEscape(string $strategy, array $missing, array $result): void
    {
        $gap_closed = 'The gap is closed, or gives another answer now: move the case to the ordinary provider';

        $this->assertSame($missing, self::describe($result['missing']), $gap_closed);
        $this->assertSame([], self::describe($result['new_issues']), $gap_closed);
        $this->assertSame(0, $result['exit_code'], $gap_closed);
        $this->assertSame($strategy, $result['strategy']);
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
        (new Filesystem())->mirror(__DIR__ . '/../fixtures/overlay-oracle/' . $fixture, $directory);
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
