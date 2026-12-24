<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Type\TaintKind;

final class PatternCharactersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, bool}>
     * @psalm-pure
     */
    public static function providerPatterns(): iterable
    {
        yield 'a class of letters' => ['/^[a-z]+$/', TaintKind::INPUT_HTML, true];
        yield 'a negated class' => ['/^[^<>]*$/', TaintKind::INPUT_HTML, true];
        yield 'a negated class holding a negated escape' => ['/^[^\D<]+$/', TaintKind::INPUT_HTML, false];
        yield 'a quantifier' => ['/^a{2,3}$/', TaintKind::INPUT_HTML, true];
        yield 'a brace that is a literal' => ['/^a{<}$/', TaintKind::INPUT_HTML, false];
        yield 'vertical whitespace' => ['/^[a\v]+$/D', TaintKind::INPUT_HEADER, false];
        yield 'an octal escape' => ['/^\012$/D', TaintKind::INPUT_HEADER, false];
        yield 'a hexadecimal escape' => ['/^[a\x3c]+$/', TaintKind::INPUT_HTML, false];
        yield 'a hexadecimal escape of one digit' => ['/^\x3x$/', TaintKind::INPUT_HTML, false];
        yield 'a dot, which can make the parent directory' => ['/^[a-z.]+$/', TaintKind::INPUT_FILE, false];
        yield 'no directory separator nor dot' => ['/^[a-z_-]+$/', TaintKind::INPUT_FILE, true];
        yield 'a trailing newline, which ends a shell command' => ['/^[a-z]+$/', TaintKind::INPUT_SHELL, false];
        yield 'no trailing newline' => ['/^[a-z]+$/D', TaintKind::INPUT_SHELL, true];
        yield 'a space, which can make an unquoted XPath predicate' => ['/^[a-z0-9 ]+$/', TaintKind::INPUT_XPATH, false];
        yield 'a trailing newline, which nothing in an XPath query follows' => ['/^\d+$/', TaintKind::INPUT_XPATH, true];
        yield 'no quote, which can end an XPath string literal' => ['/^[a-z ]+$/', TaintKind::INPUT_XPATH_LITERAL, true];
        yield 'not anchored' => ['/[a-z]+/', TaintKind::INPUT_HTML, false];
        yield 'anchored in one alternative only' => ['/^a|b$/', TaintKind::INPUT_HTML, false];
        yield 'anchored at each line' => ['/^[a-z]+$/m', TaintKind::INPUT_HTML, false];
        yield 'a lookahead' => ['/^(?=a)[a-z]+$/', TaintKind::INPUT_HTML, false];
        yield 'a case-insensitive alternative' => ['/^(?:asc|desc)$/i', TaintKind::INPUT_SQL, true];
        yield 'no dot' => ['/^[a-z0-9_-]+$/', TaintKind::INPUT_URL_PATH, true];
        yield 'a percent sign, which can encode a dot' => ['/^[a-z0-9%]+$/', TaintKind::INPUT_URL_PATH, false];
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function providerPatternsOfWholeValues(): iterable
    {
        yield 'a host name' => ['~^[a-z0-9-]+(?:\.[a-z0-9-]+)+$~D', true];
        yield 'a file name' => ['/^\w+(\.\w+)*$/D', true];
        yield 'a letter at least twice' => ['/^\.*[a-z]{2,}\.*$/D', true];
        yield 'letters that may not be there' => ['/^[a-z]*\.+$/D', false];
        yield 'letters that may be there no time' => ['/^[a-z]{0,3}\.+$/D', false];
        yield 'letters that may be there no time by an omitted minimum' => ['/^[a-z]{,3}\.+$/D', false];
        yield 'a letter in a group' => ['/^(?:a|)\.+$/D', false];
        yield 'a word boundary, which holds no character' => ['/^\b\.+$/D', false];
        yield 'a dot of any character' => ['/^.\.+$/D', false];
        yield 'a slash, which starts a segment of dots' => ['/^a[a-z.\/]*$/D', false];
        yield 'a backslash, which a URL takes as a slash' => ['/^a[a-z.\\\\]*$/D', false];
        yield 'a percent sign, which can encode a dot' => ['/^a[a-z.%]*$/D', false];
        yield 'a tab, which a URL parser strips' => ['/^\.\.[\t]$/D', false];
        yield 'a space' => ['/^\.\. $/D', false];
        yield 'a semicolon, which ends a segment for some servers' => ['/^[a.;]+$/D', false];
        yield 'a question mark, which ends the path' => ['/^a[a-z.?]*$/D', false];
        yield 'a number sign, which ends the path' => ['/^a[a-z.#]*$/D', false];
        yield 'a multibyte character, which a quantifier repeats whole' => ['/^\.\.é?$/uD', false];
        yield 'a multibyte character in a class' => ['/^[a-zé.]+$/uD', false];
        yield 'not anchored' => ['/[a-z]+/', false];
    }

    #[DataProvider('providerPatternsOfWholeValues')]
    public function testAWholeValueMatchingAPatternIsNoDotSegment(string $pattern, bool $removed): void
    {
        $this->assertSame(
            $removed,
            (PatternCharacters::getTaintsRemovedWhileWhole($pattern) & TaintKind::INPUT_URL_PATH) !== 0,
        );
    }

    #[DataProvider('providerPatterns')]
    public function testTheTaintsAValueMatchingAPatternCantCarry(string $pattern, int $taint, bool $removed): void
    {
        $this->assertSame($removed, (PatternCharacters::getTaintsRemoved($pattern) & $taint) !== 0);
    }
}
