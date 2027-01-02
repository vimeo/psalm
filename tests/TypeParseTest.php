<?php

declare(strict_types=1);

namespace Psalm\Tests;

use ArrayAccess;
use Countable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use ReflectionFunction;
use ReflectionParameter;
use Stringable;
use Traversable;

use function array_column;
use function array_keys;
use function array_map;
use function function_exists;
use function gc_collect_cycles;
use function implode;
use function is_int;
use function mb_substr;
use function serialize;
use function str_repeat;
use function strpos;
use function unserialize;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

final class TypeParseTest extends TestCase
{
    protected const ANALYSIS_PHP_VERSION = null;

    public function testThisToStatic(): void
    {
        $this->assertSame('static', (string) Type::parseString('$this'));
    }

    public function testThisToStaticUnion(): void
    {
        $this->assertSame('A|static', (string) Type::parseString('$this|A'));
    }

    public function testThisInGenericTypeParam(): void
    {
        $this->assertSame('B<static>', (string) Type::parseString('B<$this>'));
    }

    public function testThisAsFirstGenericTypeParam(): void
    {
        $this->assertSame('B<static, A>', (string) Type::parseString('B<$this, A>'));
    }

    public function testThisInMultipleGenericTypeParams(): void
    {
        $this->assertSame('B<A, static>', (string) Type::parseString('B<A, $this>'));
    }

    public function testThisInNestedGenericTypeParam(): void
    {
        $this->assertSame('A<B<static>>', (string) Type::parseString('A<B<$this>>'));
    }

    public function testThisIntersection(): void
    {
        $this->assertSame('Foo&static', (string) Type::parseString('$this&Foo'));
    }

    public function testThisIntersectionInsideGenericParam(): void
    {
        $this->assertSame('B<Foo&static>', (string) Type::parseString('B<$this&Foo>'));
    }

    public function testThisUnionInsideGenericParam(): void
    {
        $this->assertSame('B<Foo|static>', (string) Type::parseString('B<$this|Foo>'));
    }

    public function testThisInKeyedArrayValue(): void
    {
        $this->assertSame('array{key: static}', (string) Type::parseString('array{key: $this}'));
    }

    public function testThisAsCallableReturnType(): void
    {
        $this->assertSame('Closure[impure](Foo):static', (string) Type::parseString('Closure(Foo): $this'));
    }

    public function testThisModelVariableNotTreatedAsThis(): void
    {
        $this->assertSame('Closure[impure](string):void', (string) Type::parseString('Closure(string $thisModel): void'));
    }

    public function testIntOrString(): void
    {
        $this->assertSame('int|string', (string) Type::parseString('int|string'));
    }

    public function testBracketedIntOrString(): void
    {
        $this->assertSame('int|string', (string) Type::parseString('(int|string)'));
    }

    public function testBoolOrIntOrString(): void
    {
        $this->assertSame('bool|int|string', (string) Type::parseString('bool|int|string'));
    }

    public function testNullable(): void
    {
        $this->assertSame('null|string', (string) Type::parseString('?string'));
    }

    public function testNullableUnion(): void
    {
        $this->assertSame('int|null|string', (string) Type::parseString('?(string|int)'));
    }

    public function testNullableFullyQualified(): void
    {
        $this->assertSame('null|stdClass', (string) Type::parseString('?\\stdClass'));
    }

    public function testNullableOrNullable(): void
    {
        $this->assertSame('int|null|string', (string) Type::parseString('?string|?int'));
    }

    public function testBadNullableCharacterInUnion(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('int|array|?');
    }

    public function testBadNullableCharacterInUnionWithFollowing(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('int|array|?|bool');
    }

    public function testArrayWithClosingBracket(): void
    {
        $this->assertSame('array<int, int>', (string) Type::parseString('array<int, int>'));
    }

    public function testLiteralStringIdDoesNotUseEscapesPhpDoesNotHave(): void
    {
        $this->assertSame('"\\007\\010\\177"', (new TLiteralString("\x07\x08\x7f"))->getId());
    }

    public function testLiteralStringIdKeepsAnEscapedBackslashBeforeAOrB(): void
    {
        $this->assertSame("'\\\\a\\\\b'", (new TLiteralString('\\a\\b'))->getId());
    }

