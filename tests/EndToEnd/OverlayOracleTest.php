<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_filter;
use function array_map;
use function file_get_contents;
use function file_put_contents;
use function sort;
use function str_replace;
use function str_starts_with;
use function substr_count;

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

    #[Override]
    public static function tearDownAfterClass(): void
    {
        foreach (self::$oracles as $oracle) {
            $oracle->remove();
        }
        self::$oracles = [];
    }

    /**
     * @param list<string> $new_issues see OverlayOracle::describe()
     * @param list<string> $skipped among what the answer says it does not look for
     */
    #[DataProvider('providerMutants')]
    public function testAnswerIsTheDifferenceOfTwoRuns(
        string $fixture,
        string $file,
        string $search,
        string $replace,
        string $strategy,
        array $new_issues,
        array $skipped = [],
    ): void {
        $result = $this->check(self::getOracle($fixture), $file, $search, $replace);

        $this->assertNull($result['error']);
        $this->assertSame([], self::describe($result['missing']), 'Only the real runs report these');
        $this->assertSame([], self::describe($result['unexpected']), 'Only the overlay analysis reports these');
        $this->assertSame($new_issues, self::describe($result['new_issues']));
        $this->assertSame([], array_diff($skipped, self::describe($result['skipped'])));
        $errors = array_filter($new_issues, static fn(string $issue): bool => !str_starts_with($issue, 'info '));
        $this->assertSame($errors ? 2 : 0, $result['exit_code']);
        $this->assertTrue($result['agrees']);
        $this->assertSame($strategy, $result['strategy']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<string>, 6?: list<string>}>
     * @psalm-pure
     */
    public static function providerMutants(): iterable
    {
        yield 'changed literal' => [
            'shop', 'src/Cart.php', 'return 1;', 'return 0;', 'S0',
            ['InvalidReturnStatement src/Cart.php:37', 'InvalidReturnType src/Cart.php:34'],
        ];
        yield 'changed literal, no new issue' => [
            'shop', 'src/Cart.php', 'return 1;', 'return 2;', 'S0',
            [],
        ];
        yield 'swapped operator' => [
            'shop', 'src/Cart.php', '$price === null', '$price !== null', 'S0',
            ['MixedReturnStatement src/Cart.php:25', 'NullReference src/Cart.php:25'],
        ];
        yield 'removed throw' => [
            'shop', 'src/Cart.php', 'throw new \OutOfBoundsException($name);', '', 'S2',
            ['PossiblyNullReference src/Cart.php:25'],
        ];
        yield 'changed return value' => [
            'shop', 'src/Cart.php', 'return $price->cents();', '$price->cents(); return null;', 'S0',
            [
                'InvalidNullableReturnType src/Cart.php:17',
                'NullableReturnStatement src/Cart.php:25',
                'info UnusedMethodCall src/Cart.php:25',
            ],
        ];
        yield 'removed statement, only removes an issue' => [
            'shop', 'src/Legacy.php', '$price->preload();', '', 'S2',
            [],
        ];
        yield 'body of a trait' => [
            'shop', 'src/Rounding.php', '$cents % 5', '$cents / 5', 'S0',
            ['InvalidOperand src/Rounding.php:11', 'InvalidReturnType src/Rounding.php:9'],
        ];
        yield 'public to protected' => [
            'shop', 'src/Price.php', 'public function cents', 'protected function cents', 'S1',
            [
                'InaccessibleMethod src/Cart.php:25',
                'InaccessibleMethod src/Checkout.php:16',
                'InaccessibleMethod src/Legacy.php:23',
            ],
        ];
        yield 'protected to private' => [
            'shop', 'src/Price.php', 'protected function rate', 'private function rate', 'S1',
            ['MixedArgument src/Discount.php:13', 'UndefinedMethod src/Discount.php:13'],
            ['UnusedMethod src/Price.php:20'],
        ];
        yield 'changed return type' => [
            'shop', 'src/Price.php', 'function cents(): int', 'function cents(): ?int', 'S2',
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
            'shop', 'src/Discount.php', ' extends Price', '', 'S2',
            [
                'InvalidArgument src/Checkout.php:11',
                'MixedArgument src/Discount.php:13',
                'MixedReturnStatement src/Checkout.php:16',
                'TooManyArguments src/Factory.php:11',
                'UndefinedMethod src/Checkout.php:16',
                'UndefinedMethod src/Discount.php:13',
                'UndefinedThisPropertyFetch src/Discount.php:13',
            ],
        ];
        yield 'removed method' => [
            'shop',
            'src/Price.php',
            "    protected function rate(): int\n    {\n        return 100;\n    }\n",
            '',
            'S3',
            ['MixedArgument src/Discount.php:13', 'UndefinedMethod src/Discount.php:13'],
        ];
        yield 'class renamed to what an undefined reference names' => [
            'shop', 'src/Tax.php', 'class Vat', 'class Tax', 'S3',
            ['InvalidReturnStatement src/Report.php:27', 'InvalidReturnType src/Report.php:25'],
        ];
        yield 'class constant' => [
            'shop', 'src/Price.php', 'MIN_CENTS = 1', 'MIN_CENTS = 0', 'S3-fresh',
            ['InvalidReturnStatement src/Cart.php:31', 'InvalidReturnType src/Cart.php:28'],
        ];
        yield 'signature of a function in an autoload file' => [
            'shop',
            'lib/functions.php',
            "string\n{\n    return \$cents . ' ct';",
            "int\n{\n    return \$cents;",
            'S3-fresh',
            ['InvalidReturnStatement src/Cart.php:42', 'InvalidReturnType src/Cart.php:40'],
        ];
        yield 'rewritten code of a baselined issue' => [
            'shop', 'src/Legacy.php', 'return $id;', 'return -$id;', 'S0',
            [],
        ];
        yield 'more issues than the baseline has entries' => [
            'shop', 'src/Legacy.php', "return 'legacy';", 'return 5;', 'S2',
            ['InvalidReturnStatement src/Legacy.php:16', 'InvalidReturnType src/Legacy.php:14'],
        ];
        yield 'new issue an unused baseline entry covers' => [
            'shop', 'src/Legacy.php', "return 'legacy';", 'return null;', 'S2',
            ['info InvalidNullableReturnType src/Legacy.php:14', 'info NullableReturnStatement src/Legacy.php:16'],
        ];
        yield 'issue only a plugin reports' => [
            'billing', 'src/Account.php', "        \$this->audit('charge');\n\n", '', 'S2',
            ['UnauditedChange src/Account.php:14'],
        ];
    }

    /** @param list<string> $missing see OverlayOracle::describe() */
    #[DataProvider('providerKnownFalseEscapes')]
    public function testKnownFalseEscape(
        string $fixture,
        string $file,
        string $search,
        string $replace,
        string $strategy,
        array $missing,
    ): void {
        $result = $this->check(self::getOracle($fixture), $file, $search, $replace);

        $this->assertFalseEscape($missing, $result);
        $this->assertSame($strategy, $result['strategy']);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerKnownFalseEscapes(): iterable
    {
        yield 'removed class_alias()' => [
            'shop', 'lib/aliases.php', "class_alias(Shop\Price::class, 'Shop\Money');", '', 'S2',
            ['UndefinedClass src/Report.php:15', 'UndefinedClass src/Report.php:17'],
        ];
        yield 'int-mask bits' => [
            'shop', 'src/Price.php', '0|1|2|3', 'int-mask<1, 2>', 'S0',
            ['IntMaskComparison src/Report.php:22'],
        ];
        yield 'runtime constant derived in another autoload file' => [
            'shop', 'lib/config.php', 'SHOP_MAX_ITEMS = 10', 'SHOP_MAX_ITEMS = 11', 'S3-fresh',
            ['InvalidReturnStatement src/Report.php:12', 'InvalidReturnType src/Report.php:9'],
        ];
    }

    public function testKnownFalseEscapeOfAPluginStubEditedAfterTheRecording(): void
    {
        $oracle = self::createOracle('billing');

        try {
            file_put_contents(
                $oracle->project . '/stubs/gateway.phpstub',
                '<?php namespace Vendor; class Gateway extends \Billing\Fees {}',
            );

            $this->assertFalseEscape(
                ['PossiblyNullOperand src/Account.php:18'],
                $this->check($oracle, 'src/Fees.php', 'fee(): int', 'fee(): ?int'),
            );
        } finally {
            $oracle->remove();
        }
    }

    /**
     * @param list<string> $missing
     * @param OracleResult $result
     */
    private function assertFalseEscape(array $missing, array $result): void
    {
        $gap_closed = 'The gap is closed, or gives another answer now: move the case to the ordinary provider';

        $this->assertNull($result['error'], $gap_closed);
        $this->assertSame($missing, self::describe($result['missing']), $gap_closed);
        $this->assertSame([], self::describe($result['new_issues']), $gap_closed);
        $this->assertSame(0, $result['exit_code'], $gap_closed);
    }

    /** @return OracleResult */
    private function check(OverlayOracle $oracle, string $file, string $search, string $replace): array
    {
        $contents = (string) file_get_contents($oracle->project . '/' . $file);
        $this->assertSame(1, substr_count($contents, $search));

        return $oracle->check($file, str_replace($search, $replace, $contents));
    }

    private static function getOracle(string $fixture): OverlayOracle
    {
        return self::$oracles[$fixture] ??= self::createOracle($fixture);
    }

    private static function createOracle(string $fixture): OverlayOracle
    {
        $oracle = new OverlayOracle(__DIR__ . '/../fixtures/overlay-oracle/' . $fixture);
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $oracle->project)->mustRun();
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
