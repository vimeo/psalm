<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Comment\Doc;
use Psalm\Internal\PhpVisitor\Reflector\ClassLikeDocblockParser;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Storage\Capabilities;
use Psalm\Storage\TemplateVariance;

use function array_column;
use function array_map;
use function array_values;
use function get_object_vars;

final class ClassLikeDocblockParserTest extends TestCase
{
    public function testDocblockDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 */
';
        $php_parser_doc = new Doc($doc);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);

        $this->assertSame('Some Description', $class_docblock->description);
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('providerMalformedTag')]
    public function testMalformedTagLeavesTheOtherTags(string $tag, string $message): void
    {
        $class_docblock = ClassLikeDocblockParser::parse(new Doc('/**
 * ' . $tag . '
 * @template T
 * @extends A<T>
 * @implements B<T>
 * @mixin C
 * @property int $p
 * @method int m()
 * @psalm-import-type Row from D
 * @psalm-immutable
 * @psalm-suppress MixedReturnStatement
 */'));

        $this->assertCount(1, $class_docblock->errors);
        $this->assertStringStartsWith($message, $class_docblock->errors[0]->getMessage());

        $this->assertSame(['T'], array_column($class_docblock->templates, 'name'));
        $this->assertSame(['A<T>'], $class_docblock->template_extends);
        $this->assertSame(['B<T>'], $class_docblock->template_implements);
        $this->assertSame(['C'], $class_docblock->mixins);
        $this->assertSame(
            [['name' => '$p', 'type' => 'int', 'tag' => 'property']],
            array_map(
                static fn(array $property): array => [
                    'name' => $property['name'],
                    'type' => $property['type'],
                    'tag' => $property['tag'],
                ],
                $class_docblock->properties,
            ),
        );
        $this->assertSame(['int m()'], array_column($class_docblock->methods, 'entry'));
        $this->assertSame([['Row', 'from', 'D']], array_column($class_docblock->imported_types, 'parts'));
        $this->assertSame(Capabilities::MUTATION_FREE, $class_docblock->capabilities);
        $this->assertSame(['MixedReturnStatement'], array_values($class_docblock->suppressed_issues));
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     * @psalm-pure
     */
    public static function providerMalformedTag(): iterable
    {
        yield 'extends' => ['@extends A<int]>', 'Invalid string'];
        yield 'implements' => ['@implements A<int]>', 'Invalid string'];
        yield 'requireExtends' => ['@psalm-require-extends A<int]>', 'Invalid string'];
        yield 'requireImplements' => ['@psalm-require-implements A<int]>', 'Invalid string'];
        yield 'yield' => ['@psalm-yield A<int]>', 'Invalid string'];
        yield 'inheritors' => ['@psalm-inheritors A<int]>', 'Invalid string'];
        yield 'mixin' => ['@mixin', '@mixin annotation used without specifying class'];
        yield 'importType' => ['@psalm-import-type A<int]>', 'Invalid string'];
        yield 'property' => ['@property array<int]> $q', 'Invalid string'];
        yield 'propertyWithoutName' => ['@property int', 'Badly-formatted @property'];
        yield 'propertyRead' => ['@psalm-property-read int $1', 'Badly-formatted @property name'];
        yield 'internal' => ['@psalm-internal', 'psalm-internal annotation used without'];
        yield 'taintPropertyBag' => ['@psalm-taint-property-bag properties', '@psalm-taint-property-bag "properties"'];
        yield 'namedArguments' => [
            "@no-named-arguments\n * @arguments-by-name",
            '@no-named-arguments and @arguments-by-name cannot be used together',
        ];
    }

    public function testMalformedPropertyDoesNotSealTheProperties(): void
    {
        $sealed = ClassLikeDocblockParser::parse(new Doc("/**\n * @property int \$p\n */"));
        $this->assertTrue($sealed->sealed_properties);

        $unreadable = ClassLikeDocblockParser::parse(
            new Doc("/**\n * @property int \$p\n * @property array<int]> \$q\n */"),
        );
        $this->assertNull($unreadable->sealed_properties);
    }

    public function testPreferPsalmPrefixedAnnotationsOverPhpstanOnes(): void
    {
        $doc = '/**
 * @psalm-template-covariant T of string
 * @phpstan-template T of int
 */
';
        $php_parser_doc = new Doc($doc);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);
        $this->assertSame(
            [['T', 'string', null, null, TemplateVariance::Covariant, 33, 0]],
            self::getTemplates($class_docblock->templates),
        );
    }

    public function testTemplateDefaults(): void
    {
        $doc = '/**
 * @psalm-template TA of int = 5
 * @phpstan-template TA = 6
 * @phpstan-template TB = \'a=b\'
 * @template-covariant TC of callable(int=): void = callable(int=): void
 * @template TD of array{x?: int} = array{x?: int} description text
 * @template TE of string
 */
';
        $php_parser_doc = new Doc($doc, 10);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);

        $this->assertSame(
            [
                ['TA', 'int', null, '5', TemplateVariance::Invariant, 23, 11],
                ['TB', null, null, '\'a=b\'', TemplateVariance::Invariant, 86, 13],
                ['TC', 'callable(int=): void', null, 'callable(int=): void', TemplateVariance::Covariant, 120, 14],
                ['TD', 'array{x?: int}', null, 'array{x?: int}', TemplateVariance::Invariant, 183, 15],
                ['TE', 'string', null, null, TemplateVariance::Invariant, 251, 16],
            ],
            self::getTemplates($class_docblock->templates),
        );
    }

    public function testTemplateDefaultsWithEscapedQuotesAndEmptyDefault(): void
    {
        $doc = <<<'DOC'
            /**
             * @template TA of 'a\'=b'
             * @template TB of "c\"=d" = "c\"=d"
             * @template TC of 'e\\' = 'e\\'
             * @template TD of "f\\" description = text
             * @template TE of int =
             * @template TF of string
             */
            DOC;
        $class_docblock = ClassLikeDocblockParser::parse(new Doc($doc, 10));

        $this->assertSame(
            [
                ['TA', '\'a\\\'=b\'', null, null, TemplateVariance::Invariant, 17, 11],
                ['TB', '"c\\"=d"', null, '"c\\"=d"', TemplateVariance::Invariant, 44, 12],
                ['TC', '\'e\\\\\'', null, '\'e\\\\\'', TemplateVariance::Invariant, 81, 13],
                ['TD', '"f\\\\"', null, null, TemplateVariance::Invariant, 114, 14],
                ['TE', 'int', null, '', TemplateVariance::Invariant, 158, 15],
                ['TF', 'string', null, null, TemplateVariance::Invariant, 183, 16],
            ],
            self::getTemplates($class_docblock->templates),
        );
    }

    public function testTemplateLowerBounds(): void
    {
        $doc = <<<'DOC'
            /**
             * @template TA super Cat
             * @template TB of Animal super Cat = Animal the item
             * @template-covariant TC super Cat as Animal description
             * @template TD of array{super: int} super array{super: int}
             * @template TE super
             * @template TF of int of string
             */
            DOC;
        $class_docblock = ClassLikeDocblockParser::parse(new Doc($doc, 10));

        $this->assertSame(
            [
                ['TA', null, 'Cat', null, TemplateVariance::Invariant, 17, 11],
                ['TB', 'Animal', 'Cat', 'Animal', TemplateVariance::Invariant, 43, 12],
                ['TC', 'Animal', 'Cat', null, TemplateVariance::Covariant, 107, 13],
                ['TD', 'array{super: int}', 'array{super: int}', null, TemplateVariance::Invariant, 155, 14],
                ['TE', null, '', null, TemplateVariance::Invariant, 216, 15],
                ['TF', 'int', null, null, TemplateVariance::Invariant, 238, 16],
            ],
            self::getTemplates($class_docblock->templates),
        );
    }

    /**
     * @param list<TemplateTag> $templates
     * @return list<list<mixed>> the name, upper bound, lower bound, default, variance, offset and line of each
     * @psalm-pure
     */
    private static function getTemplates(array $templates): array
    {
        return array_map(
            static fn(TemplateTag $template): array => array_values(get_object_vars($template)),
            $templates,
        );
    }

    /**
     * @return iterable<array-key, array{annotation: string, expected: array}>
     * @psalm-pure
     */
    public static function providerMethodAnnotation(): iterable
    {
        $data = [
            'foo()' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [],
            ],
            'foo($a)' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [
                    'a' => ['type' => ''],
                ],
            ],
            'string foo()' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => false,
                'params' => [],
            ],
            'static string foo()' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => true,
                'params' => [],
            ],
            'string foo(string $a, int $b)' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => false,
                'params' => [
                    'a' => ['type' => 'string'],
                    'b' => ['type' => 'int'],
                ],
            ],
            'static string foo(string $a, int $b)' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => true,
                'params' => [
                    'a' => ['type' => 'string'],
                    'b' => ['type' => 'int'],
                ],
            ],
            'static foo()' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [],
            ],
            'static static foo()' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [],
            ],
            'static foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'static static foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'self foo()' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => false,
                'params' => [],
            ],
            'static self foo()' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => true,
                'params' => [],
            ],
            'self foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => false,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'static self foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => true,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            '(string|int)[] getArray()' => [
                'name' => 'getArray',
                'returnType' => 'array<array-key, int|string>',
                'is_static' => false,
                'params' => [],
            ],
            'static (string|int)[] getArray()' => [
                'name' => 'getArray',
                'returnType' => 'array<array-key, int|string>',
                'is_static' => true,
                'params' => [],
            ],
            '(callable() : string) getCallable()' => [
                'name' => 'getCallable',
                'returnType' => 'callable[impure]():string',
                'is_static' => false,
                'params' => [],
            ],
            'static (callable() : string) getCallable()' => [
                'name' => 'getCallable',
                'returnType' => 'callable[impure]():string',
                'is_static' => true,
                'params' => [],
            ],
            // Parenthesized union types in method parameters (issue #11730)
            'foo((int|string) $value)' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            '$this lock((int|string) $value)' => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            'void bar((int|string) $x, int $y)' => [
                'name' => 'bar',
                'returnType' => 'void',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                    'y' => ['type' => 'int'],
                ],
            ],
            'static $this lock((int|string) $value)' => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            'baz((int|string) $x) : bool' => [
                'name' => 'baz',
                'returnType' => 'bool',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                ],
            ],
            // String literal union types in parentheses (Laravel-style)
            "\$this lock(('none'|'shared'|'default'|'exclusive') \$value)" => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => "'default'|'exclusive'|'none'|'shared'"],
                ],
            ],
            // Multiple parenthesized union parameters
            'void qux((int|string) $x, (bool|null) $y)' => [
                'name' => 'qux',
                'returnType' => 'void',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                    'y' => ['type' => 'bool|null'],
                ],
            ],
        ];

        $res = [];
        foreach ($data as $key => $item) {
            $res[$key] = [
                'annotation' => $key,
                'expected' => $item,
            ];
        }

        return $res;
    }

    #[DataProvider('providerMethodAnnotation')]
    public function testMethodAnnotation(string $annotation, array $expected): void
    {
        $full_content = <<<EOF
            <?php
            /**
             * @method $annotation
             */
            class MyClass {}
            EOF;

        $this->addFile('somefile.php', $full_content);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();

        $class_storage = $codebase->classlike_storage_provider->get('MyClass');
        $methods = $expected['is_static']
            ? $class_storage->pseudo_static_methods
            : $class_storage->pseudo_methods;
        $method = array_values($methods)[0];

        $actual = [
            'name' => $method->cased_name,
            'returnType' => (string) $method->return_type,
            'is_static' => $method->is_static,
            'params' => [],
        ];
        foreach ($method->params as $param) {
            $actual['params'][$param->name] = [
                'type' => (string) $param->type,
            ];
        }

        $this->assertEquals($expected, $actual);
    }
}