    public function testLiteralStringIdKeepsTheEscapesPhpHas(): void
    {
        $this->assertSame('"\\n\\t\\r\\f\\v\\033\\000"', (new TLiteralString("\n\t\r\f\v\e\0"))->getId());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function literalStringProvider(): iterable
    {
        yield 'single quote' => ["it's"];
        yield 'double quote' => ['a"b'];
        yield 'both quotes' => ['a"b\'c'];
        yield 'newline' => ["a\nb"];
        yield 'escape' => ["\x07\x1b"];
        yield 'end of docblock' => ['a*/b'];
        yield 'backslash' => ['a\\'];
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function unterminatedLiteralProvider(): iterable
    {
        yield 'no closing quote' => ["'foo"];
        yield 'other closing quote' => ['"foo\''];
        yield 'escaped closing quote' => ["'foo\\'"];
        yield 'lone quote' => ['"'];
        yield 'unterminated key' => ['array{"a: int}'];
    }

    #[DataProvider('unterminatedLiteralProvider')]
    public function testUnterminatedStringLiteralIsInvalid(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function unterminatedBracketAfterACommaProvider(): iterable
    {
        yield 'generic' => ['array<int, string,'];
        yield 'generic with one argument' => ['array<int,'];
        yield 'list' => ['list<int,'];
        yield 'nested generic' => ['array<int, list<string,>'];
        yield 'keyed array' => ['array{a: int,'];
        yield 'list shape' => ['list{int,'];
        yield 'object shape' => ['object{a: int,'];
        yield 'keyed array with two fields' => ['array{a: int, b: string,'];
        yield 'callable' => ['callable(int,'];
        yield 'closure' => ['\\Closure(int, string,'];
        yield 'callable without parameters' => ['callable('];
        yield 'closure without parameters' => ['\\Closure('];
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function unterminatedBracketInsideAnotherTypeProvider(): iterable
    {
        yield 'union' => ['int|array<int'];
        yield 'nullable' => ['?array{a: int'];
        yield 'union with a callable' => ['int|callable(int'];
        yield 'union with a trailing comma' => ['int|array<int, string,'];
        yield 'nested in a generic' => ['array<int, list<string>'];
        yield 'generic in an encapsulation' => ['(int|array<int)'];
        yield 'generic with a trailing comma in an encapsulation' => ['(int|array<int,)'];
        yield 'generic in a callable parameter' => ['callable(array<int): void'];
        yield 'generic with a trailing comma in a callable parameter' => ['callable(array<int,): void'];
        yield 'list before a callable parameter name' => ['callable(list<int $y): void'];
        yield 'generic before a method parameter name' => ['bad(int|array<int $x)'];
        yield 'shape before a method parameter name' => ['bad(array{a: int $x)'];
    }

    #[DataProvider('unterminatedBracketInsideAnotherTypeProvider')]
    public function testBracketLeftOpenInsideAnotherTypeIsInvalid(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Unterminated bracket');
        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function closedBracketInsideAnotherTypeProvider(): iterable
    {
        yield 'union' => ['int|array<int, string>', 'array<int, string>|int'];
        yield 'nullable' => ['?array{a: int}', 'array{a: int}|null'];
        yield 'union with a callable' => ['int|callable(int): string', 'callable[impure](int):string|int'];
        yield 'nested in a generic' => ['array<int, list<string>>', 'array<int, list<string>>'];
        yield 'generic in an encapsulation' => ['(int|array<int>)', 'array<array-key, int>|int'];
        yield 'generic in a callable parameter' => ['callable(array<int>): void', 'callable[impure](array<array-key, int>):void'];
    }

    #[DataProvider('closedBracketInsideAnotherTypeProvider')]
    public function testBracketClosedInsideAnotherTypeIsValid(string $type, string $expected): void
    {
        $this->assertSame($expected, Type::parseString($type)->getId());
    }

    #[DataProvider('unterminatedBracketAfterACommaProvider')]
    public function testBracketLeftOpenAfterACommaIsInvalid(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Unterminated bracket');
        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function trailingCommaProvider(): iterable
    {
        yield 'generic' => ['array<int, string,>', 'array<int, string>'];
        yield 'callable' => ['callable(int,): string', 'callable[impure](int):string'];
        yield 'nullable callable' => ['?callable(int,): string', 'callable[impure](int):string|null'];
        yield 'callable without a return type in a generic' => [
            'array<int, callable(int,)>',
            'array<int, callable[impure](int)>',
        ];
        yield 'callable in a shape' => ['array{a: callable(int,): string}', 'array{a: callable[impure](int):string}'];
        yield 'callable in parentheses' => ['(callable(int,): string)|int', 'callable[impure](int):string|int'];
        yield 'callable parameter of a callable' => [
            'callable(callable(int,): string $x,): int',
            'callable[impure](callable[impure](int):string):int',
        ];
        yield 'callable returned by a callable' => [
            'callable(int,): callable(string,): int',
            'callable[impure](int):callable[impure](string):int',
        ];
        yield 'keyed array' => ['array{a: int,}', 'array{a: int}'];
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callableWithoutParametersProvider(): iterable
    {
        yield 'callable' => ['callable()', 'callable[impure]()'];
        yield 'callable with a return type' => ['callable(): void', 'callable[impure]():void'];
        yield 'closure' => ['\\Closure()', 'Closure[impure]()'];
        yield 'nested' => ['array<int, callable()>', 'array<int, callable[impure]()>'];
    }

    #[DataProvider('callableWithoutParametersProvider')]
    public function testCallableWithoutParametersIsClosed(string $type, string $expected): void
    {
        $this->assertSame($expected, (string) Type::parseString($type));
    }

    #[DataProvider('trailingCommaProvider')]
    public function testTrailingCommaOfAClosedBracketIsAccepted(string $type, string $expected): void
    {
        $this->assertSame($expected, (string) Type::parseString($type));
    }

    #[DataProvider('literalStringProvider')]
    public function testLiteralStringReadsBackFromItsIdAndDocblockText(string $value): void
    {
        $type = new TLiteralString($value);

        $from_id = Type::parseString($type->getId())->getSingleAtomic();
        $this->assertInstanceOf(TLiteralString::class, $from_id);
        $this->assertSame($value, $from_id->value);

        $docblock_text = $type->toNamespacedString(null, [], null, false);
        $this->assertStringNotContainsString('*/', $docblock_text);
        $this->assertStringNotContainsString("\n", $docblock_text);

        $from_docblock_text = Type::parseString($docblock_text)->getSingleAtomic();
        $this->assertInstanceOf(TLiteralString::class, $from_docblock_text);
        $this->assertSame($value, $from_docblock_text->value);
    }

    #[DataProvider('providerNamespacedGenericTypes')]
    public function testGenericTypeToNamespacedString(string $type, string $psalm_format, string $phpdoc_format): void
    {
        $parsed_type = Type::parseString($type);

        $this->assertSame($psalm_format, $parsed_type->toNamespacedString(null, [], null, false));
        $this->assertSame($phpdoc_format, $parsed_type->toNamespacedString(null, [], null, true));
        $this->assertSame($parsed_type->getId(), Type::parseString($psalm_format)->getId());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerNamespacedGenericTypes(): iterable
    {
        yield 'array' => ['array<array-key, mixed>', 'array', 'array'];
        yield 'array of a value' => ['array<int>', 'array<int>', 'int[]'];
        yield 'array of a key' => ['array<int, mixed>', 'array<int, mixed>', 'array'];
        yield 'non-empty array' => ['non-empty-array', 'non-empty-array', 'array'];
        yield 'non-empty array of a value' => ['non-empty-array<int>', 'non-empty-array<int>', 'int[]'];
        yield 'non-empty array of a key and a value' => [
            'non-empty-array<string, A|B>',
            'non-empty-array<string, A|B>',
            '(A|B)[]',
        ];
        yield 'iterable' => ['iterable<int, string>', 'iterable<int, string>', 'iterable'];
        yield 'intersection of an iterable' => [
            'iterable<int, string>&Countable',
            'iterable<int, string>&Countable',
            'iterable&Countable',
        ];
        yield 'intersection of a generic object' => ['A<int>&B<string>', 'A<int>&B<string>', 'A&B'];
        yield 'intersection of a generic object and callable-objects' => [
            'A<int>&(callable-object(int): string)&B',
            'A<int>&B&(callable-object(int):string)',
            'A&B&callable-object',
        ];
        yield 'intersection of a closure' => [
            '(Closure(int): string)&A<int>',
            '(Closure[impure](int):string)&A<int>',
            'Closure&A',
        ];
        yield 'intersection with a closure' => ['A&(Closure(): B)', 'A&(Closure[impure]():B)', 'A&Closure'];
        yield 'intersection of a closure without a signature' => ['Closure&A', 'Closure[impure]&A', 'Closure&A'];
        yield 'intersection of static and an iterable' => [
            'static&iterable<int, string>',
            'static&iterable<int, string>',
            'static&iterable',
        ];
    }

    public function testGenericWithTrailingComma(): void
    {
        $this->assertSame('array<int, string>', (string) Type::parseString('array<int, string,>'));
    }

    public function testNestedGenericsWithTrailingCommas(): void
    {
        $this->assertSame(
            'array<int, array<string, bool>>',
            (string) Type::parseString('array<int, array<string, bool,>,>'),
        );
    }

    public function testGenericWithTrailingCommaBeforeALaterGeneric(): void
    {
        $this->assertSame(
            'array<int|string, int|string>',
            (string) Type::parseString('array<int, string,>|array<string, int,>'),
        );
    }

    public function testGenericWithOnlyAComma(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array<,>');
    }

    public function testArrayWithoutClosingBracket(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array<int, int');
    }

    public function testArrayWithSingleArg(): void
    {
        $this->assertSame('array<array-key, int>', (string) Type::parseString('array<int>'));
    }

    public function testArrayWithNestedSingleArg(): void
    {
        $this->assertSame('array<array-key, array<array-key, int>>', (string) Type::parseString('array<array<int>>'));
    }

    public function testArrayWithUnion(): void
    {
        $this->assertSame('array<int|string, string>', (string) Type::parseString('array<int|string, string>'));
    }

    public function testNonEmptyArray(): void
    {
        $this->assertSame('non-empty-array<array-key, int>', (string) Type::parseString('non-empty-array<int>'));
    }

    public function testGeneric(): void
    {
        $this->assertSame('B<int>', (string) Type::parseString('B<int>'));
    }

    public function testGenericWithInlineCovariant(): void
    {
        $this->assertSame('B<covariant int>', (string) Type::parseString('B<covariant int>'));
    }

    public function testGenericWithInlineContravariant(): void
    {
        $this->assertSame('B<contravariant int>', (string) Type::parseString('B<contravariant int>'));
    }

    public function testGenericWithMultipleInlineVariance(): void
    {
        $this->assertSame(
            'B<covariant int, contravariant string>',
            (string) Type::parseString('B<covariant int, contravariant string>'),
        );
    }

    public function testGenericWithInlineVarianceAndUnion(): void
    {
        $this->assertSame('B<covariant int|string>', (string) Type::parseString('B<covariant int|string>'));
    }

    public function testGenericWithInlineInvariantIsThePlainArgument(): void
    {
        $this->assertSame('B<int|string>', (string) Type::parseString('B<invariant int|string>'));
        $this->assertSame('B<int, covariant string>', (string) Type::parseString('B<invariant int, covariant string>'));
        $this->assertSame('list<int>', (string) Type::parseString('list<invariant int>'));
    }

    public function testInlineVarianceIsPartOfTheType(): void
    {
        $covariant = Type::parseString('B<covariant int>');

        $this->assertFalse($covariant->equals(Type::parseString('B<int>')));
        $this->assertFalse($covariant->equals(Type::parseString('B<contravariant int>')));
        $this->assertTrue($covariant->equals(Type::parseString('B<covariant int>')));
    }

    public function testIntersection(): void
    {
        $this->assertSame('I1&I2&I3', (string) Type::parseString('I1&I2&I3'));
    }

    public function testParenthesizedIntersectionAsFirstOperand(): void
    {
        $this->assertSame('A&B&C', (string) Type::parseString('(A&B)&C'));
        $this->assertSame('A&B&C', (string) Type::parseString('A&(B&C)'));
        $this->assertSame('A&B&C&D', (string) Type::parseString('(A&B)&(C&D)'));
        $this->assertSame('A&B&C&D', (string) Type::parseString('((A&B)&C)&D'));
        $this->assertSame('A&B&C&D', (string) Type::parseString('(A&B)&C&D'));
        $this->assertSame('A&B&C&D', (string) Type::parseString('A&B&(C&D)'));
    }

    public function testParenthesizedIntersectionWithUnion(): void
    {
        $this->assertSame('A&B&C|D', (string) Type::parseString('(A&B)&C|D'));
        $this->assertSame('A&B&C|D', (string) Type::parseString('D|(A&B)&C'));
        $this->assertSame('A&B&C|A&B&D', (string) Type::parseString('(A&B)&(C|D)'));
        $this->assertSame('A&B&D|C&D', (string) Type::parseString('((A&B)|C)&D'));
        $this->assertSame('A|B|C', (string) Type::parseString('(A|B)|C'));
    }

    public function testParenthesizedIntersectionInGenericAndCallable(): void
    {
        $this->assertSame('list<A&B&C>', (string) Type::parseString('list<(A&B)&C>'));
        $this->assertSame('callable[impure](A&B&C):void', (string) Type::parseString('callable((A&B)&C): void'));
    }

    public function testParenthesizedIntersectionWithTemplate(): void
    {
        $this->assertSame(
            '(T:fn-foo as mixed)&A&B',
            (string) Type::parseString('(T&A)&B', null, ['T' => ['fn-foo' => Type::getMixed()]]),
        );
    }

    public function testParenthesizedIntersectionWithIterableAndCallable(): void
    {
        $this->assertSame('A&B&iterable<mixed, int>', (string) Type::parseString('(A&B)&iterable<int>'));
        $this->assertSame('A&B&(callable-object():void)', (string) Type::parseString('(A&B)&callable(): void'));
    }

    public function testParenthesizedIntersectionWithArrayStaysInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Intersection types must be all objects');
        Type::parseString('(A&B)&C[]');
    }

    public function testIntersectionOrNull(): void
    {
        $this->assertSame('I1&I2|null', (string) Type::parseString('I1&I2|null'));
    }

    public function testNullOrIntersection(): void
    {
        $this->assertSame('I1&I2|null', (string) Type::parseString('null|I1&I2'));
    }

    public function testIteratorAndTraversable(): void
    {
        $this->assertSame('Iterator<mixed, int>&Traversable', (string) Type::parseString('Iterator<int>&Traversable'));
    }

    public function testStaticAndStatic(): void
    {
        $this->assertSame('static', (string) Type::parseString('static&static'));
    }

    public function testTraversableAndIteratorOrNull(): void
    {
        $this->assertSame(
            'Traversable&Iterator<mixed, int>|null',
            (string) Type::parseString('Traversable&Iterator<int>|null'),
        );
    }

    public function testIteratorAndTraversableOrNull(): void
    {
        $this->assertSame(
            'Iterator<mixed, int>&Traversable|null',
            (string) Type::parseString('Iterator<mixed, int>&Traversable|null'),
        );
    }

    public function testUnsealedArray(): void
    {
        $this->assertSame('array{a: int, ...<string, string>}', Type::parseString('array{a: int, ...<string, string>}')->getId());
    }

    public function testUnsealedList(): void
    {
        $this->assertSame('list{int, ...<string>}', Type::parseString('list{int, ...<string>}')->getId());
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerNonEmptyShape(): iterable
    {
        yield 'unsealed shape with only optional keys' => [
            'non-empty-array{a?: int, ...<string, string>}',
            'non-empty-array{a?: int, ...<string, string>}',
        ];
        yield 'sealed shape with several optional keys' => [
            'non-empty-array{a?: int, b?: string}',
            'non-empty-array{a?: int, b?: string}',
        ];
        yield 'sealed shape with one optional key' => ['non-empty-array{a?: int}', 'array{a: int}'];
        yield 'shape with a required key' => [
            'non-empty-array{a: int, b?: int, ...}',
            'array{a: int, b?: int, ...<array-key, mixed>}',
        ];
        yield 'list shape' => ['non-empty-list{0?: int, 1?: string}', 'list{0: int, 1?: string}'];
        yield 'unsealed shape without keys' => ['non-empty-array{...<string, int>}', 'non-empty-array<string, int>'];
        yield 'unsealed list shape without keys' => ['non-empty-list{...<int>}', 'non-empty-list<int>'];
    }

    #[DataProvider('providerNonEmptyShape')]
    public function testNonEmptyShape(string $type, string $id): void
    {
        $this->assertSame($id, Type::parseString($type)->getId());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerEmptyNonEmptyShape(): iterable
    {
        yield 'array shape without keys' => ['non-empty-array{}'];
        yield 'list shape without keys' => ['non-empty-list{}'];
        yield 'shape whose only key is never' => ['non-empty-array{a?: never}'];
        yield 'unsealed shape whose key and fallback are never' => ['non-empty-array{a?: never, ...<string, never>}'];
    }

    #[DataProvider('providerEmptyNonEmptyShape')]
    public function testEmptyNonEmptyShapeIsRejected(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('A non-empty shape cannot be empty');

        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerTypeAfterTheEllipsisOfAShape(): iterable
    {
        yield 'generic array' => ['array{a: int, ...array<string, string>}'];
        yield 'scalar' => ['array{a: int, ...int}'];
        yield 'list in an array shape' => ['array{a: int, ...list<int>}'];
        yield 'list in a list shape' => ['list{int, ...list<string>}'];
    }

    #[DataProvider('providerTypeAfterTheEllipsisOfAShape')]
    public function testTypeAfterTheEllipsisOfAShapeIsRejected(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Unexpected type after ...');

        Type::parseString($type);
    }

    public function testUnsealedListComplex(): void
    {
        $this->assertSame('list{array{a: 123}, ...<123>}', Type::parseString('list{0: array{a: 123}, ...<123>}')->getId());
    }

    public function testIntersectionAfterGeneric(): void
    {
        $this->assertSame('Countable&iterable<mixed, int>&I', (string) Type::parseString('Countable&iterable<int>&I'));
    }

    public function testIntersectionOfIterables(): void
    {
        $this->assertSame('iterable<mixed, A>&iterable<mixed, B>', (string) Type::parseString('iterable<A>&iterable<B>'));
    }

    public function testIntersectionOfTKeyedArray(): void
    {
        $this->assertSame('array{a: int, b: int}', (string) Type::parseString('array{a: int}&array{b: int}'));
    }

    public function testIntersectionOfTwoDifferentArrays(): void
    {
        $this->assertSame('array{a: int, ...<string, int>}', Type::parseString('array{a: int}&array<string, int>')->getId());
    }

    public function testIntersectionOfTwoDifferentArraysReversed(): void
    {
        $this->assertSame('array{a: int, ...<string, int>}', Type::parseString('array<string, int>&array{a: int}')->getId());
    }

    #[DataProvider('providerIntersectionOfArrays')]
    public function testIntersectionOfArrays(string $type, string $expected): void
    {
        $this->assertSame($expected, Type::parseString($type)->getId());
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerIntersectionOfArrays(): iterable
    {
        yield 'lists' => ['list<int>&non-empty-list<int>', 'non-empty-list<int>'];
        yield 'same lists' => ['list<int>&list<int>', 'list<int>'];
        yield 'lists of different values' => ['list<int|string>&list<int>', 'list<int>'];
        yield 'list and non-empty array' => ['list<int>&non-empty-array<int>', 'non-empty-list<int>'];
        yield 'non-empty array and list' => ['non-empty-array<int>&list<int>', 'non-empty-list<int>'];
        yield 'list and non-empty array of narrower values' => [
            'list<int|string>&non-empty-array<int>',
            'non-empty-list<int>',
        ];
        yield 'mixed list and non-empty array' => ['list<mixed>&non-empty-array<int>', 'non-empty-list<int>'];
        yield 'array and list of wider values' => ['array<int>&list<int|string>', 'list<int>'];
        yield 'list and array of other values' => ['list<int>&array<string>', 'array<never, never>'];
        yield 'list shapes' => ['list{int, int}&list{0: int, 1: int, 2?: int}', 'list{0: int, 1: int, 2?: int}'];
        yield 'list and shape of its first item' => ['list<int>&array{0: int}', 'non-empty-list<int>'];
        yield 'list and shape without its first item' => [
            'list<int>&array{1: int}',
            'array{0?: int, 1: int, ...<int<0, max>, int>}',
        ];
        yield 'open shape and sealed shape' => [
            'array{a: int, ...<string, string>}&array{b: int}',
            'array{a: int, b: int, ...<string, string>}',
        ];
        yield 'open shapes' => [
            'array{a: int, ...<string, int|string>}&array{b: int, ...<array-key, string>}',
            'array{a: int, b: int, ...<string, string>}',
        ];
        yield 'open shapes without a common other key' => [
            'array{a: int, ...<string, int>}&array{b: int, ...<string, string>}&array{c: int, ...<string, string>}',
            'array{a: int, b: int, c: int}',
        ];
        yield 'open shapes whose other values have no known intersection' => [
            'array{a: int, ...<string, int>}&array{b: int, ...<string, A::B>}',
            'array{a: int, b: int, ...<string, int>}',
        ];
        yield 'shapes around a generic array' => [
            'array{a: int}&array<string, int>&array{b: int}',
            'array{a: int, b: int, ...<string, int>}',
        ];
        yield 'shape between generic arrays' => [
            'array<string, int|string>&array{a: int}&array<array-key, int>',
            'array{a: int, ...<string, int>}',
        ];
        yield 'class-string key' => ['array{A::class: int}&array{b: int}', 'array{A::class: int, b: int}'];
    }

    public function testIntersectionOfAListAndANonEmptyArrayWithOtherKeys(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('list<int>&non-empty-array<string, int>');
    }

    public function testIntersectionOfObjects(): void
    {
        $this->assertSame('object', Type::parseString('object&object')->getId());
        $this->assertSame('static', Type::parseString('object&static')->getId());
        $this->assertSame('static&object{a:int}', Type::parseString('object{a: int}&static')->getId());
        $this->assertSame('static&object{a:int}', Type::parseString('static&object{a: int}')->getId());
        $this->assertSame('static&callable-object', Type::parseString('callable-object&static')->getId());
    }

    public function testIntersectionOfAGenericArrayAndAShapeWithAKeyItDoesNotAllow(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('array<int, string>&array{user_id: int}');
    }

    public function testIntersectionOfAGenericArrayAndAShapeWithAValueItDoesNotAllow(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('array<string, string>&array{id: int}');
    }

    public function testIntersectionOfAGenericListAndAShapeWithAStringKey(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('list<int>&array{user_id: int}');
    }

    public function testIntersectionOfAGenericListAndAShapeWithAStringKeyReversed(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('array{user_id: int}&list<int>');
    }

    public function testIntersectionOfTKeyedArrayWithMergedProperties(): void
    {
        $this->assertSame('array{a: int}', (string) Type::parseString('array{a: int}&array{a: mixed}'));
        $this->assertSame(
            'array{a: non-empty-mixed}',
            (string) Type::parseString('array{a: mixed}&array{a: non-empty-mixed}'),
        );
    }

    public function testIntersectionOfTKeyedArrayWithPossiblyUndefinedMergedProperties(): void
    {
        $this->assertSame('array{a: int}', (string) Type::parseString('array{a: int}&array{a?: int}'));
    }


    public function testIntersectionOfIntranges(): void
    {
        $this->assertSame('array{a: int<3, 4>}', (string) Type::parseString('array{a: int<2, 4>}&array{a: int<3, 6>}'));
        $this->assertSame('array{a: 4}', Type::parseString('array{a: 4}&array{a: int<3, 6>}')->getId(true));
    }

    public function testIntersectionOfTKeyedArrayWithConflictingProperties(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: string}&array{a: int}');
    }

    public function testIntersectionOfTwoRegularArrays(): void
    {
        $this->assertSame(
            'array<string, string>',
            Type::parseString('string[]&array<string, string>')->getId(),
        );
    }

    public function testUnionOfIntersectionOfTKeyedArray(): void
    {
        $this->assertSame('array{a: int}|array{a: string, b: int}', (string) Type::parseString('array{a: int}|array{a: string}&array{b: int}'));
        $this->assertSame('array{a: int}|array{a: string, b: int}', (string) Type::parseString('array{b: int}&array{a: string}|array{a: int}'));
    }

    public function testIntersectionOfUnionOfTKeyedArray(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: int}&array{a: string}|array{b: int}');
    }

    public function testIntersectionOfTKeyedArrayAndObject(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: int}&T1');
    }

    public function testIntersectionOfNonEmptyStringAndLowercaseString(): void
    {
        $this->assertSame(
            'non-empty-lowercase-string',
            Type::parseString('non-empty-string&lowercase-string')->getId(),
        );
    }

    public function testIntersectionOfLowercaseStringAndNonEmptyString(): void
    {
        $this->assertSame(
            'non-empty-lowercase-string',
            Type::parseString('lowercase-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyStringAndLiteralString(): void
    {
        $this->assertSame(
            'non-empty-literal-string',
            Type::parseString('non-empty-string&literal-string')->getId(),
        );
    }

    public function testIntersectionOfLiteralStringAndNonEmptyString(): void
    {
        $this->assertSame(
            'non-empty-literal-string',
            Type::parseString('literal-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfSameNonEmptyString(): void
    {
        $this->assertSame(
            'non-empty-string',
            Type::parseString('non-empty-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyLowercaseStringAndNonEmptyString(): void
    {
        $this->assertSame(
            'non-empty-lowercase-string',
            Type::parseString('non-empty-lowercase-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyLowercaseStringAndLowercaseString(): void
    {
        $this->assertSame(
            'non-empty-lowercase-string',
            Type::parseString('non-empty-lowercase-string&lowercase-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyLiteralStringAndNonEmptyString(): void
    {
        $this->assertSame(
            'non-empty-literal-string',
            Type::parseString('non-empty-literal-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyStringAndNonFalsyString(): void
    {
        $this->assertSame(
            'non-falsy-string',
            Type::parseString('non-empty-string&non-falsy-string')->getId(),
        );
    }

    public function testIntersectionOfNumericStringAndNonEmptyString(): void
    {
        $this->assertSame(
            'numeric-string',
            Type::parseString('numeric-string&non-empty-string')->getId(),
        );
    }

    public function testIntersectionOfStringPseudoTypeAndNonStringRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('non-empty-string&int');
    }

    public function testIntersectionOfNumericStringAndLowercaseString(): void
    {
        $this->assertSame(
            'lowercase-string&numeric-string',
            Type::parseString('numeric-string&lowercase-string')->getId(),
        );
        $this->assertSame(
            'lowercase-string&numeric-string',
            Type::parseString('lowercase-string&non-empty-string&numeric-string')->getId(),
        );
        $this->assertSame(
            'lowercase-string&numeric-string',
            Type::parseString('lowercase-string&numeric-string')->getId(),
        );
    }

    public function testIntersectionOfNumericStringAndNonFalsyString(): void
    {
        $this->assertSame(
            'non-falsy-string&numeric-string',
            Type::parseString('numeric-string&non-falsy-string')->getId(),
        );
        $this->assertSame(
            'non-falsy-string&numeric-string',
            Type::parseString('non-falsy-string&numeric-string')->getId(),
        );
        $this->assertSame(
            'lowercase-string&non-falsy-string&numeric-string',
            Type::parseString('numeric-string&non-falsy-string&lowercase-string')->getId(),
        );
        $this->assertSame(
            'lowercase-string&non-falsy-string&numeric-string',
            Type::parseString('lowercase-string&non-falsy-string&numeric-string')->getId(),
        );
    }

    public function testIntersectionOfLiteralStringsAndStringType(): void
    {
        $this->assertSame("'0'|'1'", Type::parseString("('0'|'1'|'x')&numeric-string")->getId());
        $this->assertSame("'1'", Type::parseString("('0'|'1'|'x')&non-falsy-string&numeric-string")->getId());
        $this->assertSame("'a'", Type::parseString("(''|'a'|'B')&lowercase-string&non-falsy-string")->getId());
        $this->assertSame("'1e3'", Type::parseString("('1e3'|'1E3')&lowercase-string&numeric-string")->getId());
    }

    public function testIntersectionOfLiteralStringAndNonFalsyString(): void
    {
        foreach ([
            'literal-string&non-falsy-string',
            'non-falsy-string&literal-string',
            'non-empty-literal-string&non-falsy-string',
            'literal-string&non-empty-string&non-falsy-string',
        ] as $type) {
            $this->assertSame('literal-string&non-falsy-string', Type::parseString($type)->getId(), $type);
        }

        $this->assertSame("'a'", Type::parseString("(''|'0'|'a')&literal-string&non-falsy-string")->getId());
    }

    public function testIntersectionOfLiteralStringAndLowercaseStringRejected(): void
    {
        $this->expectExceptionMessage('Psalm has no type for the intersection of literal-string and lowercase-string');
        Type::parseString('literal-string&lowercase-string');
    }

    public function testIntersectionOfObjectAndScalarRejected(): void
    {
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('stdClass&int');
    }

    public function testIntersectionOfClassConstantReferences(): void
    {
        $this->assertSame('value-of<Foo::BAR>&int', Type::parseString('value-of<Foo::BAR>&int')->getId());
        $this->assertSame('key-of<Foo::BAR>&string', Type::parseString('key-of<Foo::BAR>&string')->getId());
        $this->assertSame(
            'int-mask-of<class-constant(Foo::*)>&(0|1|2|3)',
            Type::parseString('int-mask-of<Foo::*>&int-mask<1, 2>')->getId(),
        );
        $this->assertSame('(Foo::A|Foo::B)&int<2, 5>', Type::parseString('(Foo::A|Foo::B)&int<2, 5>')->getId());
    }

    public function testIntersectionOfShapesKeptApartIsParenthesized(): void
    {
        $this->assertNotSame(
            Type::parseString('array{a: int}|(array{b: string}&Foo::BAR)')->getId(),
            Type::parseString('(array{a: int}|array{b: string})&Foo::BAR')->getId(),
        );
        $this->assertSame(
            '(array{a: int}|array{b: string})&Foo::BAR',
            Type::parseString('(array{a: int}|array{b: string})&Foo::BAR')->getId(),
        );
    }

    public function testIntersectionInConditionalBranch(): void
    {
        $this->assertSame(
            '(T is int ? lowercase-string&numeric-string : string)',
            Type::parseString(
                '(T is int ? lowercase-string&non-empty-string&numeric-string : string)',
                null,
                ['T' => ['' => Type::getMixed()]],
            )->getId(),
        );
    }

    public function testIntersectionOfNonFalsyStringAndLowercaseString(): void
    {
        $this->assertSame(
            'lowercase-string&non-falsy-string',
            Type::parseString('lowercase-string&non-falsy-string')->getId(),
        );
        $this->assertSame(
            'lowercase-string&non-falsy-string',
            Type::parseString('non-empty-lowercase-string&non-falsy-string')->getId(),
        );
    }

    public function testIntersectionOfNonEmptyStringAndCallableStringRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable-string&lowercase-string');
    }

    public function testIntersectionOfStringAndCallable(): void
    {
        $this->assertSame('callable-string', Type::parseString('string&callable')->getId());
    }

    public function testIntersectionOfStringAndCallableWithSignatureRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('string&(callable(string): string)');
    }

    public function testIntersectionOfNumericAndString(): void
    {
        $this->assertSame('numeric-string', Type::parseString('numeric&string')->getId());
    }

    public function testIntersectionOfClassStringsKeepsTheirKind(): void
    {
        $this->assertSame(
            'interface-string<Countable>',
            Type::parseString('interface-string&class-string<Countable>')->getId(),
        );
        $this->assertSame('enum-string<UnitEnum>', Type::parseString('class-string<UnitEnum>&enum-string')->getId());
        $this->assertSame('interface-string', Type::parseString('class-string&interface-string')->getId());
    }

    public function testIntersectionOfAnInterfaceStringAndAnEnumStringRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('interface-string<UnitEnum>&enum-string<UnitEnum>');
    }

    public function testIntersectionOfAnEnumStringAndAnInterfaceStringRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('enum-string&interface-string');
    }

    public function testIntersectionOfScalarsContainingEachOther(): void
    {
        $this->assertSame('int', Type::parseString('array-key&int')->getId());
        $this->assertSame('string', Type::parseString('array-key&string')->getId());
        $this->assertSame('bool', Type::parseString('scalar&bool')->getId());
        $this->assertSame('int', Type::parseString('numeric&int')->getId());
        $this->assertSame('int|numeric-string', Type::parseString('numeric&array-key')->getId());
    }

    public function testIntersectionOfScalarIntRanges(): void
    {
        $this->assertSame('int<1, 5>', Type::parseString('int<0, max>&int<1, 5>')->getId());
    }

    public function testIntersectionOfIntMasks(): void
    {
        $this->assertSame('0|2', Type::parseString('int-mask<1, 2>&int-mask<2, 4>')->getId());
        $this->assertSame('0|1|2|3', Type::parseString('int&int-mask<1, 2>')->getId());
    }

    public function testIntersectionOfDisjointIntRangesRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('int<0, 5>&int<6, 10>');
    }

    public function testIntersectionOfLiteralStringNotContainedRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('"Abc"&lowercase-string');
    }

    public function testIntersectionOfTemplateAndStringRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('T&lowercase-string', null, ['T' => ['fn-foo' => Type::getString()]]);
    }

    public function testIntersectionOfGenericArrays(): void
    {
        $this->assertSame(
            'array<string, int<0, max>>',
            Type::parseString('array<string, int>&array<array-key, int<0, max>>')->getId(),
        );
    }

    public function testIntersectionOfUnions(): void
    {
        $this->assertSame('A&C|B&C', Type::parseString('(A|B)&C')->getId());
    }

    public function testIntersectionOfConditionalTypes(): void
    {
        $this->assertSame(
            '(T is int ? (T is string ? lowercase-string&non-falsy-string : lowercase-string&non-falsy-string)'
                . ' : (T is string ? non-falsy-string : non-falsy-string))',
            Type::parseString(
                '(T is int ? lowercase-string : string)&non-falsy-string&(T is string ? non-empty-string : string)',
                null,
                ['T' => ['' => Type::getMixed()]],
            )->getId(),
        );
    }

    public function testIntersectionOfConditionalTypeWithEmptyBranch(): void
    {
        $this->assertSame(
            '(T is int ? non-falsy-string : never)',
            Type::parseString(
                '(T is int ? string : int)&non-falsy-string',
                null,
                ['T' => ['' => Type::getMixed()]],
            )->getId(),
        );
    }

    public function testGlobalConstantWildcard(): void
    {
        $this->assertSame('-1|PHP_URL_*', Type::parseString('-1|PHP_URL_*')->getId());
    }

    public function testIntersectionOfGlobalConstantWildcard(): void
    {
        $this->assertSame('PHP_URL_*&int<0, 2>', Type::parseString('PHP_URL_*&int<0, 2>')->getId());
    }

    public function testDecimalIntString(): void
    {
        $this->assertSame('decimal-int-string', Type::parseString('decimal-int-string')->getId());
        $this->assertSame('non-decimal-int-string', Type::parseString('non-decimal-int-string')->getId());
    }

    public function testIntersectionOfDecimalIntStringAndStringTypes(): void
    {
        $this->assertSame('decimal-int-string', Type::parseString('decimal-int-string&lowercase-string')->getId());
        $this->assertSame(
            'decimal-int-string',
            Type::parseString('lowercase-string&numeric-string&decimal-int-string')->getId(),
        );
        $this->assertSame("'5'", Type::parseString("('5'|'05'|'a')&decimal-int-string")->getId());
        $this->assertSame("'05'|'a'", Type::parseString("('5'|'05'|'a')&non-decimal-int-string")->getId());
    }

    public function testIntersectionOfDecimalIntStringAndNonDecimalIntStringRejected(): void
    {
        $this->expectExceptionMessage('No value has all the types of the intersection');
        Type::parseString('decimal-int-string&non-decimal-int-string');
    }

    public function testDecimalIntStringArrayKeyIsInt(): void
    {
        $this->assertSame('array<int, int>', Type::parseString('array<decimal-int-string, int>')->getId());
    }

    public function testNonDecimalIntStringArrayKeyIsString(): void
    {
        $this->assertSame(
            'array<non-decimal-int-string, int>',
            Type::parseString('array<non-decimal-int-string, int>')->getId(),
        );
    }

    public function testIterableContainingTKeyedArray(): void
    {
        $this->assertSame('iterable<string, list{int}>', Type::parseString('iterable<string, array{int}>')->getId());
    }

    public function testPhpDocSimpleArray(): void
    {
        $this->assertSame('array<array-key, A>', (string) Type::parseString('A[]'));
    }

    public function testPhpDocUnionArray(): void
    {
        $this->assertSame('array<array-key, A|B>', (string) Type::parseString('(A|B)[]'));
    }

    public function testPhpDocMultiDimensionalArray(): void
    {
        $this->assertSame('array<array-key, array<array-key, A>>', (string) Type::parseString('A[][]'));
    }

    public function testPhpDocMultidimensionalUnionArray(): void
    {
        $this->assertSame('array<array-key, array<array-key, A|B>>', (string) Type::parseString('(A|B)[][]'));
    }

    public function testPhpDocTKeyedArray(): void
    {
        $this->assertSame(
            'array<array-key, array{b: bool, d: string}>',
            (string) Type::parseString('array{b: bool, d: string}[]'),
        );
    }

    public function testPhpDocUnionOfArrays(): void
    {
        $this->assertSame('array<array-key, A|B>', (string) Type::parseString('A[]|B[]'));
    }

    public function testPhpDocUnionOfArraysOrObject(): void
    {
        $this->assertSame('C|array<array-key, A|B>', (string) Type::parseString('A[]|B[]|C'));
    }

    public function testPsalmOnlyAtomic(): void
    {
        $this->assertSame('class-string', (string) Type::parseString('class-string'));
    }

    public function testParameterizedClassString(): void
    {
        $this->assertSame('class-string<A>', (string) Type::parseString('class-string<A>'));
    }

    public function testParameterizedClassStringUnion(): void
    {
        $this->assertSame('class-string<A>|class-string<B>', (string) Type::parseString('class-string<A>|class-string<B>'));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function tooManyTemplateParamsProvider(): iterable
    {
        yield 'non-empty-list' => ['non-empty-list<int, string>', 'non-empty-list'];
        yield 'class-string' => ['class-string<Exception, Error>', 'class-string'];
        yield 'class-string with stars' => ['class-string<*, *>', 'class-string'];
        yield 'interface-string' => ['interface-string<Countable, Traversable>', 'interface-string'];
        yield 'enum-string' => ['enum-string<A, B>', 'enum-string'];
        yield 'int-mask-of with a union' => ['int-mask-of<1|2, 4>', 'int-mask-of'];
        yield 'int-mask-of with class constants' => ['int-mask-of<A::*, B::*>', 'int-mask-of'];
        yield 'arraylike-object' => ['arraylike-object<int, string, bool>', 'arraylike-object'];
        yield 'associative-array' => ['associative-array<int, string, bool>', 'associative-array'];
    }

    #[DataProvider('tooManyTemplateParamsProvider')]
    public function testTooManyTemplateParamsAreRejected(string $type, string $name): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Too many template parameters for ' . $name);

        Type::parseString($type);
    }

    public function testInvalidType(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array(A)');
    }

    public function testHyphenatedNameWithGenericParams(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Unrecognized type has-array-key');
        Type::parseString('has-array-key<int>');
    }

    public function testHyphenatedNameWithPurityArguments(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Unrecognized type has-array-key');
        Type::parseString('has-array-key[pure]<int>');
    }

    public function testOciClassWithGenericParams(): void
    {
        $this->assertSame('OCI-Lob<int>', (string) Type::parseString('OCI-Lob<int>'));
        $this->assertSame('OCI-Lob[pure]<int>', (string) Type::parseString('OCI-Lob[pure]<int>'));
    }


    public function testBracketInUnion(): void
    {
        Type::parseString('null|(scalar|array|object)');
    }

    public function testTKeyedArrayWithSimpleArgs(): void
    {
        $this->assertSame('array{a: int, b: string}', (string) Type::parseString('array{a: int, b: string}'));
    }

    public function testTKeyedArrayWithSpace(): void
    {
        $this->assertSame('array{\'a \': int, \'b  \': string}', (string) Type::parseString('array{\'a \': int, \'b  \': string}'));
    }

    public function testTKeyedArrayWithQuotedKeys(): void
    {
        $this->assertSame('array{\'"\': int, \'\\\'\': string}', (string) Type::parseString('array{\'"\': int, \'\\\'\': string}'));
        // `\'` is no escape in a double-quoted string: the key holds the backslash too
        $this->assertSame(
            'array{\'"\': int, \'\\\\\\\'\': string}',
            (string) Type::parseString('array{"\\"": int, "\\\'": string}'),
        );
    }

    public function testTKeyedArrayKeysRoundTrip(): void
    {
        $keys = ['"', "a\nb", "a\r\nb", "nul\0", 'Foo\\Bar', "it's", "tab\there", "\x7f", "\e\f\v", "\$x\n", "\\\n\"", "\0001", 'end\\', "end\\\n", "x\\'y", "a,b: {c}|d", "\xc3\xa9\n", '$x', '\\n'];

        foreach ($keys as $key) {
            $printed = TKeyedArray::make([$key => Type::getInt()])->getId();
            $type = Type::parseString($printed)->getSingleAtomic();

            $this->assertInstanceOf(TKeyedArray::class, $type);
            $this->assertSame([$key], array_keys($type->properties), $printed);
        }
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function endOfDocblockKeyProvider(): iterable
    {
        yield 'glob' => ['/api/*/items'];
        yield 'only the marker' => ['*/'];
        yield 'marker at the end' => ['a*/'];
        yield 'marker with backslash' => ['a\\*/b'];
        yield 'marker with dollar and quotes' => ['$x"*/\'y'];
        yield 'two markers' => ['*/*/'];
    }

    #[DataProvider('endOfDocblockKeyProvider')]
    public function testTKeyedArrayKeyWithEndOfDocblockReadsBackAndDoesNotEndTheDocblock(string $key): void
    {
        $type = TKeyedArray::make([$key => Type::getInt()]);

        foreach ([$type->getId(), $type->toNamespacedString(null, [], null, false)] as $printed) {
            $this->assertStringNotContainsString('*/', $printed);

            $from_printed = Type::parseString($printed)->getSingleAtomic();
            $this->assertInstanceOf(TKeyedArray::class, $from_printed);
            $this->assertSame([$key], array_keys($from_printed->properties), $printed);
        }
    }

    public function testTKeyedArrayWithEscapeSequencesInKeys(): void
    {
        $type = Type::parseString('array{"a\\r\\nb": int, \'c\\nd\': string}')->getSingleAtomic();

        $this->assertInstanceOf(TKeyedArray::class, $type);
        $this->assertSame(["a\r\nb", 'c\\nd'], array_keys($type->properties));
    }

    public function testTKeyedArrayWithClassConstantValueType(): void
    {
        $this->assertSame('list{A::X|A::Y, B::X}', (string) Type::parseString('list{A::X|A::Y, B::X}'));
    }

    public function testTKeyedArrayWithClassConstantKey(): void
    {
        $this->assertSame('array{self::FOO: string}', Type::parseString('array{self::FOO: string}')->getId());
        $this->assertSame(
            'array{Foo::A: int, b?: string, ...<string, int>}',
            Type::parseString('array{Foo::A: int, b?: string, ...<string, int>}')->getId(),
        );
        $this->assertSame('object{Foo::A?: int}', Type::parseString('object{Foo::A?: int}')->getId());
        $this->assertCount(2, Type::parseString('array{Foo::A: int}|array{Foo::B: int}')->getAtomicTypes());
    }

    public function testTKeyedArrayWithQuotedClassConstantKey(): void
    {
        $this->assertSame('array{\'self::FOO\': string}', (string) Type::parseString('array{"self::FOO": string}'));
    }

    public function testTKeyedArrayWithoutClosingBracket(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: int, b: string');
    }

    public function testTKeyedArrayInType(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a:[]}');
    }

    public function testObjectWithSimpleArgs(): void
    {
        $this->assertSame('object{a:int, b:string}', (string) Type::parseString('object{a:int, b:string}'));
    }

    public function testObjectWithDollarArgs(): void
    {
        $this->assertSame('object{a:int, $b:string}', (string) Type::parseString('object{a:int, $b:string}'));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function malformedTypeProvider(): iterable
    {
        yield 'union without a right side' => ['int|', 'Missing type after |'];
        yield 'intersection without a right side' => ['A&', 'Missing type after &'];
        yield 'union without a right side in parentheses' => ['(A|)', 'Missing type after |'];
        yield 'shape closed by the bracket of a generic' => ['list<array{a: int>', 'Cannot parse generic type'];
        yield 'parenthesis closed by the bracket of a generic' => ['list<(int>', 'Cannot parse generic type'];
        yield 'generic closed by the brace of a shape' => ['array{a: list<int}', 'Cannot parse array type'];
        yield 'generic closed by the bracket of an offset' => ["array{a: int}[list<'a']", 'Unexpected token ]'];
        yield 'comma in parentheses' => ['array<(int, string)>', 'Cannot parse comma in non-generic/array type'];
        yield 'unterminated purity in a union' => ['int|Closure[pure', 'Unterminated bracket'];
        yield 'variance without its argument' => ['Foo<int, covariant>', 'Cannot parse generic type'];
        yield 'type after parentheses' => ['(int)string', 'Unexpected string after a type, an operator is missing'];
        yield 'parentheses after parentheses' => ['(int)(string)', 'Unrecognised token ('];
        yield 'array suffix after an operator' => ['int|[]', 'Unexpected token ['];
        yield 'ellipsis after a shape' => ['array{a: int}...', 'Unexpected token ...'];
        yield 'generic ellipsis after a shape' => ['array{a: int}...<int>', 'Unexpected token ...'];
        yield 'ellipsis after a callable' => ['callable(int)...', 'Unexpected token ...'];
        yield 'ellipsis in an open generic' => ['callable(array<int...)', 'Unexpected token ...'];
        yield 'return type of an open callable' => ['callable(int,: string', 'Unexpected token :'];
        yield 'union after an open shape' => ['array{a: array{b: int,|string}', 'Unexpected token |'];
        yield 'intersection after an open shape' => ['array{a: array{b: int,&Foo}', 'Unexpected token &'];
        yield 'conditional in the condition of another' => [
            '(T is U is int ? true : bool ? float : string)',
            'Unexpected token ? after a type',
        ];
        yield 'condition on a shape' => ['array<int, array{a: int} is string>', 'Unexpected token is'];
        yield 'condition without its types' => ['T is int', 'Invalid conditional, expected ? after is'];
        yield 'doubled intersection operator' => ['A&&B', 'Missing type after &'];
        yield 'nullable marker after a type' => ['int?[]', 'Unexpected token ? after a type'];
        yield 'offset after an operator' => ["int|['a']", 'Unexpected token ['];
        yield 'offset in an open generic' => ["array<['a']>", 'Unexpected token ['];
        yield 'two offsets' => ["array{a: int}['a', 'b']", "A type takes one offset in brackets, as array{a: int}['a']"];
        yield 'offset ending with a comma' => ["array{a: int}['a',]", 'Unexpected token ]'];
        yield 'unterminated offset' => ["array{a: int}['a'", 'Unterminated offset brackets'];
        yield 'offset of a class' => ["Foo['a']", 'an offset is read from a template, a type alias or an array type'];
        yield 'offset of a keyword without type arguments' => ['list[0]', 'or an array type, as list<int>[0]'];
        yield 'offset by the template of a callable' => [
            'callable<U>(U): array{a: int}[U]',
            'An indexed access cannot use the template of a callable type',
        ];
        yield 'second string literal' => ["'a''b'", "Unexpected 'b' after 'a'"];
        yield 'trailing namespace separator' => ['Foo\\', 'Invalid type'];
        yield 'doubled namespace separator' => ['Foo\\\\Bar', 'Invalid type'];
        yield '::class after a constant' => ['Foo::BAR::class', 'Unexpected token ::'];
        yield '::class after parentheses' => ['(Foo)::class', 'Unexpected token ::'];
        yield 'wildcard as a shape key' => ['array{PHP_*: int}', 'Invalid array shape key PHP_*'];
    }

    #[DataProvider('malformedTypeProvider')]
    public function testMalformedTypeIsInvalid(string $type, string $message): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage($message);
        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function wellFormedTypeProvider(): iterable
    {
        yield 'intersection before a union' => ['A&B|C', 'A&B|C'];
        yield 'nullable after a union operator' => ['A|?B', 'A|B|null'];
        yield 'nullable callable param' => ['callable(...?int): void', 'callable[impure](int|null...):void'];
        yield 'nullable type argument variance' => ['Foo<covariant ?A>', 'Foo<covariant A|null>'];
        yield 'by-reference callable param' => ['callable(int&): void', 'callable[impure](int &$_):void'];
        yield 'fully qualified name' => ['\\Foo\\Bar', 'Foo\\Bar'];
        yield 'class name constant' => ['Foo::class', 'Foo::class'];
        yield 'variable shape keys' => ['array{$a: int, $b?: int}', "array{'\$a': int, '\$b'?: int}"];
        yield 'quoted wildcard shape key' => ["array{'PHP_*': int}", "array{'PHP_*': int}"];
    }

    #[DataProvider('wellFormedTypeProvider')]
    public function testWellFormedType(string $type, string $id): void
    {
        $this->assertSame($id, Type::parseString($type)->getId());
    }

    public function testTKeyedArrayWithUnionArgs(): void
    {
        $this->assertSame(
            'array{a: int|string, b: string}',
            (string) Type::parseString('array{a: int|string, b: string}'),
        );
    }

    public function testTKeyedArrayWithGenericArgs(): void
    {
        $this->assertSame(
            'array{a: array<int, int|string>, b: string}',
            (string) Type::parseString('array{a: array<int, string|int>, b: string}'),
        );
    }

    public function testTKeyedArrayWithIntKeysAndUnionArgs(): void
    {
        $this->assertSame(
            'list{null|stdClass}',
            (string)Type::parseString('list{stdClass|null}'),
        );
    }

    public function testTKeyedArrayWithIntKeysAndGenericArgs(): void
    {
        $this->assertSame(
            'list{array<array-key, mixed>}',
            (string)Type::parseString('array{array}'),
        );

        $this->assertSame(
            'list{array<int, string>}',
            (string)Type::parseString('array{array<int, string>}'),
        );
    }

    public function testTKeyedArrayOptional(): void
    {
        $this->assertSame(
            'array{a: int, b?: int}',
            (string)Type::parseString('array{a: int, b?: int}'),
        );
    }

    public function testTKeyedArrayNotSealed(): void
    {
        $this->assertSame(
            'array{a: int, ...<array-key, mixed>}',
            (string)Type::parseString('array{a: int, ...}'),
        );
    }

    public function testTKeyedList(): void
    {
        $this->assertSame(
            'list{int, int, string}',
            (string)Type::parseString('list{int, int, string}'),
        );
    }

    public function testTKeyedListOptional(): void
    {
        $this->assertSame(
            'list{0: int, 1?: int, 2?: string}',
            (string)Type::parseString('list{0: int, 1?: int, 2?: string}'),
        );
    }


    public function testTKeyedArrayList(): void
    {
        $this->assertSame(
            'list{int, int, string}',
            (string)Type::parseString('array{int, int, string}'),
        );
    }


    public function testTKeyedArrayNonList(): void
    {
        $this->assertSame(
            'array{0: int, 1: int, 2: string}',
            (string)Type::parseString('array{0: int, 1: int, 2: string}'),
        );
    }


    public function testTKeyedCallableArrayNonList(): void
    {
        $this->assertSame(
            'callable-array{0: class-string, 1: string}',
            (string)Type::parseString('callable-array{0: class-string, 1: string}'),
        );
    }


    public function testTKeyedListNonList(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{a: 0, b: 1, c: 2}');
    }


    public function testTKeyedListNonListOptional(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{a: 0, b?: 1, c?: 2}');
    }

    public function testTKeyedListNonListOptionalWrongOrder1(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{0?: 0, 1: 1, 2: 2}');
    }

    public function testTKeyedListNonListOptionalWrongOrder2(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{0: 0, 1?: 1, 2: 2}');
    }


    public function testTKeyedListWrongOrder(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{1: 1, 0: 0}');
    }

    public function testTKeyedListNonListKeys(): void
    {
        $this->expectExceptionMessage('A list shape cannot describe a non-list');
        Type::parseString('list{1: 1, 2: 2}');
    }

    public function testTKeyedListNoExplicitAndImplicitKeys(): void
    {
        $this->expectExceptionMessage('Cannot mix explicit and implicit keys');
        Type::parseString('list{0: 0, 1}');
    }

    public function testTKeyedArrayNoExplicitAndImplicitKeys(): void
    {
        $this->expectExceptionMessage('Cannot mix explicit and implicit keys');
        Type::parseString('array{0, test: 1}');
    }

    public function testTKeyedArrayNoDuplicateKeys(): void
    {
        $this->expectExceptionMessage('Duplicate key a detected');
        Type::parseString('array{a: int, a: int}');
    }

    public function testSimpleCallable(): void
    {
        $this->assertSame(
            'callable[impure](int, string):void',
            (string)Type::parseString('callable(int, string) : void'),
        );
    }

    public function testCallableWithoutClosingBracket(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(int, string');
    }

    public function testCallableWithParamNames(): void
    {
        $this->assertSame(
            'callable[impure](int, string):void',
            (string)Type::parseString('callable(int $foo, string $bar) : void'),
        );
    }

    public function testCallableWithByReferenceParam(): void
    {
        $this->assertSame(
            'callable[impure](int &$_, string, int...):void',
            (string)Type::parseString('callable(int &$foo, string $bar, int ...$baz) : void'),
        );
    }

    public function testCallableWithIntersectionByReferenceParam(): void
    {
        $this->assertSame(
            'callable[impure](A&B &$_, C &...$_):void',
            (string)Type::parseString('callable(A&B &$foo, C &...$baz) : void'),
        );
    }

    public function testCallableWithByReferenceVariadicParam(): void
    {
        $this->assertSame(
            'callable[impure](string, int &...$_):void',
            (string)Type::parseString('callable(string $bar, int &...$baz) : void'),
        );
    }

    public function testCallableWithByReferenceVariadicParamRoundTrips(): void
    {
        $id = (string)Type::parseString('Closure(int &$a, int &...$b): void');

        $this->assertSame('Closure[impure](int &$_, int &...$_):void', $id);
        $this->assertSame($id, (string)Type::parseString($id));
    }

    public function testCallableWithByReferenceVariadicParamPrintsInANamespace(): void
    {
        $this->assertSame(
            'callable[impure](string, int &...$_):void',
            Type::parseString('callable(string $bar, int &...$baz) : void')->toNamespacedString(null, [], null, false),
        );
    }

    public function testCallableWithOptionalByReferenceVariadicParamRoundTrips(): void
    {
        $closure = new Union([new TClosure([
            new FunctionLikeParameter('a', true, Type::getInt(), is_optional: false),
            new FunctionLikeParameter('b', true, Type::parseString('int|string'), is_variadic: true),
        ], Type::getVoid())]);

        $expected = 'Closure[impure](int &$_, int|string &...$_):void';
        $this->assertSame($expected, $closure->getId());
        $this->assertSame($expected, $closure->toNamespacedString(null, [], null, false));
        $this->assertSame($expected, Type::parseString($closure->toNamespacedString(null, [], null, false))->getId());
    }

    public function testCallableWithOptionalVariadicParamRoundTrips(): void
    {
        $param = new FunctionLikeParameter('a', false, Type::getString(), is_variadic: true);
        $closure = new Union([new TClosure([$param], Type::getVoid())]);

        $expected = 'Closure[impure](string...):void';
        $this->assertSame('string...', $param->getId());
        $this->assertSame($expected, $closure->getId());
        $this->assertSame($expected, $closure->toNamespacedString(null, [], null, false));
        $this->assertSame($expected, Type::parseString($closure->toNamespacedString(null, [], null, false))->getId());
    }

    public function testCallableWithOptionalParamsKeepsTheOptionalMarkerInANamespace(): void
    {
        $type = Type::parseString('callable(int=, NS\Foo &$b=, NS\Foo ...$c): NS\Bar');

        $this->assertSame('callable[impure](int=, NS\Foo &$_=, NS\Foo...):NS\Bar', $type->getId());
        $this->assertSame(
            'callable[impure](int=, Foo &$_=, Foo...):Bar',
            $type->toNamespacedString('NS', [], null, false),
        );
        $this->assertSame(
            'callable[impure](int=, \NS\Foo &$_=, \NS\Foo...):\NS\Bar',
            $type->toNamespacedString(null, [], null, false),
        );
        $this->assertSame(
            $type->getId(),
            Type::parseString($type->toNamespacedString(null, [], null, false))->getId(),
        );
    }

    public function testCallableWithASpaceAfterTheByReferenceMarkerIsTheSameAsWithout(): void
    {
        $expected = (string) Type::parseString('callable(I1 &$x):void');

        $this->assertSame('callable[impure](I1 &$_):void', $expected);
        $this->assertSame($expected, (string) Type::parseString('callable(I1 & $x):void'));
        $this->assertSame(
            (string) Type::parseString('callable(I1 &...$x):void'),
            (string) Type::parseString('callable(I1 & ...$x):void'),
        );
    }

    public function testCallableWithAnArrayShorthandByReferenceParam(): void
    {
        $this->assertSame(
            (string) Type::parseString('callable(array<int> &$x):void'),
            (string) Type::parseString('callable(int[] &$x):void'),
        );
    }

    public function testArrayShorthandIsNotCalled(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('int[](string $x)');
    }

    public function testCallableParamWithAByReferenceMarkerInAnUnclosedGeneric(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(array<int &$x>):void');
    }

    public function testCallableParamWithAByReferenceMarkerInAnUnclosedShape(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(array{a: int &$x}):void');
    }

    public function testCallableWithByReferenceOptionalParam(): void
    {
        $this->assertSame(
            'callable[impure](int &$_=):void',
            (string)Type::parseString('callable(int &$foo=) : void'),
        );
    }

    public function testCallableWithOptionalParamNamedBeforeTheEquals(): void
    {
        $this->assertSame(
            'callable[impure](int=):void',
            (string)Type::parseString('callable(int $foo=) : void'),
        );
    }

    public function testCallableWithOptionalParamFollowedByWhitespace(): void
    {
        $this->assertSame(
            'callable[impure](int=):void',
            (string)Type::parseString("callable(int \$a=\t): void"),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function callableObjectProvider(): iterable
    {
        yield 'signature' => ['callable-object(int):void', 'callable-object(int):void', 'callable-object(int):void'];
        yield 'classes' => [
            'callable-object(NS\Foo, int...): NS\Bar',
            'callable-object(NS\Foo, int...):NS\Bar',
            'callable-object(Foo, int...):Bar',
        ];
        yield 'in a union' => [
            'callable-object(int):void|callable-string',
            'callable-object(int):void|callable-string',
            'callable-object(int):void|callable-string',
        ];
        yield 'templates' => ['callable-object<T>(T):T', 'callable-object<T>(T):T', 'callable-object<T>(T):T'];
        yield 'purity' => [
            'callable-object[pure](NS\Foo):int',
            'callable-object[pure](NS\Foo):int',
            'callable-object[pure](Foo):int',
        ];
        yield 'impure' => ['callable-object[impure](int):int', 'callable-object(int):int', 'callable-object(int):int'];
        yield 'purity without a signature' => ['callable-object[pure]', 'callable-object[pure]', 'callable-object[pure]'];
        yield 'pure intersection without a signature' => [
            'NS\Baz&pure-callable',
            'NS\Baz&callable-object[pure]',
            'Baz&callable-object[pure]',
        ];
        yield 'intersection' => ['callable-object&NS\Baz', 'NS\Baz&callable-object', 'Baz&callable-object'];
        yield 'intersection with a signature' => [
            '(callable-object(NS\Foo):void)&NS\Baz',
            'NS\Baz&(callable-object(NS\Foo):void)',
            'Baz&(callable-object(Foo):void)',
        ];
        yield 'intersection with a signature returning a class' => [
            '(callable-object():NS\A)&NS\B',
            'NS\B&(callable-object():NS\A)',
            'B&(callable-object():A)',
        ];
    }

    #[DataProvider('callableObjectProvider')]
    public function testCallableObjectRoundTrip(string $string, string $expected_id, string $namespaced_in_ns): void
    {
        $type = Type::parseString($string);
        self::assertSame($expected_id, $type->getId());
        self::assertTrue($type->equals(Type::parseString($type->getId())), 'getId() round trip');

        $namespaced = $type->toNamespacedString(null, [], null, false);
        self::assertTrue($type->equals(Type::parseString($namespaced)), 'toNamespacedString() round trip: ' . $namespaced);
        self::assertSame($namespaced_in_ns, $type->toNamespacedString('NS', [], null, false));
    }

    public function testCallableReturningIntersection(): void
    {
        $this->assertSame(
            'callable[impure](int, string):(I1&I2)',
            (string)Type::parseString('callable(int, string) : (I1&I2)'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callableReturningIntersectionProvider(): iterable
    {
        yield 'callable' => ['callable(): (A&B)', 'callable[impure]():(A&B)'];
        yield 'closure' => ['Closure(): (A&B)', 'Closure[impure]():(A&B)'];
        yield 'callable-object' => ['callable-object(): (A&B)', 'callable-object():(A&B)'];
        yield 'nested callable' => [
            'callable(): callable(): (A&B)',
            'callable[impure]():callable[impure]():(A&B)',
        ];
        yield 'intersected callable' => [
            'callable(): ((callable(): A)&B)',
            'callable[impure]():(B&(callable-object():A))',
        ];
        yield 'unresolved types' => [
            'callable(): (value-of<Foo::BAR>&int)',
            'callable[impure]():(value-of<Foo::BAR>&int)',
        ];
        yield 'template of the callable' => ['callable<T>(T): (T&B)', 'callable[impure]<T>(T):(T&B)'];
    }

    #[DataProvider('callableReturningIntersectionProvider')]
    public function testCallableReturningIntersectionRoundTrip(string $string, string $expected): void
    {
        $type = Type::parseString($string);
        self::assertSame($expected, $type->getId());
        self::assertSame($expected, $type->toNamespacedString(null, [], null, false));
        self::assertTrue($type->equals(Type::parseString($expected)));
    }

    public function testCallableReturningIntersectionWithATemplateParsesBack(): void
    {
        $templates = ['T' => ['fn-foo' => Type::getObject()]];
        $type = Type::parseString('callable(): (T&B)', null, $templates);
        self::assertSame('callable[impure]():((T:fn-foo as object)&B)', $type->getId());

        $namespaced = $type->toNamespacedString(null, [], null, false);
        self::assertSame('callable[impure]():(T&B)', $namespaced);
        self::assertTrue($type->equals(Type::parseString($namespaced, null, $templates)));
    }

    public function testEmptyCallable(): void
    {
        $this->assertSame(
            'callable[impure]():void',
            (string)Type::parseString('callable() : void'),
        );
    }

    public function testCallableWithUnionLastType(): void
    {
        $this->assertSame(
            'callable[impure](int, int|string):void',
            (string)Type::parseString('callable(int, int|string) : void'),
        );
    }

    public function testCallableWithVariadic(): void
    {
        $this->assertSame(
            'callable[impure](int, string...):void',
            (string)Type::parseString('callable(int, string...) : void'),
        );
    }

    public function testCallableThatReturnsACallable(): void
    {
        $this->assertSame(
            'callable[impure]():callable[impure]():string',
            (string)Type::parseString('callable() : callable() : string'),
        );
    }

    public function testCallableThatReturnsACallableThatReturnsACallable(): void
    {
        $this->assertSame(
            'callable[impure]():callable[impure]():callable[impure]():string',
            (string)Type::parseString('callable() : callable() : callable() : string'),
        );
    }

    public function testCallableOrInt(): void
    {
        $this->assertSame(
            'callable[impure](string):void|int',
            (string)Type::parseString('callable(string):void|int'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callableReturnTypeEndingAtAnOperatorProvider(): iterable
    {
        yield 'nullable return type' => ['callable(): ?A|B', 'B|callable[impure]():(A|null)'];
        yield 'callable return type' => ['callable(): callable(): A|B', 'B|callable[impure]():callable[impure]():A'];
        yield 'nullable return type of a param' => [
            'callable(callable(): ?A|B): void',
            'callable[impure](B|callable[impure]():(A|null)):void',
        ];
        yield 'parenthesised union return type' => ['callable(): (?A|B)', 'callable[impure]():(A|B|null)'];
        yield 'ampersand' => ['callable(): A&B', 'B&(callable-object():A)'];
        yield 'ampersand, then a bar' => ['callable(): A&B|C', 'B&(callable-object():A)|C'];
        yield 'bar, then an ampersand' => ['callable(): C|A&B', 'A&B|callable[impure]():C'];
        yield 'ampersand after a nullable return type' => ['callable(): ?A&B', 'B&(callable-object():(A|null))'];
        yield 'ampersand after a callable return type' => [
            'callable(): callable(): A&B',
            'B&(callable-object():callable[impure]():A)',
        ];
        yield 'ampersand after a nullable callable return type' => [
            'callable(): ?callable(): A&B',
            'B&(callable-object():(callable[impure]():A|null))',
        ];
        yield 'ampersands around a callable' => ['A&callable(): B&C', 'A&C&(callable-object():B)'];
        yield 'ampersand after a nullable callable' => ['?callable(): A&B', 'B&(callable-object():A)|null'];
        yield 'ampersand after a callable in a union' => ['C|callable(): A&B', 'B&(callable-object():A)|C'];
        yield 'ampersand after a callable-object' => ['callable-object(): A&B', 'B&(callable-object():A)'];
        yield 'ampersand after a pure callable' => ['pure-callable(): A&B', 'B&(callable-object[pure]():A)'];
        yield 'ampersand after a generic callable' => ['callable<T>(T): T&B', 'B&(callable-object<T>(T):T)'];
        yield 'ampersand after a callable in a shape' => [
            'array{f: callable(): A&B, b: int}',
            'array{b: int, f: B&(callable-object():A)}',
        ];
        yield 'ampersand after a callable a template is compared with' => [
            '(T is callable(): A&B ? A : B)',
            '(T is B&(callable-object():A) ? A : B)',
        ];
        yield 'ampersand after a by-reference callable param' => [
            'callable(callable(): A&B &$x): void',
            'callable[impure](B&(callable-object():A) &$_):void',
        ];
        yield 'parenthesised intersection return type' => ['callable(): (A&B)', 'callable[impure]():(A&B)'];
        yield 'nullable intersection' => ['?A&B', 'A&B|null'];
    }

    #[DataProvider('callableReturnTypeEndingAtAnOperatorProvider')]
    public function testCallableReturnTypeEndsAtAnOperator(string $type, string $expected): void
    {
        $this->assertSame(
            $expected,
            Type::parseString($type, null, ['T' => ['' => Type::getMixed()]])->getId(),
        );
    }

    /**
     * Compared by equals(): the id of a closure leaves out the types it is intersected with
     */
    public function testClosureReturnTypeEndsAtAnAmpersand(): void
    {
        foreach (['Closure', 'Closure[pure]'] as $closure) {
            self::assertTrue(
                Type::parseString($closure . '(): A&B')->equals(Type::parseString('(' . $closure . '(): A)&B')),
                $closure,
            );
        }
    }

    public function testCallableWithGoodVariadic(): void
    {
        Type::parseString('callable(int, string...) : void');
        Type::parseString('callable(int,string...) : void');
    }

    public function testCallableWithSpreadBefore(): void
    {
        $this->assertSame(
            'callable[impure](int, string...):void',
            (string)Type::parseString('callable(int, ...string):void'),
        );
    }

    public function testConditionalTypeWithSpaces(): void
    {
        $this->assertSame(
            '(T is string ? string : int)',
            (string) Type::parseString('(T is string ? string : int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithUnion(): void
    {
        $this->assertSame(
            '(T is string|true ? int|string : int)',
            Type::parseString('(T is "hello"|true ? string|int : int)', null, ['T' => ['' => Type::getArray()]])->getId(false),
        );
    }

    public function testConditionalTypeWithTKeyedArray(): void
    {
        $this->assertSame(
            '(T is array{a: string} ? string : int)',
            (string) Type::parseString('(T is array{a: string} ? string : int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithGenericIs(): void
    {
        $this->assertSame(
            '(T is array<array-key, string> ? string : int)',
            (string) Type::parseString('(T is array<string> ? string : int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testUnionOfConditionalTypesOnATemplateAndOnATypeDependingOnIt(): void
    {
        $this->assertSame(
            "(T is string ? 'a' : 'b')|(value-of<T: as array<array-key, mixed>> is string ? 'c' : 'd')",
            Type::parseString(
                "(T is string ? 'a' : 'b')|(value-of<T> is string ? 'c' : 'd')",
                null,
                ['T' => ['' => Type::getArray()]],
            )->getId(),
        );
    }

    public function testConditionalTypeWithIntersection(): void
    {
        $this->assertSame(
            '(T is A&B ? string : int)',
            (string) Type::parseString('(T is A&B ? string : int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithNullableBranches(): void
    {
        $this->assertSame(
            '(T is string ? null|string : int|null)',
            (string) Type::parseString('(T is string ? ?string : ?int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithNullableCondition(): void
    {
        $this->assertSame(
            '(T is int|null ? A : B)',
            Type::parseString('(T is ?int ? A : B)', null, ['T' => ['' => Type::getArray()]])->getId(false),
        );
    }

    public function testConditionalTypeWithArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int> ? A : B)',
            Type::parseString('(T is int[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (int[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is int[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithNegatedArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int> ? B : A)',
            Type::parseString('(T is not int[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is not (int[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is not int[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithNestedArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, array<array-key, int>> ? A : B)',
            Type::parseString('(T is int[][] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is ((int[])[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is int[][] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithGenericArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, array<array-key, int>> ? A : B)',
            Type::parseString('(T is array<int>[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (array<int>[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is array<int>[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithArrayShorthandInUnionTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, string>|int ? A : B)',
            Type::parseString('(T is int|string[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (int|string[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is int|string[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithNullableArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int>|null ? A : B)',
            Type::parseString('(T is ?int[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (?int[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is ?int[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithArrayShorthandWithoutSpacesTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int> ? A : B)',
            Type::parseString('(T is int[]?A:B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (int[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is int[]?A:B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure](int):void ? A : B)',
            Type::parseString('(T is callable(int): void ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable(int): void) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable(int): void ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithClosureTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is Closure[impure](int):string ? A : B)',
            Type::parseString('(T is Closure(int): string ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (Closure(int): string) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is Closure(int): string ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableWithNullableReturnTypeTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure]():(int|null) ? A : B)',
            Type::parseString('(T is callable(): ?int ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable(): ?int) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable(): ?int ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableWithArrayShorthandReturnTypeTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure]():array<array-key, int> ? A : B)',
            Type::parseString('(T is callable(): int[] ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable(): int[]) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable(): int[] ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableReturningCallableTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure]():callable[impure]():int ? A : B)',
            Type::parseString('(T is callable(): callable(): int ? A : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable(): callable(): int) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable(): callable(): int ? A : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableWithoutSpacesTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure]():void ? A : B)',
            Type::parseString('(T is callable():void?A:B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable():void) ? A : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable():void?A:B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithCallableInBranchesTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is callable[impure](int):void ? callable[impure]():int : B)',
            Type::parseString('(T is callable(int): void ? callable(): int : B)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (callable(int): void) ? (callable(): int) : B)', null, $templates)->getId(false),
            Type::parseString('(T is callable(int): void ? callable(): int : B)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithNestedConditionalWithArrayShorthandAndCallableTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int> ? A : (U is callable[impure]():void ? B : C))',
            Type::parseString('(T is int[] ? A : (U is callable(): void ? B : C))', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (int[]) ? A : (U is (callable(): void) ? B : C))', null, $templates)->getId(false),
            Type::parseString('(T is int[] ? A : (U is callable(): void ? B : C))', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithUnionOfConditionalsWithArrayShorthandTarget(): void
    {
        $templates = ['T' => ['' => Type::getArray()], 'U' => ['' => Type::getArray()]];

        $this->assertSame(
            '(T is array<array-key, int> ? A : B)|(U is callable[impure]():void ? C : D)',
            Type::parseString('(T is int[] ? A : B)|(U is callable(): void ? C : D)', null, $templates)->getId(false),
        );
        $this->assertSame(
            Type::parseString('(T is (int[]) ? A : B)|(U is (callable(): void) ? C : D)', null, $templates)->getId(false),
            Type::parseString('(T is int[] ? A : B)|(U is callable(): void ? C : D)', null, $templates)->getId(false),
        );
    }

    public function testConditionalTypeWithNullableIfBranch(): void
    {
        $this->assertSame(
            '(T is int ? A|null : B)',
            Type::parseString('(T is int ? ?A : B)', null, ['T' => ['' => Type::getArray()]])->getId(false),
        );
    }

    public function testNullableAfterIntersection(): void
    {
        $this->assertSame('A&B|null', Type::parseString('?A&?B')->getId(false));
    }

    public function testNullableInsideParenthesisedUnion(): void
    {
        $this->assertSame('A|B|null', Type::parseString('(A|?B)')->getId(false));
        $this->assertSame('array<array-key, A|B|null>', Type::parseString('(A|?B)[]')->getId(false));
    }

    public function testDoubleNullable(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('??int');
    }

    public function testInvariantAsAClassNameOrShapeKey(): void
    {
        $this->assertSame('array{a: int, invariant: int}', Type::parseString('array{a: int, invariant: int}')->getId());
        $this->assertSame('B<int, invariant>', Type::parseString('B<int, invariant>')->getId());
        $this->assertSame('B<int|invariant>', Type::parseString('B<invariant|int>')->getId());
    }

    public function testVarianceKeywordsAsShapeKeys(): void
    {
        $this->assertSame('array{covariant: int}', Type::parseString('array{covariant: int}')->getId(false));
        $this->assertSame('array{contravariant?: int}', Type::parseString('array{contravariant?: int}')->getId(false));
    }

    public function testClassConstantMaskWithWildcardAtStartOrInside(): void
    {
        $this->assertSame('Foo::*_BAZ', Type::parseString('Foo::*_BAZ')->getId(false));
        $this->assertSame('Foo::B*R', Type::parseString('Foo::B*R')->getId(false));
    }

    public function testConditionalTypeWithIntersectionInIfBranch(): void
    {
        $this->assertSame(
            '(T is string ? A&B : int)',
            (string) Type::parseString('(T is string ? A&B : int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testNegatedConditionalType(): void
    {
        $this->assertSame(
            '(T is non-empty-string ? int : string)',
            Type::parseString(
                '(T is not non-empty-string ? string : int)',
                null,
                ['T' => ['' => Type::getArray()]],
            )->getId(),
        );
    }

    public function testConditionalTypeOnTypeDependingOnTemplate(): void
    {
        $this->assertSame(
            '(value-of<T: as array<array-key, mixed>> is string ? string : int)',
            (string) Type::parseString(
                '(value-of<T> is string ? string : int)',
                null,
                ['T' => ['' => Type::getArray()]],
            ),
        );
    }

    public function testNegatedConditionalTypeOnTypeDependingOnTemplate(): void
    {
        $this->assertSame(
            '(value-of<T: as array<array-key, mixed>> is string ? int : string)',
            (string) Type::parseString(
                '(value-of<T> is not string ? string : int)',
                null,
                ['T' => ['' => Type::getArray()]],
            ),
        );
    }

    public function testConditionalTypeOnTypeNotDependingOnTemplate(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('(value-of<array> is string ? string : int)', null, ['T' => ['' => Type::getArray()]]);
    }

    public function testConditionalTypeWithoutSpaces(): void
    {
        $this->assertSame(
            '(T is string ? string : int)',
            (string) Type::parseString('(T is string?string:int)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithoutTernary(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('(T is string)', null, ['T' => ['' => Type::getArray()]]);
    }

    public function testConditionalTypeWithoutIsType(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('(T is ? string : int)', null, ['T' => ['' => Type::getArray()]]);
    }

    public function testConditionalTypeWithCallableElseBool(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('(T is string ? impure-callable() : bool)', null, ['T' => ['' => Type::getArray()]]);
    }

    public function testConditionalTypeWithCallableReturningBoolElseBool(): void
    {
        $this->assertSame(
            '(T is string ? callable[impure]():bool : bool)',
            (string) Type::parseString('(T is string ? (callable() : bool) : bool)', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testConditionalTypeWithGenerics(): void
    {
        $this->assertSame(
            '(T is string ? string : array<string, string>)',
            (string) Type::parseString(
                '(T is string ? string : array<string, string>)',
                null,
                ['T' => ['' => Type::getArray()]],
            ),
        );
    }

    public function testConditionalTypeWithCallableBracketed(): void
    {
        $this->assertSame(
            '(T is string ? callable[impure](string, string):string : callable[impure](mixed...):mixed)',
            (string) Type::parseString(
                '(T is string ? (callable(string, string):string) : (callable(mixed...):mixed))',
                null,
                ['T' => ['' => Type::getArray()]],
            ),
        );
    }

    public function testConditionalTypeWithCallableNotBracketed(): void
    {
        $this->assertSame(
            '(T is string ? callable[impure](string, string):string : callable[impure](mixed...):mixed)',
            (string) Type::parseString(
                '(T is string ? callable(string, string):string : callable(mixed...):mixed)',
                null,
                ['T' => ['' => Type::getArray()]],
            ),
        );
    }

    public function testCallableWithTrailingColon(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(int):');
    }

    public function testCallableWithAnotherBadVariadic(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(int, string..) : void');
    }

    public function testCallableWithMissingVariadicType(): void
    {
        $this->assertSame(
            'callable[impure](mixed...):void',
            (string) Type::parseString('callable(...): void'),
        );
    }

    public function testCallableWithNamedOptionalParam(): void
    {
        $this->assertSame(
            'callable[impure](int, string=):void',
            (string) Type::parseString('callable(int, string= $name) : void'),
        );
    }

    public function testCallableWithNamedVariadicParamWithoutSpace(): void
    {
        $this->assertSame(
            'callable[impure](int...):void',
            (string) Type::parseString('callable(int... $rest) : void'),
        );
    }

    public function testKeyedArrayWithTrailingComma(): void
    {
        $this->assertSame(
            'array{a: int, b: string}',
            (string) Type::parseString('array{a: int, b: string,}'),
        );
    }

    public function testNestedKeyedArrayWithTrailingCommas(): void
    {
        $this->assertSame(
            'array{a: int, b?: array{c: string}}',
            (string) Type::parseString('array{a: int, b?: array{c: string,},}'),
        );
    }

    public function testListShapeWithTrailingComma(): void
    {
        $this->assertSame(
            'list{int, string}',
            (string) Type::parseString('list{int, string,}'),
        );
    }

    public function testKeyedArrayWithOnlyACommaIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{,}');
    }

    public function testNestedKeyedArrayWithTwoCommasIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: array{b: int,,}}');
    }

    public function testUnterminatedNestedKeyedArrayWithTwoCommasIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: array{b: int,,}');
    }

    public function testNestedKeyedArrayWithTwoCommasSeparatedBySpaceIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: array{b: int, ,}');
    }

    public function testUnterminatedNestedGenericWithTwoCommasIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array<string, array<int,,string>');
    }

    public function testUnterminatedNestedKeyedArrayWithTrailingCommaIsInvalid(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array{a: array{b: int,}');
    }

    public function testCallableWithVariadicAndDefault(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('callable(int, string...=) : void');
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function invalidCallableParamProvider(): iterable
    {
        yield 'default value after a named param' => ['callable(array $a = []): void'];
        yield 'scalar default value after a named param' => ['callable(int $a = 5): void'];
        yield 'default value after the optional marker and the name' => ['callable(int= $a = $b): void'];
        yield 'default value on a non-last param' => ['Closure(int $a = 5, string $b): void'];
        yield 'default value after a variadic marker and a name' => ['callable(int ...$a = 1): void'];
        yield 'name followed by a union' => ['callable(int $a | 1): void'];
        yield 'name followed by an ellipsis' => ['callable(int $a...): void'];
        yield 'name followed by another name' => ['callable(int $a $b): void'];
        yield 'name followed by a nullable marker' => ['callable(int $a?): void'];
        yield 'name followed by a conditional' => ['callable(int $a is int): void'];
        yield 'variadic marker followed by a union' => ['callable(int...|string): void'];
        yield 'variadic marker followed by array brackets' => ['callable(int...[]): void'];
        yield 'variadic marker followed by a by-reference name' => ['callable(int... &$a): void'];
        yield 'optional marker, name without a space and an index' => ['callable(int=$x[0]): void'];
        yield 'optional marker, name without a space and a union' => ['callable(int=$x|string): void'];
        yield 'variadic marker, name without a space and a conditional' => ['callable(int...$a is int): void'];
        yield 'default value after a variadic marker and a name without a space' => ['callable(int...$x=): void'];
        yield 'optional marker after a spread name' => ['callable(int ...$x=): void'];
        yield 'optional marker after a variadic marker and a name' => ['callable(int... $x=): void'];
        yield 'optional marker after a by-reference spread name' => ['callable(int &...$x=): void'];
        yield 'second optional marker after a name' => ['callable(int= $x=): void'];
        yield 'second optional marker after a name without a space' => ['callable(int=$x=): void'];
        yield 'expression as a name after a space' => ['callable(int $a+1): void'];
        yield 'expression as a name after the optional marker' => ['callable(int= $a+1): void'];
        yield 'expression as a name after the optional marker without a space' => ['callable(int=$a+1): void'];
        yield 'spread without a type followed by a union' => ['callable(...|string): void'];
        yield 'spread without a type followed by array brackets' => ['callable(...[]): void'];
        yield 'by-reference marker without a type or a name' => ['callable(&): void'];
        yield 'param without a type followed by a union' => ['callable($a|int): void'];
        yield 'param without a type with a default value' => ['callable($a = 1): void'];
        yield 'by-reference marker after a spread without a type' => ['callable(...&): void'];
        yield 'optional by-reference marker after a spread' => ['callable(...int&=): void'];
        yield 'by-reference $this without a type' => ['callable(&$this): void'];
        yield 'spread without a type after a param followed by a union' => ['callable(int, ...|string): void'];
    }

    #[DataProvider('invalidCallableParamProvider')]
    public function testInvalidCallableParam(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString($type);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callableParamMarkerProvider(): iterable
    {
        yield 'variadic' => ['callable(int...)', 'callable[impure](int...)'];
        yield 'variadic without a type' => ['callable(...)', 'callable[impure](mixed...)'];
        yield 'variadic followed by a param' => ['callable(int..., string)', 'callable[impure](int..., string)'];
        yield 'variadic after a param' => ['callable(int, ...)', 'callable[impure](int, mixed...)'];
        yield 'param without a type' => ['callable($a): void', 'callable[impure](mixed):void'];
        yield 'params without a type, the second optional' => [
            'callable($a, $b=): void',
            'callable[impure](mixed, mixed=):void',
        ];
        yield 'variadic without a type with a name' => ['callable(...$a): void', 'callable[impure](mixed...):void'];
        yield 'by-reference without a type' => ['callable(&$a): void', 'callable[impure](mixed &$_):void'];
        yield 'by-reference variadic without a type' => ['callable(&...$a): void', 'callable[impure](mixed &...$_):void'];
        yield 'params without a type after a typed one' => [
            'callable(int $a, $b, &$c, ...$d): void',
            'callable[impure](int, mixed, mixed &$_, mixed...):void',
        ];
        yield 'named variadic after a param' => ['callable(int, ...$a): void', 'callable[impure](int, mixed...):void'];
        yield 'params without a type in a nested callable' => [
            'callable(callable($a, $b): void): void',
            'callable[impure](callable[impure](mixed, mixed):void):void',
        ];
        yield '$this is a type, not a name' => ['callable($this, int, $this)', 'callable[impure](static, int, static)'];
        yield 'spread $this is a type, not a name' => ['callable(...$this)', 'callable[impure](static...)'];
        yield 'by-reference without a name' => ['callable(int&): void', 'callable[impure](int &$_):void'];
        yield 'by-reference without a name followed by a param' => [
            'callable(int&, string): void',
            'callable[impure](int &$_, string):void',
        ];
        yield 'by-reference variadic without a name' => ['callable(int&...): void', 'callable[impure](int &...$_):void'];
        yield 'by-reference variadic with a space before the name' => [
            'callable(int &... $a, int&... $b): void',
            'callable[impure](int &...$_, int &...$_):void',
        ];
        yield 'optional by-reference without a name' => ['callable(int&=): void', 'callable[impure](int &$_=):void'];
        yield 'optional by-reference with the name after the marker' => [
            'callable(int&= $a): void',
            'callable[impure](int &$_=):void',
        ];
        yield 'by-reference without a name of an intersection' => [
            'callable(A&B&): void',
            'callable[impure](A&B &$_):void',
        ];
        yield 'by-reference without a name of a callable returning a class' => [
            'callable(callable(): A&): void',
            'callable[impure](callable[impure]():A &$_):void',
        ];
        yield 'by-reference with a name of a callable returning a class' => [
            'callable(callable(): A &$x): void',
            'callable[impure](callable[impure]():A &$_):void',
        ];
        yield 'variadic closure' => ['Closure(int...)', 'Closure[impure](int...)'];
        yield 'variadic with a name' => ['callable(int... $a)', 'callable[impure](int...)'];
        yield 'variadic with a name and no space' => ['callable(int...$a): void', 'callable[impure](int...):void'];
        yield 'optional with a name and no space' => ['callable(int=$a): void', 'callable[impure](int=):void'];
        yield 'spread before the type' => ['callable(...int): void', 'callable[impure](int...):void'];
        yield 'spread before the type of a by-reference param without a name' => [
            'callable(...int&): void',
            'callable[impure](int &...$_):void',
        ];
        yield 'spread before the type of a by-reference param' => [
            'callable(...int &$a): void',
            'callable[impure](int &...$_):void',
        ];
        yield 'by-reference spread without a type and a space before the name' => [
            'callable(&... $a): void',
            'callable[impure](mixed &...$_):void',
        ];
        yield 'spread before the type in a nested callable' => [
            'callable(callable(...int)): void',
            'callable[impure](callable[impure](int...)):void',
        ];
        yield 'spread before the type after a param in a nested callable' => [
            'callable(callable(int, ...string)): void',
            'callable[impure](callable[impure](int, string...)):void',
        ];
        yield 'optional and variadic names' => [
            'callable(int=$a, string... $b): void',
            'callable[impure](int=, string...):void',
        ];
        yield 'nested variadic callable' => [
            'callable(callable(int...): void...): void',
            'callable[impure](callable[impure](int...):void...):void',
        ];
        yield 'variadic callable in a shape' => [
            'array{a: callable(int...): void}',
            'array{a: callable[impure](int...):void}',
        ];
        yield 'variadic callable as a return type' => [
            'Closure(): callable(int...)',
            'Closure[impure]():callable[impure](int...)',
        ];
    }

    #[DataProvider('callableParamMarkerProvider')]
    public function testCallableParamMarkers(string $type, string $expected): void
    {
        $this->assertSame($expected, (string) Type::parseString($type));
    }

    public function testCallableParamNamesAreKept(): void
    {
        $callable = Type::parseString('callable(int=$a, string... $b, float $c=, bool &$d): void')->getSingleAtomic();

        $this->assertInstanceOf(TCallable::class, $callable);
        $this->assertSame(
            ['a', 'b', 'c', 'd'],
            array_map(static fn(FunctionLikeParameter $param): string => $param->name, $callable->params ?? []),
        );
    }

    public function testCallableParamNamesWithoutATypeOrAfterTheByReferenceMarkerAreKept(): void
    {
        $callable = Type::parseString('callable($a, &$b, ...$c, int&= $d, ...int &$e, int&): void')->getSingleAtomic();

        $this->assertInstanceOf(TCallable::class, $callable);
        $this->assertSame(
            ['a', 'b', 'c', 'd', 'e', ''],
            array_map(static fn(FunctionLikeParameter $param): string => $param->name, $callable->params ?? []),
        );
    }

    public function testBadVariadic(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('string...');
    }

    public function testVariadicShapeOfACallable(): void
    {
        $this->assertSame(
            'callable[impure](array{a: int}...):void',
            (string) Type::parseString('callable(array{a: int}...): void'),
        );
    }

    public function testTokensKeepSpacesOnRequest(): void
    {
        $type = 'array<int, \Foo>';

        $without_spaces = TypeTokenizer::tokenize($type);
        $with_spaces = TypeTokenizer::tokenize($type, false);

        $this->assertSame('array<int,\Foo>', implode('', array_column($without_spaces, 0)));
        $this->assertSame($type, implode('', array_column($with_spaces, 0)));
        $this->assertSame($without_spaces, TypeTokenizer::tokenize($type));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function typeAfterKeywordProvider(): iterable
    {
        yield 'is' => ['(T is Foo ? int : string)', 'Foo'];
        yield 'is not' => ['(T is  not  Foo ? int : string)', 'Foo'];
        yield 'as' => ['class-string-map<T as Foo, T>', 'Foo'];
        yield 'of' => ['callable<T of Foo>(T): T', 'Foo'];
        yield 'super' => ['callable<T super Foo>(T): T', 'Foo'];
        yield 'the keyword itself' => ['(T is Foo ? int : string)', 'is'];
        yield '$this' => ['(T is $this ? int : string)', '$this'];
        yield 'literal' => ["(T is 'a' ? int : string)", "'a'"];
    }

    #[DataProvider('typeAfterKeywordProvider')]
    public function testTokenAfterKeywordHasItsOffset(string $type, string $token): void
    {
        $this->assertContains([$token, strpos($type, $token)], TypeTokenizer::tokenize($type));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function keywordWithoutTypeProvider(): iterable
    {
        yield 'at the end' => ['T is '];
        yield 'before a parameter name' => ['(T is $x ? int : string)'];
    }

    #[DataProvider('keywordWithoutTypeProvider')]
    public function testKeywordWithoutType(string $type): void
    {
        $this->expectExceptionObject(new TypeParseTreeException('Missing type after is'));
        TypeTokenizer::getFullyQualifiedTokens($type, new Aliases());
    }

    public function testBadFullStop(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('string.');
    }

    public function testFailedParseLeavesNoReferenceCycles(): void
    {
        $tokens = TypeTokenizer::tokenize('array{a: int, b}}');
        gc_collect_cycles();

        try {
            (new ParseTreeCreator($tokens))->create();
            $this->fail('The type should not parse');
        } catch (TypeParseTreeException) {
        }

        $this->assertSame(0, gc_collect_cycles());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function typeWithNodesOutsideOfTheChildrenProvider(): iterable
    {
        yield 'conditional' => ['(T is array<int, string> ? int : string)'];
        yield 'conditional on a generic' => ['(value-of<T> is string ? int : string)'];
        yield 'purity of a callable' => ['list<Closure[pure](int): string>'];
        yield 'purity and templates of a callable' => ['list<Closure[pure]<T>(T): T>'];
    }

    #[DataProvider('typeWithNodesOutsideOfTheChildrenProvider')]
    public function testParsedTypeLeavesNoReferenceCycles(string $type): void
    {
        $tokens = TypeTokenizer::tokenize($type);
        gc_collect_cycles();

        (new ParseTreeCreator($tokens))->create();

        $this->assertSame(0, gc_collect_cycles());
    }

    public function testBadSemicolon(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('string;');
    }

    public function testBadGenericString(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('string<T>');
    }

    public function testBadAmpersand(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('&array');
    }

    public function testBadColon(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString(':array');
    }

    public function testBadBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('max(a)');
    }

    public function testMoreBadBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('max(a):void');
    }

    public function testGeneratorWithWBadBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('Generator{string, A}');
    }

    public function testBadEquals(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('=array');
    }

    public function testBadBar(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('|array');
    }

    public function testBadColonDash(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array|string:-');
    }

    public function testDoubleBar(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('PDO||Closure|numeric');
    }

    public function testCallableWithDefault(): void
    {
        $this->assertSame(
            'callable[impure](int, string=):void',
            (string)Type::parseString('callable(int, string=) : void'),
        );
    }

    public function testNestedCallable(): void
    {
        $this->assertSame(
            'callable[impure](callable[impure](A):B):C',
            (string)Type::parseString('callable(callable(A):B):C'),
        );
    }

    public function testCallableWithoutReturn(): void
    {
        $this->assertSame(
            'callable[impure](int, string)',
            (string)Type::parseString('callable(int, string)'),
        );
    }

    public function testCombineLiteralStringWithClassString(): void
    {
        $this->assertSame(
            "'array'|class-string",
            Type::parseString('"array"|class-string')->getId(),
        );
    }

    public function testCombineLiteralClassStringWithClassString(): void
    {
        $this->assertSame(
            'class-string',
            Type::parseString('A::class|class-string')->getId(),
        );
    }

    public function testKeyOfClassConstant(): void
    {
        $this->assertSame(
            'key-of<Foo\Baz::BAR>',
            (string)Type::parseString('key-of<Foo\Baz::BAR>'),
        );
    }

    public function testKeyOfTemplate(): void
    {
        $this->assertSame(
            'key-of<T>',
            Type::parseString('key-of<T>', null, ['T' => ['' => Type::getArray()]])->getId(false),
        );
    }

    public function testKeyOfGenericObjectReadsLiteralArgumentsAsTheirType(): void
    {
        $this->assertSame(
            'Foo<int|string>',
            Type::parseString('Foo<5|6|"a"|"b"|non-empty-string>')->getSingleAtomic()->getKey(),
        );
        $this->assertSame(
            'Foo<float, array>&Bar<5>',
            Type::parseString('Foo<1.5|2.5, array{a: int}>&Bar<5>')->getSingleAtomic()->getKey(),
        );
    }

    public function testKeyOfConditionalNamesItsSubject(): void
    {
        $this->assertSame(
            'TConditional<value-of<T: as array<array-key, mixed>> is string ? string : int>',
            Type::parseString(
                '(value-of<T> is string ? string : int)',
                null,
                ['T' => ['' => Type::getArray()]],
            )->getSingleAtomic()->getKey(),
        );
    }

    public function testValueOfTemplate(): void
    {
        $this->assertSame(
            'value-of<T: as array<array-key, mixed>>',
            (string)Type::parseString('value-of<T>', null, ['T' => ['' => Type::getArray()]]),
        );
    }

    public function testIndexedAccess(): void
    {
        $this->assertSame(
            'T[K]',
            (string) Type::parseString(
                'T[K]',
                null,
                [
                    'T' => ['' => Type::getArray()],
                    'K' => ['' => new Union([
                        new TTemplateKeyOf('T', 'fn-foo', Type::getMixed()),
                    ])],
                ],
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerIndexedAccessOffsets(): iterable
    {
        yield 'literal string' => ["T['a']", "T['a']"];
        yield 'int' => ['T[int]', 'T[int]'];
        yield 'literal int' => ['T[0]', 'T[0]'];
        yield 'class constant' => ['T[Foo\\Baz::BAR]', 'T[Foo\\Baz::BAR]'];
        yield 'union of templates' => ['T[K|L]', 'T[K|L]'];
        yield 'nullable template' => ['T[?K]', 'T[K|null]'];
        yield 'template and literal' => ["T[K|'a']", "T['a'|K]"];
        yield 'key of a template' => ['T[key-of<K>]', 'T[key-of<K>]'];
        yield 'shape holding a template' => ['T[array{a: K}]', 'T[array{a: K}]'];
    }

    #[DataProvider('providerIndexedAccessOffsets')]
    public function testIndexedAccessOffsets(string $type, string $expected_id): void
    {
        $template_type_map = [
            'T' => ['' => Type::getArray()],
            'K' => ['fn-foo' => Type::getArrayKey()],
            'L' => ['fn-foo' => Type::getArrayKey()],
        ];

        $id = Type::parseString($type, null, $template_type_map)->getId();

        $this->assertSame($expected_id, $id);
        $this->assertSame($id, Type::parseString($id, null, $template_type_map)->getId());
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerOffsetAccess(): iterable
    {
        yield 'shape by a literal' => ["array{a: int, b: string}['a']", "array{a: int, b: string}['a']"];
        yield 'list by an int' => ['list<string>[0]', 'list<string>[0]'];
        yield 'union by a template' => [
            '(array{a: int, b: string}|array{a: float, b: bool})[K]',
            '(array{a: float, b: bool}|array{a: int, b: string})[K]',
        ];
        yield 'nullable template' => ["(?T)['a']", "(T|null)['a']"];
        yield 'template intersected' => ["(T&Countable)['a']", "(T&Countable)['a']"];
        yield 'template in parentheses' => ['(T)[K]', 'T[K]'];
        yield 'chained' => ["array{a: array{b: int}}['a']['b']", "array{a: array{b: int}}['a']['b']"];
        yield 'chained on a template' => ["T[K]['b']", "T[K]['b']"];
        yield 'class constant' => ["Foo\\Baz::BAR['a']", "Foo\\Baz::BAR['a']"];
        yield 'offset then array' => ["array{a: int}['a'][]", "array<array-key, array{a: int}['a']>"];
        yield 'array then offset' => ['int[][0]', 'array<array-key, int>[0]'];
        yield 'offset of a union member' => ["int|array{a: int}['a']", "array{a: int}['a']|int"];
        yield 'nullable offset access' => ["?array{a: int}['a']", "array{a: int}['a']|null"];
        yield 'offset by many literals' => [
            "array{a: int, b: int, c: int, d: string}['a'|'b'|'c'|'d']",
            "array{a: int, b: int, c: int, d: string}['a'|'b'|'c'|'d']",
        ];
        yield 'offset by a long literal' => [
            "array<string, int>['" . str_repeat('a', 90) . "']",
            "array<string, int>['" . str_repeat('a', 90) . "']",
        ];
        yield 'offset by a nullable template' => ['array{a: int}[?K]', 'array{a: int}[K|null]'];
        yield 'callable return' => ['callable(): list<int>[0]', 'callable[impure]():list<int>[0]'];
        yield 'callable in parentheses' => ['(callable(): list<int>)[0]', '(callable[impure]():list<int>)[0]'];
        yield 'in a generic' => ["array<string, array{a: int}['a']>", "array<string, array{a: int}['a']>"];
        yield 'in an offset' => ["T[array{a: 'x'}['a']]", "T[array{a: 'x'}['a']]"];
    }

    #[DataProvider('providerOffsetAccess')]
    public function testOffsetAccess(string $type, string $expected_id): void
    {
        $template_type_map = [
            'T' => ['fn-foo' => Type::getArray()],
            'K' => ['fn-foo' => Type::getArrayKey()],
        ];

        $parsed = Type::parseString($type, null, $template_type_map);
        $id = $parsed->getId();

        $this->assertSame($expected_id, $id);
        $this->assertTrue($parsed->equals(Type::parseString($id, null, $template_type_map)));

        // as a docblock is read, where a leading backslash marks a fully qualified name
        $namespaced = $parsed->toNamespacedString(null, [], null, false);
        $this->assertTrue(
            $parsed->equals(TypeParser::parseTokens(
                TypeTokenizer::getFullyQualifiedTokens($namespaced, new Aliases(), $template_type_map),
                null,
                $template_type_map,
            )),
            $namespaced,
        );

        $unserialized = unserialize(serialize($parsed));
        $this->assertInstanceOf(Union::class, $unserialized);
        $this->assertTrue($parsed->equals($unserialized));
    }

    public function testValueOfClassConstant(): void
    {
        $this->assertSame(
            'value-of<Foo\Baz::BAR>',
            (string)Type::parseString('value-of<Foo\Baz::BAR>'),
        );
    }

    public function testClassStringMap(): void
    {
        $this->assertSame(
            'class-string-map<T as Foo, T>',
            Type::parseString('class-string-map<T as Foo, T>')->getId(false),
        );
    }

    public function testClassStringMapOf(): void
    {
        $this->assertSame(
            'class-string-map<T as Foo, T>',
            Type::parseString('class-string-map<T of Foo, T>')->getId(false),
        );
    }

    public function testClassStringMapWithObjectBound(): void
    {
        $map = Type::parseString('class-string-map<V as object, V>')->getSingleAtomic();

        $this->assertInstanceOf(TClassStringMap::class, $map);
        $this->assertNull($map->as_type);
        $this->assertSame('class-string-map<V as object, V>', $map->getId(false));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function templateBoundOutsideTheClassStringMapTemplateProvider(): iterable
    {
        yield 'list' => [
            'list<T of A>',
            'A template bound is only allowed in the first parameter of class-string-map, not in list: '
                . 'declare the template with @template T of A',
        ];
        yield 'class' => [
            'Foo<T of Bar>',
            'A template bound is only allowed in the first parameter of class-string-map, not in Foo: '
                . 'declare the template with @template T of Bar',
        ];
        yield 'as in the value of an array' => [
            'array<string, T as int>',
            'A template bound is only allowed in the first parameter of class-string-map, not in array: '
                . 'declare the template with @template T as int',
        ];
        yield 'value of a class-string-map' => [
            'class-string-map<string, T of Foo>',
            'Only the first parameter of class-string-map can declare a template: class-string-map<T of Foo, ...>',
        ];
    }

    #[DataProvider('templateBoundOutsideTheClassStringMapTemplateProvider')]
    public function testTemplateBoundOutsideTheClassStringMapTemplateIsInvalid(string $type, string $message): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage($message);
        Type::parseString($type);
    }

    public function testVeryLargeType(): void
    {
        $very_large_type = 'array{a: Closure[impure]():(array<array-key, mixed>|null), b?: Closure[impure]():array<array-key, mixed>, c?: Closure[impure]():array<array-key, mixed>, d?: Closure[impure]():array<array-key, mixed>, e?: Closure[impure]():(array{f: null|string, g: null|string, h: null|string, i: string, j: mixed, k: mixed, l: mixed, m: mixed, n: bool, o?: array{0: string}}|null), p?: Closure[impure]():(array{f: null|string, g: null|string, h: null|string, i: string, j: mixed, k: mixed, l: mixed, m: mixed, n: bool, o?: array{0: string}}|null), q: string, r?: Closure[impure]():(array<array-key, mixed>|null), s: array<array-key, mixed>}|null';

        $this->assertSame(
            $very_large_type,
            (string) Type::parseString($very_large_type),
        );
    }

    public function testEnum(): void
    {
        $docblock_type = Type::parseString('( \'foo\\\'with\' | "bar\"bar" | "baz" | "bat\\\\" | \'bang bang\' | 1 | 2 | 3 | 4.5)');

        $resolved_type = new Union([
            new TLiteralString('foo\'with'),
            new TLiteralString('bar"bar'),
            new TLiteralString('baz'),
            new TLiteralString('bat\\'),
            new TLiteralString('bang bang'),
            new TLiteralInt(1),
            new TLiteralInt(2),
            new TLiteralInt(3),
            new TLiteralFloat(4.5),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());
    }

    public function testEmptyString(): void
    {
        $docblock_type = Type::parseString('""|"admin"|"fun"');

        $resolved_type = new Union([
            new TLiteralString(''),
            new TLiteralString('admin'),
            new TLiteralString('fun'),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());

        $docblock_type = Type::parseString('"admin"|""|"fun"');

        $resolved_type = new Union([
            new TLiteralString('admin'),
            new TLiteralString(''),
            new TLiteralString('fun'),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());

        $docblock_type = Type::parseString('"admin"|"fun"|""');

        $resolved_type = new Union([
            new TLiteralString('admin'),
            new TLiteralString('fun'),
            new TLiteralString(''),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());
    }

    public function testEnumWithoutSpaces(): void
    {
        $docblock_type = Type::parseString('\'foo\\\'with\'|"bar\"bar"|"baz"|"bat\\\\"|\'bang bang\'|1|2|3|4.5');

        $resolved_type = new Union([
            new TLiteralString('foo\'with'),
            new TLiteralString('bar"bar'),
            new TLiteralString('baz'),
            new TLiteralString('bat\\'),
            new TLiteralString('bang bang'),
            new TLiteralInt(1),
            new TLiteralInt(2),
            new TLiteralInt(3),
            new TLiteralFloat(4.5),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());
    }

    public function testLongUtf8LiteralString(): void
    {
        $string = "АаБбВвГгДдЕеЁёЖжЗзИиЙйКкЛлМмНнОоПпРрСсТтУуФфХхЦцЧчШшЩщЪъЫыЬьЭэЮюЯя";
        $string .= $string;
        $expected = mb_substr($string, 0, 80);
        $this->assertSame("'$expected...'", Type::parseString("'$string'")->getId());
        $this->assertSame("'$expected...'", Type::parseString("\"$string\"")->getId());
    }

    public function testSingleLiteralString(): void
    {
        $this->assertSame(
            "'var'",
            Type::parseString('"var"')->getId(),
        );
    }

    public function testEmptyArrayShape(): void
    {
        $this->assertSame(
            'array<never, never>',
            (string)Type::parseString('array{}'),
        );
    }

    public function testSingleLiteralInt(): void
    {
        $this->assertSame(
            '6',
            Type::parseString('6')->getId(),
        );
    }

    public function testSingleLiteralIntWithSeparators(): void
    {
        $this->assertSame('10', Type::parseString('1_0')->getId());
    }

    public function testIntRangeWithTheLargestIntConstants(): void
    {
        $this->assertSame('int', Type::parseString('int<PHP_INT_MIN, PHP_INT_MAX>')->getId());
        $this->assertSame('int<min, 5>', Type::parseString('int<\\PHP_INT_MIN, 5>')->getId());
        $this->assertSame('int<5, max>', Type::parseString('int<5, \\PHP_INT_MAX>')->getId());
    }

    public function testIntRangeWithAnotherConstantIsRejected(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Invalid type "PHP_INT_SIZE" as int min boundary');
        Type::parseString('int<PHP_INT_SIZE, 5>');
    }

    public function testOpenResourceIsResource(): void
    {
        $this->assertSame('closed-resource|resource', Type::parseString('open-resource|closed-resource')->getId());
    }

    public function testIntRangeWithSeparators(): void
    {
        $this->assertSame('int<10, 20>', Type::parseString('int<1_0, 2_0>')->getId());
    }

    public function testLiteralIntUnionWithSeparators(): void
    {
        $this->assertSame('10|20', Type::parseString('1_0|2_0')->getId());
    }

    public function testIntMaskWithIntsWithSeparators(): void
    {
        $this->assertSame('0|10|20|30', Type::parseString('int-mask<1_0, 2_0>')->getId());
    }

    public function testSingleLiteralFloat(): void
    {
        $this->assertSame(
            'float(6.315)',
            Type::parseString('6.315')->getId(),
        );
    }

    /**
     * @return iterable<string, array{string, int|float}>
     * @psalm-pure
     */
    public static function numberLiteralProvider(): iterable
    {
        yield 'plus sign' => ['+1', 1];
        yield 'plus sign on a float' => ['+1.5', 1.5];
        yield 'leading zero is octal' => ['017', 15];
        yield 'hexadecimal' => ['0x1F', 31];
        yield 'negative hexadecimal' => ['-0x1F', -31];
        yield 'upper-case hexadecimal prefix' => ['0X1f', 31];
        yield 'binary' => ['0b101', 5];
        yield 'explicit octal' => ['0o17', 15];
        yield 'exponent' => ['1e3', 1000.0];
        yield 'upper-case negative exponent' => ['1E-3', 0.001];
        yield 'fraction and exponent' => ['1.5e3', 1500.0];
        yield 'separators in a float' => ['1_000.5', 1000.5];
        yield 'separators in an exponent' => ['1e1_0', 1.0E10];
        yield 'no integer part' => ['.5', 0.5];
        yield 'negative without an integer part' => ['-.5', -0.5];
        yield 'no fraction' => ['1.', 1.0];
        yield 'leading zeros of a float' => ['007.5', 7.5];
        yield 'exponent of a leading zero integer' => ['08e1', 80.0];
        yield 'largest int' => ['9223372036854775807', PHP_INT_MAX];
        yield 'smallest int' => ['-9223372036854775808', PHP_INT_MIN];
        yield 'int above the range' => ['9223372036854775808', (float) PHP_INT_MAX];
        yield 'int below the range' => ['-9223372036854775809', (float) PHP_INT_MIN];
        yield 'signed int above the range' => ['+9223372036854775808', (float) PHP_INT_MAX];
        yield 'largest hexadecimal' => ['0x7FFFFFFFFFFFFFFF', PHP_INT_MAX];
        yield 'largest binary' => ['0b' . str_repeat('1', 63), PHP_INT_MAX];
    }

    #[DataProvider('numberLiteralProvider')]
    public function testNumberLiteralHasThePhpValue(string $type, int|float $expected): void
    {
        $atomic = Type::parseString($type)->getSingleAtomic();

        $this->assertInstanceOf(is_int($expected) ? TLiteralInt::class : TLiteralFloat::class, $atomic);
        $this->assertSame($expected, $atomic->value);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function invalidNumberLiteralProvider(): iterable
    {
        yield 'doubled separator' => ['1__000'];
        yield 'trailing separator' => ['1_'];
        yield 'separator before the point' => ['1_.5'];
        yield 'separator after the point' => ['1._5'];
        yield 'separator after the exponent' => ['1e_3'];
        yield 'digit 8 in an octal' => ['08'];
        yield 'digit 8 in an octal with a separator' => ['0_8'];
        yield 'no hexadecimal digits' => ['0x'];
        yield 'separator after the hexadecimal prefix' => ['0x_1'];
        yield 'non-binary digit' => ['0b12'];
        yield 'non-octal digit' => ['0o18'];
        yield 'no exponent digits' => ['1e'];
        yield 'two points' => ['1.5.3'];
        yield 'point after an exponent' => ['1e3.5'];
        yield 'two signs' => ['+-1'];
        yield 'sign before a name' => ['+a'];
        yield 'point before a name' => ['.a'];
        yield 'letters after a float' => ['1.a'];
        yield 'float above the range' => ['1e999'];
        yield 'space before the fraction' => ['1 .5'];
        yield 'space after the point' => ['list<1. 25>'];
        yield 'hexadecimal above the range' => ['0x8000000000000000'];
        yield 'hexadecimal that PHP rounds' => ['0x8000000000000441'];
        yield 'binary above the range' => ['0b1' . str_repeat('0', 63)];
        yield 'octal above the range' => ['01000000000000000000000'];
        yield 'explicit octal above the range' => ['0o1000000000000000000000'];
        yield 'negative hexadecimal above the range' => ['-0x8000000000000000'];
    }

    #[DataProvider('invalidNumberLiteralProvider')]
    public function testInvalidNumberLiteralIsRejected(string $type): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString($type);
    }

    public function testNumberLiteralsInOtherConstructs(): void
    {
        $this->assertSame('int<16, 255>', Type::parseString('int<0x10, 0xFF>')->getId());
        $this->assertSame('int<min, 7>', Type::parseString('int<min, 0b111>')->getId());
        $this->assertSame('int<-9223372036854775808, 9223372036854775807>', Type::parseString(
            'int<-9223372036854775808, 9223372036854775807>',
        )->getId());
        $this->assertSame('1|31', Type::parseString('0x1|0x1F')->getId());
        $this->assertSame('0|1|2|3', Type::parseString('int-mask<0x1, 0b10>')->getId());
        $this->assertSame('array{a: 31}', Type::parseString('array{a: 0x1F}')->getId());
        $this->assertSame('array{a: float(1.5), b: float(0.5)}', Type::parseString('array{a: 1.5, b: .5}')->getId());
        $this->assertSame('list<float(0.5)>', Type::parseString('list<.5>')->getId());
        $this->assertSame('callable[impure](float(1.5)):1', Type::parseString('callable(1.5): +1')->getId());
        $this->assertSame("'0x1F'", Type::parseString("'0x1F'")->getId());
        $this->assertSame("'1e3'", Type::parseString("'1e3'")->getId());
    }

    public function testNameThatLooksLikeANumberLiteralIsAName(): void
    {
        $this->assertSame('string', Type::parseString('string {@since v1.2}')->getId());
        $this->assertSame("array{'v1.2': int}", Type::parseString('array{v1.2: int}')->getId());
        $this->assertSame('a1e3', Type::parseString('a1e3')->getId());
        $this->assertSame('x0x1F', Type::parseString('x0x1F')->getId());
        $this->assertSame('Foo::A1E3', Type::parseString('Foo::A1E3')->getId());
        $this->assertSame('Foo::E3', Type::parseString('Foo::E3')->getId());
    }

    public function testEnumWithClassConstants(): void
    {
        $docblock_type = Type::parseString('("baz" | One2::TWO_THREE | Foo::BAR_BAR | Bat\Bar::BAZ_BAM)');

        $resolved_type = new Union([
            new TLiteralString('baz'),
            new TClassConstant('One2', 'TWO_THREE'),
            new TClassConstant('Foo', 'BAR_BAR'),
            new TClassConstant('Bat\\Bar', 'BAZ_BAM'),
        ]);

        $this->assertSame($resolved_type->getId(), $docblock_type->getId());
    }

    public function testIntMaskWithInts(): void
    {
        $docblock_type = Type::parseString('int-mask<0, 1, 2, 4>');

        $this->assertSame('0|1|2|3|4|5|6|7', $docblock_type->getId());

        $docblock_type = Type::parseString('int-mask<1, 2, 4>');

        $this->assertSame('0|1|2|3|4|5|6|7', $docblock_type->getId());

        $docblock_type = Type::parseString('int-mask<1, 4>');

        $this->assertSame('0|1|4|5', $docblock_type->getId());

        $docblock_type = Type::parseString('int-mask<PREG_PATTERN_ORDER, PREG_OFFSET_CAPTURE, PREG_UNMATCHED_AS_NULL>');

        $this->assertSame('0|1|256|257|512|513|768|769', $docblock_type->getId());
    }

    public function testIntMaskWithDeprecatedBuiltInConstant(): void
    {
        // PHP 8.4+ reports ASSERT_ACTIVE as deprecated when its value is read
        $this->assertSame(
            '0|1',
            $this->withErrorsThrown(static fn(): Union => Type::parseString('int-mask<ASSERT_ACTIVE>'))->getId(),
        );
        $this->assertSame(
            '0|1|2|3',
            $this->withErrorsThrown(static fn(): Union => Type::parseString('int-mask<ASSERT_ACTIVE, 2>'))->getId(),
        );
    }

    public function testIntMaskWithClassConstant(): void
    {
        $docblock_type = Type::parseString('int-mask<0, A::FOO, A::BAR>');

        $this->assertSame('int-mask<0, A::FOO, A::BAR>', $docblock_type->getId());
    }

    public function testIntMaskWithInvalidClassConstant(): void
    {
        $this->expectException(TypeParseTreeException::class);

        Type::parseString('int-mask<A::*>');
    }

    public function testIntMaskWithWildcardGlobalConstant(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('int-mask types must all be integer values');

        Type::parseString('int-mask<PHP_URL_*>');
    }

    public function testIntMaskWithGenericGlobalConstant(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('int-mask types must all be integer values');

        Type::parseString('int-mask<E_ALL<int>>');
    }

    public function testIntMaskWithCallableGlobalConstant(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('int-mask types must all be integer values');

        Type::parseString('int-mask<Closure(): int>');
    }

    public function testIntMaskWithIntersectionOfGlobalConstants(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('int-mask types must all be integer values');

        Type::parseString('int-mask<E_ALL&E_ERROR>');
    }

    public function testIntMaskOfWithValidClassConstant(): void
    {
        $docblock_type = Type::parseString('int-mask-of<A::*>');

        $this->assertSame('int-mask-of<class-constant(A::*)>', $docblock_type->getId());
    }

    public function testIntMaskOfWithInvalidClassConstant(): void
    {
        $this->expectException(TypeParseTreeException::class);

        Type::parseString('int-mask-of<A::FOO>');
    }

    public function testIntMaskOfWithValidValueOf(): void
    {
        $docblock_type = Type::parseString('int-mask-of<value-of<A::FOO>>');

        $this->assertSame('int-mask-of<value-of<A::FOO>>', $docblock_type->getId());
    }

    public function testUnionOfClassStringAndClassStringWithIntersection(): void
    {
        $this->assertSame(
            'class-string<IFoo>',
            (string) Type::parseString('class-string<IFoo>|class-string<IFoo&IBar>'),
        );
    }

    public function testPurityArgumentsInBrackets(): void
    {
        $this->assertSame('Traversable[pure]<int, string>', (string) Type::parseString('Traversable[pure]<int, string>'));
        $this->assertSame(
            'Generator[write-props|io]<int, string, mixed, void>',
            (string) Type::parseString('Generator[write-props|io]<int, string, mixed, void>'),
        );
        $this->assertSame('Iterator[pure]<mixed, mixed>', (string) Type::parseString('Iterator[pure]'));
        $this->assertSame('Iterator[pure]<mixed, int>', (string) Type::parseString('Iterator[pure]<int>'));
        $this->assertSame('Foo[io]', (string) Type::parseString('Foo[io]'));
        $this->assertSame('Foo[pure, io]<int>', (string) Type::parseString('Foo[pure, io]<int>'));
        $this->assertSame('array<array-key, Foo[pure]>', Type::parseString('Foo[pure][]')->getId());
        $this->assertSame('Foo[pure]|null', (string) Type::parseString('?Foo[pure]'));
    }

    public function testIterablePurity(): void
    {
        $this->assertSame('iterable[pure]<int, string>', (string) Type::parseString('iterable[pure]<int, string>'));
        $this->assertSame('iterable[pure]<mixed, mixed>', (string) Type::parseString('iterable[pure]'));
        $this->assertSame('iterable[read-props]<mixed, int>', (string) Type::parseString('iterable[read-props]<int>'));
        // impure is the default purity of iterable
        $this->assertSame('iterable<int, string>', (string) Type::parseString('iterable[impure]<int, string>'));
    }

    public function testCallablePurityInBrackets(): void
    {
        $this->assertSame('Closure[io](int):void', (string) Type::parseString('Closure[io](int): void'));
        $this->assertSame('callable[read-props]():int', (string) Type::parseString('callable[read-props](): int'));
        $this->assertSame('Closure[pure]():void', (string) Type::parseString('Closure[pure](): void'));
        $this->assertSame('Closure[io]', (string) Type::parseString('Closure[io]'));
        $this->assertSame('Closure[io|time]():int', (string) Type::parseString('Closure[time|io](): int'));
    }

    public function testEmptyPurityBracketsAreAnArray(): void
    {
        $this->assertSame('array<array-key, Foo>', Type::parseString('Foo[]')->getId());
    }

    public function testEmptyPurityBracketsBeforeTypeParams(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('Traversable[]<int, string>');
    }

    public function testPurityArgumentInAngleBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage('Purity arguments are given in brackets');
        Type::parseString('Traversable<int, string, pure>');
    }

    public function testCallablePurityInAngleBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('Closure<pure>(): void');
    }

    public function testNonPurityArgumentInBrackets(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('Traversable[int]<int, string>');
    }

    public function testPurityArgumentsOfArray(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('array[pure]<int, string>');
    }

    public function testTooManyIterablePurityArguments(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('iterable[pure, io]<int, string>');
    }

    public function testEmptyPurityArgument(): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString('Traversable[pure,]<int, string>');
    }

    public function testReflectionTypeParse(): void
    {
        if (!function_exists('Psalm\Tests\someFunction')) {
            /**
             * @psalm-suppress UnusedParam
             * @psalm-pure
             */
            function someFunction(string $param, array $param2, ?int $param3 = null): string
            {
                return 'hello';
            }
        }

        $reflectionFunc = new ReflectionFunction('Psalm\Tests\someFunction');
        $reflectionParams = $reflectionFunc->getParameters();

        $this->assertSame(
            'string',
            (string) Codebase::getPsalmTypeFromReflection($reflectionParams[0]->getType()),
        );

        $this->assertSame(
            'array<array-key, mixed>',
            (string) Codebase::getPsalmTypeFromReflection($reflectionParams[1]->getType()),
        );

        $this->assertSame(
            'int|null',
            (string) Codebase::getPsalmTypeFromReflection($reflectionParams[2]->getType()),
        );

        $this->assertSame(
            'string',
            (string) Codebase::getPsalmTypeFromReflection($reflectionFunc->getReturnType()),
        );
    }

    public function testReflectionIntersectionTypeParse(): void
    {
        $reflectionParams = (new ReflectionFunction(
            /** @psalm-suppress UnusedClosureParam */
            static fn(
                Countable&Traversable $a,
                (Countable&Traversable)|null $b,
                (Countable&Traversable)|string $c,
                (Countable&Traversable)|(ArrayAccess&Stringable) $d,
            ): int => 1,
        ))->getParameters();

        $this->assertSame(
            [
                'Countable&Traversable',
                'Countable&Traversable|null',
                'Countable&Traversable|string',
                'ArrayAccess&Stringable|Countable&Traversable',
            ],
            array_map(
                static fn(ReflectionParameter $param): string =>
                    Codebase::getPsalmTypeFromReflection($param->getType())->getId(),
                $reflectionParams,
            ),
        );
    }

    public function testClassStringOfAGenericKeepsItsArgumentsInNamespacedString(): void
    {
        $type = Type::parseString('class-string<Ns\Box<int>>');
        self::assertSame('class-string<\Ns\Box<int>>', $type->toNamespacedString(null, [], null, false));
        self::assertSame('class-string<Box<int>>', $type->toNamespacedString('Ns', [], null, false));
        self::assertTrue($type->equals(Type::parseString($type->toNamespacedString(null, [], null, false))));
    }

    public function testArrayOfUnionWithAQuotedBracketIsParenthesisedInPhpdoc(): void
    {
        $type = Type::parseString("array<value-of<array{'<': int}>|z>");
        self::assertSame("(value-of<array{'<': int}>|z)[]", $type->toNamespacedString(null, [], null, true));
    }

    public function testArrayOfUnionWrittenAsOneTypeIsNotParenthesisedInPhpdoc(): void
    {
        $type = new Union([new TArray([
            Type::getArrayKey(),
            new Union([new TInt(), new TIntRange(0, 5)]),
        ])]);
        self::assertSame('int[]', $type->toNamespacedString(null, [], null, true));
    }

    public function testIntersectionParenthesisesAUnionTemplateBoundInPhpdoc(): void
    {
        $type = new Union([new TIntersection([
            new Union([new TTemplateParam('T', Type::parseString('Ns\A|Ns\B'), 'fn-foo')]),
            new Union([new TNamedObject('Ns\Foo')]),
        ])]);
        self::assertSame('(A|B)&Foo', $type->toNamespacedString('Ns', [], null, true));
    }

    public function testInterfaceStringKeepsItsKindInNamespacedString(): void
    {
        $type = Type::parseString('interface-string');
        self::assertSame('interface-string', $type->toNamespacedString(null, [], null, false));
    }

    public function testInterfaceStringOfAnInterfaceKeepsItsKind(): void
    {
        self::assertSame('interface-string<Countable>', Type::parseString('interface-string<Countable>')->getId());
    }

    public function testCallableObjectParsesBackFromItsNamespacedString(): void
    {
        foreach ([
            'object&pure-callable' => 'callable-object[pure]',
            'object&callable(int):string' => 'callable-object(int):string',
            'object&pure-callable(int):string' => 'callable-object[pure](int):string',
            'Ns\Foo&pure-callable(int):string' => '\Ns\Foo&(callable-object[pure](int):string)',
        ] as $docblock => $expected) {
            $type = Type::parseString($docblock);
            $namespaced = $type->toNamespacedString(null, [], null, false);
            self::assertSame($expected, $namespaced);
            self::assertSame($type->getId(), Type::parseString($namespaced)->getId());
        }

        $type = new Union([(new TCallableObject(false, new TCallable([], Type::getString(), Capabilities::NONE)))
            ->setIntersectionTypes(['ns\foo' => new TNamedObject('Ns\Foo')])]);
        self::assertSame(
            '(callable-object[pure]():string)&\Ns\Foo',
            $type->toNamespacedString(null, [], null, false),
        );

        // the PHPDoc format has no signatures, so it parses back to the unsigned callable object
        foreach (['object&callable(int):string', 'object&pure-callable(int):string'] as $docblock) {
            $phpdoc = Type::parseString($docblock)->toNamespacedString(null, [], null, true);
            self::assertSame('callable-object', $phpdoc);
            self::assertSame('callable-object', Type::parseString($phpdoc)->getId());
        }
    }

    public function testClassStringOfATemplateKeepsItsKind(): void
    {
        $template_type_map = ['T' => ['fn-foo' => Type::getObject()]];

        $interface_string = Type::parseString('interface-string<T>', null, $template_type_map);
        self::assertSame('interface-string<T:fn-foo as object>', $interface_string->getId());
        self::assertSame('interface-string<T>', $interface_string->toNamespacedString(null, [], null, true));

        $enum_string = Type::parseString('enum-string<T>', null, $template_type_map);
        self::assertSame('enum-string<T:fn-foo as object>', $enum_string->getId());
        self::assertSame('enum-string<T>', $enum_string->toNamespacedString(null, [], null, true));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function starProjectionProvider(): iterable
    {
        yield 'trailing' => ['Pair<int, *>', 'Pair<int, *>'];
        yield 'middle' => ['Relation<Model, string, *>', 'Relation<Model, string, *>'];
        yield 'all' => ['Relation<*, *, *>', 'Relation<*, *, *>'];
        yield 'closure param' => ['Closure(Relation<*, *, *>): mixed', 'Closure[impure](Relation<*, *, *>):mixed'];
        yield 'keyed array value' => ['array{a: Relation<*, *, *>}', 'array{a: Relation<*, *, *>}'];
        yield 'purity args' => ['Traversable[pure]<int, *>', 'Traversable[pure]<int, *>'];
        yield 'class-string<*>' => ['class-string<*>', 'class-string'];
        yield 'class-string of a starred generic' => ['class-string<Pair<int, *>>', 'class-string<Pair<int, *>>'];
        yield 'array<*>' => ['array<*>', 'array<array-key, mixed>'];
        yield 'list<*>' => ['list<*>', 'list<mixed>'];
        yield 'iterable<*>' => ['iterable<*>', 'iterable<mixed, mixed>'];
        yield 'union of starred and concrete' => ['Pair<int, *>|Pair<int, stdClass>', 'Pair<int, *>|Pair<int, stdClass>'];
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function callSiteVarianceProvider(): iterable
    {
        yield 'parenthesized union' => ['B<covariant (A|C)>', 'B<covariant A|C>'];
        yield 'nested' => ['B<covariant B<contravariant int>>', 'B<covariant B<contravariant int>>'];
        yield 'next to a star' => ['B<*, covariant int>', 'B<*, covariant int>'];
        yield 'class-string' => ['class-string<B<covariant int>>', 'class-string<B<covariant int>>'];
        yield 'padded key' => ['Traversable<covariant int>', 'Traversable<mixed, covariant int>'];
        yield 'padded arguments' => ['Generator<int, covariant string>', 'Generator<int, covariant string, mixed, mixed>'];
    }

    #[DataProvider('starProjectionProvider')]
    #[DataProvider('callSiteVarianceProvider')]
    public function testStarProjectionRoundTrip(string $string, string $expected_id): void
    {
        $type = Type::parseString($string);
        self::assertSame($expected_id, $type->getId());

        $reparsed = Type::parseString($type->getId());
        self::assertTrue($type->equals($reparsed), 'getId() round trip');
        self::assertSame($type->getId(), $reparsed->getId());

        $namespaced = $type->toNamespacedString(null, [], null, false);
        self::assertTrue($type->equals(Type::parseString($namespaced)), 'toNamespacedString() round trip: ' . $namespaced);

        /** @var Union $unserialized */
        $unserialized = unserialize(serialize($type));
        self::assertTrue($type->equals($unserialized), 'serialize() round trip');
    }

    public function testUnserializedRecursiveUnionIsStillUnfolded(): void
    {
        $type = Union::makeRecursive([new TLiteralString('a'), new TInt()], ['from_docblock' => true]);
        $unserialized = unserialize(serialize($type));

        self::assertInstanceOf(Union::class, $unserialized);
        self::assertCount(2, $unserialized->getRecursiveParts() ?? []);
        self::assertSame($type->getId(), $unserialized->getId());
        self::assertTrue($unserialized->from_docblock);
        self::assertCount(1, $unserialized->getLiteralStrings());
        self::assertCount(2, $unserialized->getAtomicTypes());
    }

    public function testSetFromDocblockOfRecursiveUnions(): void
    {
        $recursive = Union::makeRecursive([new TLiteralString('a'), new TInt()], ['from_docblock' => true]);

        $type = $recursive->setFromDocblock(false);
        self::assertFalse($type->from_docblock);
        self::assertCount(2, $type->getRecursiveParts() ?? []);

        $list = (new Union([Type::getListAtomic($recursive)]))->setFromDocblock(false)->getArray();
        self::assertInstanceOf(TKeyedArray::class, $list);
        self::assertFalse($list->getGenericValueType()->from_docblock);
    }

    public function testStarProjectionNextToTemplate(): void
    {
        $type = Type::parseString('Relation<Model, TModel, *>', null, ['TModel' => ['Relation' => Type::getObject()]]);
        self::assertSame('Relation<Model, TModel:Relation as object, *>', $type->getId());
        self::assertSame('Relation<Model, TModel, *>', $type->getId(false));
    }

    public function testStarProjectionIsKeptWhenCombinedWithAnArgument(): void
    {
        $star = Type::parseString('Traversable<*, *>');
        $concrete = Type::parseString('Traversable<int, string>');

        foreach ([
            Type::combineUnionTypes($star, $concrete),
            Type::combineUnionTypes($concrete, $star),
            Type::combineUnionTypes($star, $star),
        ] as $combined) {
            self::assertSame('Traversable<*, *>', $combined->getId());
        }
    }

    public function testStarProjectionHoldsATypeInTypeParams(): void
    {
        $pair = Type::parseString('Pair<int, *>')->getSingleAtomic();
        self::assertInstanceOf(TGenericObject::class, $pair);

        self::assertSame(['int', 'mixed'], array_map(static fn(Union $param): string => $param->getId(), $pair->type_params));
    }

    public function testStarProjectionOutweighsALeftOutArgumentWhenCombined(): void
    {
        $star = Type::parseString('Traversable<*, mixed>');
        $left_out = new Union([
            (new TGenericObject('Traversable', [Type::getMixed(), Type::getMixed()]))->setProjections([
                0 => TypeArgumentProjection::Omitted,
                1 => TypeArgumentProjection::Omitted,
            ]),
        ]);

        foreach ([Type::combineUnionTypes($star, $left_out), Type::combineUnionTypes($left_out, $star)] as $combined) {
            self::assertSame('Traversable<*, mixed>', $combined->getId());
            $atomic = $combined->getSingleAtomic();
            self::assertInstanceOf(TGenericObject::class, $atomic);
            // the `*` stays, and the left out argument next to an explicit one is no longer left out
            self::assertSame([0 => TypeArgumentProjection::Star], $atomic->getProjections());
        }

        $both_left_out = Type::combineUnionTypes($left_out, $left_out);
        $atomic = $both_left_out->getSingleAtomic();
        self::assertInstanceOf(TGenericObject::class, $atomic);
        self::assertSame(
            [0 => TypeArgumentProjection::Omitted, 1 => TypeArgumentProjection::Omitted],
            $atomic->getProjections(),
        );

        $explicit = Type::parseString('Traversable<mixed, mixed>');
        $atomic = Type::combineUnionTypes($left_out, $explicit)->getSingleAtomic();
        self::assertInstanceOf(TGenericObject::class, $atomic);
        self::assertSame([], $atomic->getProjections());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function invalidStarProjectionProvider(): iterable
    {
        yield 'bare' => ['*'];
        yield 'nullable' => ['?*'];
        yield 'nullable argument' => ['Pair<int, ?*>'];
        yield 'in a union argument' => ['Pair<int, *|null>'];
        yield 'array of' => ['Pair<int, *[]>'];
        yield 'keyed array value' => ['array{a: *}'];
        yield 'int range' => ['int<*, 5>'];
        yield 'key-of' => ['key-of<*>'];
        yield 'value-of' => ['value-of<*>'];
        yield 'properties-of' => ['properties-of<*>'];
        yield 'int-mask-of' => ['int-mask-of<*>'];
        yield 'class-string-map' => ['class-string-map<*, int>'];
        yield 'class-string-map value' => ['class-string-map<T, *>'];
        yield 'int range max' => ['int<5, *>'];
        yield 'int-mask' => ['int-mask<*>'];
        yield 'callable parameter' => ['callable(*): void'];
        yield 'closure return' => ['Closure(): *'];
        yield 'parenthesised argument' => ['Pair<int, (*)>'];
        yield 'intersection argument' => ['Pair<int, *&Countable>'];
    }

    #[DataProvider('invalidStarProjectionProvider')]
    public function testInvalidStarProjection(string $string): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString($string);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function starOutsideAClassProvider(): iterable
    {
        yield 'int min' => ['int<*, 5>', 'int'];
        yield 'int max' => ['int<5, *>', 'int'];
        yield 'int-mask' => ['int-mask<*>', 'int-mask'];
        yield 'int-mask-of' => ['int-mask-of<*>', 'int-mask-of'];
        yield 'key-of' => ['key-of<*>', 'key-of'];
        yield 'value-of' => ['value-of<*>', 'value-of'];
        yield 'properties-of' => ['properties-of<*>', 'properties-of'];
        yield 'public-properties-of' => ['public-properties-of<*>', 'public-properties-of'];
    }

    #[DataProvider('starOutsideAClassProvider')]
    public function testStarOutsideAClassIsReportedByName(string $string, string $generic): void
    {
        $this->expectException(TypeParseTreeException::class);
        $this->expectExceptionMessage(
            'The * type argument is only for the type arguments of a class, not of ' . $generic,
        );
        Type::parseString($string);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function misplacedVarianceProvider(): iterable
    {
        yield 'list' => ['list<contravariant Leaf>'];
        yield 'iterable' => ['iterable<int, contravariant Dog>'];
        yield 'array' => ['array<int, covariant Dog>'];
        yield 'class-string' => ['class-string<covariant Dog>'];
        yield 'key-of' => ['key-of<covariant T>'];
        yield 'iterable with purity' => ['iterable[pure]<int, covariant Dog>'];
        yield 'union member' => ['Box<int|covariant Dog>'];
        yield 'parenthesised' => ['Box<(covariant Dog)>'];
        yield 'repeated' => ['Box<covariant covariant int>'];
        yield 'both' => ['Box<covariant contravariant int>'];
        yield 'after the argument' => ['Box<int covariant>'];
        yield 'without an argument' => ['Box<int, covariant>'];
        yield 'before a star' => ['Box<covariant *>'];
        yield 'outside a generic' => ['covariant Dog'];
        yield 'callable parameter' => ['callable(covariant Dog): void'];
        yield 'keyed array value' => ['array{a: covariant Dog}'];
        yield 'invariant repeated' => ['Box<invariant invariant int>'];
        yield 'invariant then covariant' => ['Box<invariant covariant int>'];
        yield 'covariant then invariant' => ['Box<covariant invariant int>'];
        yield 'invariant union member' => ['Box<int|invariant Dog>'];
    }

    #[DataProvider('misplacedVarianceProvider')]
    public function testMisplacedVarianceIsRejected(string $string): void
    {
        $this->expectException(TypeParseTreeException::class);
        Type::parseString($string);
    }

    public function testVarianceOfAClassArgumentWithPurityArgumentsIsKept(): void
    {
        $this->assertSame(
            'Traversable[pure]<int, covariant Dog>',
            (string) Type::parseString('Traversable[pure]<int, covariant Dog>'),
        );
    }

    public function testShapesKeepTheirTypesInNamespacedString(): void
    {
        foreach ([
            'array{a: int, ...<string, string>}',
            'list{int, ...<string>}',
            'array{a: int, b?: string}',
            'list{0: int, 1?: string}',
            'list{int, string}',
            'list<int>',
            'non-empty-list<int>',
        ] as $type_string) {
            $type = Type::parseString($type_string);
            self::assertSame($type_string, $type->toNamespacedString(null, [], null, false));
            self::assertTrue($type->equals(Type::parseString($type->toNamespacedString(null, [], null, false))));
        }

        $type = Type::parseString('array{a: Ns\Foo, ...<string, Ns\Bar>}');
        self::assertSame(
            'array{a: \Ns\Foo, ...<string, \Ns\Bar>}',
            $type->toNamespacedString(null, [], null, false),
        );
        self::assertSame('array{a: Foo, ...<string, Bar>}', $type->toNamespacedString('Ns', [], null, false));
    }

    /**
     * @return iterable<string, array{string, int, ?string, bool}>
     * @psalm-pure
     */
    public static function nativeIntersectionProvider(): iterable
    {
        yield 'classes before PHP 8.1' => ['Ns\Foo&Other\Bar', 8_00_00, '\Other\Bar', false];
        yield 'classes' => ['Ns\Foo&Other\Bar', 8_01_00, 'Foo&\Other\Bar', true];
        yield 'Closure before PHP 8.1' => ['Closure&Ns\Foo', 7_04_00, 'Foo', false];
        yield 'Closure' => ['Closure&Ns\Foo', 8_01_00, '\Closure&Foo', true];
        yield 'generic class' => ['Ns\Foo<int>&Countable', 8_01_00, 'Foo&\Countable', false];
        yield 'callable' => ['Ns\Foo&callable(int):void', 8_01_00, 'Foo', false];
        yield 'object shape' => ['Ns\Foo&object{a: int}', 8_01_00, 'Foo', false];
        yield 'iterable member' => ['Ns\Foo&iterable', 8_01_00, 'Foo', false];
        yield 'iterable' => ['iterable&Ns\Foo', 8_01_00, 'iterable', false];
        yield 'nullable before PHP 8.2' => ['(Ns\Foo&Countable)|null', 8_01_00, null, false];
        yield 'nullable' => ['(Ns\Foo&Countable)|null', 8_02_00, '(Foo&\Countable)|null', true];
        yield 'union' => ['(Ns\Foo&Countable)|Other\Bar', 8_02_00, '(Foo&\Countable)|\Other\Bar', true];
    }

    #[DataProvider('nativeIntersectionProvider')]
    public function testNativeIntersection(
        string $string,
        int $php_version_id,
        ?string $php_type,
        bool $fully_expressed,
    ): void {
        $type = Type::parseString($string);

        self::assertSame($php_type, $type->toPhpString('Ns', [], null, $php_version_id));
        self::assertSame($fully_expressed, $type->canBeFullyExpressedInPhp($php_version_id));
    }

    public function testUnionDeclaresNoRedundantIntersection(): void
    {
        $countable = ['Countable' => new TNamedObject('Countable')];
        $same_native_intersection = new Union([
            new TGenericObject('Ns\Foo', [Type::getInt()], false, false, $countable),
            new TGenericObject('Ns\Foo', [Type::getString()], false, false, $countable),
        ]);
        $class_and_its_intersection = new Union([
            new TNamedObject('Ns\Foo', false, false, $countable),
            new TNamedObject('Ns\Foo'),
        ]);
        $same_classes = new Union([
            new TNamedObject('Ns\Foo', false, false, $countable),
            new TNamedObject('Countable', false, false, ['Ns\Foo' => new TNamedObject('Ns\Foo')]),
        ]);

        self::assertSame('Foo&\Countable', $same_native_intersection->toPhpString('Ns', [], null, 8_02_00));
        self::assertSame('Foo', $class_and_its_intersection->toPhpString('Ns', [], null, 8_02_00));
        self::assertSame('Foo&\Countable', $same_classes->toPhpString('Ns', [], null, 8_02_00));
    }

    public function testUnionWithIterableDeclaresNoTraversable(): void
    {
        $countable = ['Countable' => new TNamedObject('Countable')];
        $traversable = ['Traversable' => new TNamedObject('Traversable')];
        $iterable = new TIterable([Type::getMixed(), Type::getInt()]);

        foreach ([
            new TNamedObject('Traversable', false, false, $countable),
            new TNamedObject('Countable', false, false, $traversable),
        ] as $intersection) {
            $type = new Union([$intersection, $iterable]);
            self::assertSame('iterable', $type->toPhpString(null, [], null, 8_02_00));
        }

        $iterator = new Union([new TNamedObject('Iterator', false, false, $countable), $iterable]);
        self::assertSame('(\Iterator&\Countable)|iterable', $iterator->toPhpString('Ns', [], null, 8_02_00));
    }

    public function testStaticGenericObjectIsDeclaredSelfBeforePhp8(): void
    {
        $type = new Union([new TGenericObject('Ns\Foo', [Type::getInt()], false, true)]);

        self::assertSame('self', $type->toPhpString('Ns', [], 'Ns\Foo', 7_04_00));
        self::assertSame('static', $type->toPhpString('Ns', [], 'Ns\Foo', 8_00_00));
    }

    public function testObjectShapeKeepsItsIntersectionsInNamespacedString(): void
    {
        $this->assertSame(
            'object{a:int}&I',
            Type::parseString('object{a: int}&I')->toNamespacedString(null, [], null, false),
        );
        $this->assertSame('object', Type::parseString('object{a: int}&I')->toNamespacedString(null, [], null, true));
    }

    #[DataProvider('objectShapePropertyNameProvider')]
    public function testNamespacedStringOfAnObjectShapeKeepsThePropertyName(string $name, string $expected): void
    {
        $string = (new TObjectWithProperties([$name => Type::getInt()]))->toNamespacedString(null, [], null, false);
        $this->assertSame($expected, $string);

        $shape = Type::parseString($string)->getSingleAtomic();
        $this->assertInstanceOf(TObjectWithProperties::class, $shape);
        $this->assertSame([$name], array_keys($shape->properties));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function objectShapePropertyNameProvider(): iterable
    {
        yield 'identifier' => ['a', 'object{a:int}'];
        yield 'space' => ['first name', "object{'first name':int}"];
        yield 'dash' => ['content-type', "object{'content-type':int}"];
        yield 'syntax of a shape' => ['a:int, b', "object{'a:int, b':int}"];
        yield 'end of a docblock' => ['a*/', 'object{"a*\\057":int}'];
    }

    public function testReplacedTemplateOfAnObjectShapeKeepsItsDocblockOrigin(): void
    {
        $shape = new TObjectWithProperties(
            ['a' => new Union([new TTemplateParam('T', Type::getMixed(), 'fn-foo')])],
            ['foo' => 'object::foo'],
            [],
            true,
        );
        $template_result = new TemplateResult([], []);
        $template_result->lower_bounds['T']['fn-foo'] = [new TemplateBound(Type::getInt())];

        $replaced = $shape->replaceTemplateTypesWithArgTypes($template_result, null);

        $this->assertSame('object{a:int, foo()}', $replaced->getId());
        $this->assertTrue($replaced->from_docblock);
    }

    public function testNamespacedStringOfAnObjectShapeWithMethodsParsesBack(): void
    {
        // an object shape gets methods from method_exists() only, a docblock cannot write them
        $shapes = [
            new TObjectWithProperties(['a' => Type::getInt()], ['foo' => 'foo']),
            (new TObjectWithProperties([], ['foo' => 'foo']))->addIntersectionType(new TNamedObject('Countable')),
        ];

        foreach ($shapes as $shape) {
            $string = $shape->toNamespacedString(null, [], null, false);
            $this->assertSame($string, Type::parseString($string)->toNamespacedString(null, [], null, false));
        }

        $this->assertSame('object{a:int}', $shapes[0]->toNamespacedString(null, [], null, false));
        $this->assertSame('object{}&Countable', $shapes[1]->toNamespacedString(null, [], null, false));
    }

    public function testConditionalKeepsItsTypesInNamespacedString(): void
    {
        $conditional = new TConditional(
            'T',
            'fn-f',
            Type::getMixed(),
            Type::getTrue(),
            new Union([new TNamedObject('Ns\Foo')]),
            Type::getString(),
        );
        $type = new Union([TKeyedArray::make(['a' => Type::getInt()], null, [Type::getString(), new Union([$conditional])])]);

        self::assertSame(
            'array{a: int, ...<string, (T is true ? Foo : string)>}',
            $type->toNamespacedString('Ns', [], null, false),
        );
    }

    /**
     * @return iterable<string, array{string, int, ?string, bool}>
     * @psalm-pure
     */
    public static function nativeTypeProvider(): iterable
    {
        yield 'mixed|null' => ['mixed|null', 8_00_00, 'mixed', true];
        yield 'mixed|false' => ['mixed|false', 8_00_00, 'mixed', true];
        yield 'mixed|null before PHP 8' => ['mixed|null', 7_04_00, null, false];
        yield 'non-empty-mixed' => ['non-empty-mixed', 8_00_00, 'mixed', false];
        yield 'non-empty-mixed|null' => ['non-empty-mixed|null', 8_00_00, 'mixed', false];
        yield 'non-empty-string' => ['non-empty-string', 8_00_00, 'string', false];
        yield 'non-falsy-string' => ['non-falsy-string', 8_00_00, 'string', false];
        yield 'non-empty-array' => ['non-empty-array', 8_00_00, 'array', false];
        yield 'array' => ['array', 8_00_00, 'array', true];
        yield 'pure-callable' => ['pure-callable', 8_00_00, 'callable', false];
        yield 'callable' => ['callable', 8_00_00, 'callable', true];
        yield 'properties-of' => ['properties-of<stdClass>', 8_00_00, 'array', false];
        yield 'int before PHP 7' => ['int', 5_06_00, null, false];
        yield 'class before PHP 7' => ['Exception', 5_06_00, null, false];
        yield 'void before PHP 7.1' => ['void', 7_00_00, null, false];
        yield 'iterable before PHP 7.1' => ['iterable', 7_00_00, null, false];
        yield 'nullable before PHP 7.1' => ['?int', 7_00_00, null, false];
        yield 'object before PHP 7.2' => ['object', 7_01_00, null, false];
        yield 'object shape before PHP 7.2' => ['object{a: int}', 7_01_00, null, false];
        yield 'object shape' => ['object{a: int}', 7_02_00, 'object', false];
        yield 'object shape and class' => ['object{a: int}|stdClass', 8_00_00, 'object', false];
        yield 'object shape, class, null and false' => [
            'object{a: int}|stdClass|null|false',
            8_00_00,
            'object|false|null',
            false,
        ];
        yield 'object shape and static' => ['object{a: int}|static', 8_00_00, 'object', false];
        yield 'object shape and Closure' => ['object{a: int}|Closure', 8_00_00, 'object', false];
        yield 'object shape and intersection before PHP 8.2' => [
            'object{a: int}|(Iterator&Countable)',
            8_01_00,
            'object',
            false,
        ];
        yield 'object shape and intersection' => ['object{a: int}|(Iterator&Countable)', 8_02_00, 'object', false];
        yield 'object shape and other types' => [
            'object{a: int}|stdClass|array<int>|callable|string',
            8_00_00,
            'array|object|callable|string',
            false,
        ];
        yield 'callable-object and class' => ['callable-object|stdClass', 8_00_00, 'object', false];
        yield 'object shape and iterable' => ['object{a: int}|iterable', 8_00_00, 'object|iterable', false];
        yield 'array shape and iterable' => ['array{a: int}|iterable', 8_00_00, 'iterable', false];
        yield 'array-key before PHP 8' => ['array-key', 7_04_00, null, false];
        yield 'array-key' => ['array-key', 8_00_00, 'int|string', true];
        yield 'nullable array-key' => ['array-key|null', 8_00_00, 'int|string|null', true];
        yield 'array-key and string' => ['array-key|string', 8_00_00, 'int|string', true];
        yield 'key-of' => ['key-of<array{a: int}>', 8_00_00, null, false];
        yield 'true before PHP 8.2' => ['true', 8_01_00, 'bool', false];
        yield 'true' => ['true', 8_02_00, 'true', true];
        yield 'false before PHP 8.2' => ['false', 8_01_00, 'bool', false];
        yield 'false' => ['false', 8_02_00, 'false', true];
        yield 'null before PHP 8.2' => ['null', 8_01_00, null, false];
        yield 'null' => ['null', 8_02_00, 'null', true];
        yield 'nullable true before PHP 8.2' => ['true|null', 8_01_00, 'bool|null', false];
        yield 'nullable true' => ['true|null', 8_02_00, 'true|null', true];
        yield 'nullable false' => ['false|null', 8_02_00, 'false|null', true];
        yield 'string|true before PHP 8.2' => ['string|true', 8_01_00, 'string|bool', false];
        yield 'string|true' => ['string|true', 8_02_00, 'string|true', true];
        yield 'string|false' => ['string|false', 8_02_00, 'string|false', true];
        yield 'string|false before PHP 8.2' => ['string|false', 8_00_00, 'string|false', true];
        yield 'nullable false before PHP 8.2' => ['false|null', 8_01_00, 'bool|null', false];
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     * @psalm-pure
     */
    public static function nativeDeclarationProvider(): iterable
    {
        foreach ([
            'iterable' => [7_00_00, 7_01_00],
            'void' => [7_00_00, 7_01_00],
            'object' => [7_01_00, 7_02_00],
            'false' => [7_04_00, 8_00_00],
            'mixed' => [7_04_00, 8_00_00],
            'never' => [8_00_00, 8_01_00],
            'true' => [8_01_00, 8_02_00],
        ] as $name => [$version_before, $version]) {
            yield "$name before it is a native type" => [$name, $version_before, true];
            yield "native $name" => [$name, $version, false];
        }

        yield 'null' => ['null', 7_00_00, false];
        yield 'numeric' => ['numeric', 8_05_00, true];
        yield 'resource' => ['resource', 8_05_00, true];
        yield 'scalar' => ['scalar', 8_05_00, true];
    }

    #[DataProvider('nativeDeclarationProvider')]
    public function testNativeDeclaration(string $name, int $php_version_id, bool $is_class): void
    {
        $type = Type::parseString($name, $php_version_id)->getSingleAtomic();

        self::assertSame($is_class, $type instanceof TNamedObject);
        self::assertNotInstanceOf(TNamedObject::class, Type::parseString($name)->getSingleAtomic());
    }

    public function testReplaceClassBoundingTheTemplateOfAClassString(): void
    {
        $type = Type::parseString(
            'class-string<T>',
            null,
            ['T' => ['Foo' => new Union([new TNamedObject('OldName')])]],
        )->replaceClassLike('OldName', 'NewName');

        $this->assertSame('class-string<T:Foo as NewName>', $type->getId());
        $this->assertSame('class-string<T>', $type->toNamespacedString(null, [], null, false));
    }

    public function testReplaceClassInTheKeysOfAShape(): void
    {
        $shape = Type::parseString('array{OldName::class?: OldName, Other::class: int, ...}');
        $shapes = Type::parseString('array{OldName::class: int}|array{other: string}');
        $never = Type::parseString('array{OldName::class?: never, NewName::class?: never}');

        $this->assertSame(
            'array{NewName::class?: NewName, Other::class: int, ...<array-key, mixed>}',
            $shape->replaceClassLike('OldName', 'NewName')->getId(),
        );
        $this->assertSame(
            'array{OldName: int}',
            Type::parseString('array{OldName: int}')->replaceClassLike('OldName', 'NewName')->getId(),
        );
        $this->assertSame(
            'array{NewName::class: int}|array{other: string}',
            $shapes->replaceClassLike('OldName', 'NewName')->getId(),
        );
        $this->assertSame($shapes, $shapes->replaceClassLike('Unused', 'NewName'));
        $this->assertSame($never, $never->replaceClassLike('OldName', 'NewName'));
    }

    #[DataProvider('shapeWithTwoNamesOfOneClassProvider')]
    public function testReplaceClassInTheKeysOfAShapeThatHasTheNewName(string $shape, string $replaced): void
    {
        $type = Type::parseString($shape)->replaceClassLike('OldName', 'NewName');

        $this->assertSame(Type::parseString($replaced)->getId(), $type->getId());
        $this->assertTrue($type->isSameAs(Type::parseString($replaced)));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function shapeWithTwoNamesOfOneClassProvider(): iterable
    {
        yield 'both required' => [
            'array{OldName::class: int, NewName::class: string}',
            'array{NewName::class: int|string}',
        ];
        yield 'one optional' => [
            'array{OldName::class?: int, NewName::class: string}',
            'array{NewName::class: int|string}',
        ];
        yield 'both optional' => [
            'array{OldName::class?: int, NewName::class?: string}',
            'array{NewName::class?: int|string}',
        ];
        yield 'both optional in a non-empty array' => [
            'non-empty-array{OldName::class?: int, NewName::class?: string}',
            'array{NewName::class: int|string}',
        ];
        yield 'a string key' => [
            'array{OldName::class: int, NewName: string}',
            'array{NewName::class: int|string}',
        ];
        yield 'unsealed' => [
            'array{OldName::class: int, NewName::class: string, ...<string, bool>}',
            'array{NewName::class: int|string, ...<string, bool>}',
        ];
        yield 'two shapes that become one' => [
            'array{OldName::class: int}|array{NewName::class: string}',
            'array{NewName::class: int|string}',
        ];
        yield 'two shapes that become one with an optional key' => [
            'array{OldName::class?: int}|array{NewName::class: string}',
            'array{NewName::class?: int|string}',
        ];
        yield 'two shapes that stay apart' => [
            'array{OldName::class: int, a: int}|array{NewName::class: string, b: string}',
            'array{NewName::class: int, a: int}|array{NewName::class: string, b: string}',
        ];
        yield 'two shapes beside the empty array' => [
            'array{}|array{OldName::class: int, a: int}|array{NewName::class: string, b: string}',
            'array{}|array{NewName::class: int, a: int}|array{NewName::class: string, b: string}',
        ];
        yield 'a string key of another shape' => [
            'array{OldName::class: int, a: int}|array{OldName: string, b: string}',
            'array{NewName::class: int, a: int}|array{OldName: string, b: string}',
        ];
    }

    #[DataProvider('nativeTypeProvider')]
    public function testNativeType(string $string, int $php_version_id, ?string $php_type, bool $fully_expressed): void
    {
        $type = Type::parseString($string);

        self::assertSame($php_type, $type->toPhpString(null, [], null, $php_version_id));
        self::assertSame($fully_expressed, $type->canBeFullyExpressedInPhp($php_version_id));
    }
}
