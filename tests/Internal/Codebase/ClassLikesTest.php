<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Override;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Tests\TestCase;
use ReflectionClass;

use function array_unique;
use function array_values;
use function file_get_contents;
use function is_a;
use function sort;

use const PHP_VERSION_ID;

final class ClassLikesTest extends TestCase
{
    private ClassLikes $classlikes;

    private ClassLikeStorageProvider $storage_provider;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->classlikes = $this->project_analyzer->getCodebase()->classlikes;
        $this->storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;
    }

    public function testWillDetectClassImplementingAliasedInterface(): void
    {
        $this->classlikes->addClassAlias('Foo', 'Bar');

        $classStorage = new ClassLikeStorage('Baz');
        $classStorage->class_implements['bar'] = 'Bar';

        $this->storage_provider->addMore(['baz' => $classStorage], [], PHP_VERSION_ID);

        self::assertTrue($this->classlikes->classImplements('Baz', 'Foo'));
    }

    public function testWillResolveAliasedAliases(): void
    {
        $this->classlikes->addClassAlias('Foo', 'Bar');
        $this->classlikes->addClassAlias('Bar', 'Baz');
        $this->classlikes->addClassAlias('Baz', 'Qoo');

        self::assertSame('Foo', $this->classlikes->getUnAliasedName('Qoo'));
    }

    public function testUnAliasedNameInLowercase(): void
    {
        self::assertSame('foo', $this->classlikes->getUnAliasedNameLc('Foo'));

        $this->classlikes->addClassAlias('Foo', 'Bar');
        $this->classlikes->addClassAlias('Bar', 'Baz');

        self::assertSame('foo', $this->classlikes->getUnAliasedNameLc('BAZ'));
        self::assertSame('foo', $this->classlikes->getUnAliasedNameLc('baz'));
        self::assertSame('qoo', $this->classlikes->getUnAliasedNameLc('Qoo'));
    }

    public function testAliasedClassExists(): void
    {
        $this->classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addClassAlias('Foo', 'Bar');

        self::assertTrue($this->classlikes->classExists('BAR'));
        self::assertFalse($this->classlikes->classExists('Baz'));
    }

    public function testAliasExtendsTheParentOfItsClass(): void
    {
        $this->classlikes->addClassAlias('Foo', 'Bar');

        $class_storage = new ClassLikeStorage('Foo');
        $class_storage->parent_classes['parentclass'] = 'ParentClass';

        $this->storage_provider->addMore(['foo' => $class_storage], [], PHP_VERSION_ID);

        self::assertTrue($this->classlikes->classExtends('BAR', 'ParentClass'));
    }

    public function testThreadDataCarriesAliases(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $worker_classlikes = new ClassLikes(
            $codebase->config,
            $this->storage_provider,
            $codebase->file_reference_provider,
            $codebase->scanner,
        );
        $worker_classlikes->addClassAlias('Foo', 'Bar');

        $this->classlikes->addThreadData($worker_classlikes->getThreadData());

        self::assertSame('Foo', $this->classlikes->getUnAliasedName('Bar'));
    }

    public function testAliasesOfEachOtherKeepTheWrittenName(): void
    {
        $this->classlikes->addClassAlias('Foo', 'Bar');
        $this->classlikes->addClassAlias('Bar', 'Foo');

        self::assertSame('Bar', $this->classlikes->getUnAliasedName('Bar'));

        $this->classlikes->addFullyQualifiedClassName('Bar');
        $this->classlikes->addNeverDeclaredClassLike('bar');

        self::assertSame('Bar', $this->classlikes->getUnAliasedName('Bar'));

        $this->classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addNeverDeclaredClassLike('foo');

        self::assertSame('Bar', $this->classlikes->getUnAliasedName('Bar'));
        self::assertSame('Foo', $this->classlikes->getUnAliasedName('Foo'));
    }

    public function testThreadDataCarriesNeverDeclaredClassLikes(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $worker_classlikes = new ClassLikes(
            $codebase->config,
            $this->storage_provider,
            $codebase->file_reference_provider,
            $codebase->scanner,
        );
        $worker_classlikes->addFullyQualifiedClassName('Bar');
        $worker_classlikes->addNeverDeclaredClassLike('bar');
        $this->classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addClassAlias('Foo', 'Bar');

        $this->classlikes->addThreadData($worker_classlikes->getThreadData());

        self::assertSame('Foo', $this->classlikes->getUnAliasedName('Bar'));
    }

    public function testRemovedClassLikeMayBeDeclaredAgain(): void
    {
        $this->classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addClassAlias('Foo', 'Bar');
        $this->classlikes->addFullyQualifiedClassName('Bar');
        $this->classlikes->addNeverDeclaredClassLike('bar');

        $this->classlikes->removeClassLike('Bar');
        $this->classlikes->addFullyQualifiedClassName('Bar');

        self::assertSame('Bar', $this->classlikes->getUnAliasedName('Bar'));
    }

    public function testEnumRegisteredAgainAsTraitIsNoLongerAnEnum(): void
    {
        $this->classlikes->addFullyQualifiedEnumName('Foo');
        $this->classlikes->addFullyQualifiedTraitName('Foo');

        self::assertFalse($this->classlikes->enumExists('Foo'));
        self::assertTrue($this->classlikes->traitExists('Foo'));
    }

    public function testTraitDoesNotHaveEnumCasing(): void
    {
        $this->classlikes->addFullyQualifiedTraitName('Foo');

        self::assertFalse($this->classlikes->enumHasCorrectCasing('Foo'));
        self::assertTrue($this->classlikes->traitHasCorrectCasing('Foo'));
        self::assertFalse($this->classlikes->traitHasCorrectCasing('FOO'));
    }

    public function testLastRegisteredKindWins(): void
    {
        $this->classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addFullyQualifiedInterfaceName('Foo');

        self::assertFalse($this->classlikes->classExists('Foo'));
        self::assertTrue($this->classlikes->interfaceExists('Foo'));
        // every spelling keeps the kinds it was registered with
        self::assertTrue($this->classlikes->classHasCorrectCasing('Foo'));
        self::assertTrue($this->classlikes->interfaceHasCorrectCasing('Foo'));
    }

    public function testUnknownClassLikeDoesNotExist(): void
    {
        self::assertFalse($this->classlikes->classExists('Unknown'));
        self::assertFalse($this->classlikes->classExists('Unknown'));
        self::assertFalse($this->classlikes->interfaceExists('Unknown'));
        self::assertFalse($this->classlikes->enumExists('Unknown'));
        self::assertFalse($this->classlikes->traitExists('Unknown'));
    }

    public function testClassLikeWithoutStorageExists(): void
    {
        $this->classlikes->addFullyQualifiedClassName('NoStorage');

        self::assertTrue($this->classlikes->classExists('nostorage'));
        self::assertFalse($this->classlikes->interfaceExists('NoStorage'));
    }

    public function testRemovedClassLikeNoLongerExists(): void
    {
        $this->classlikes->addFullyQualifiedEnumName('Foo');
        $this->classlikes->removeClassLike('Foo');

        self::assertFalse($this->classlikes->enumExists('Foo'));
        self::assertFalse($this->classlikes->enumHasCorrectCasing('Foo'));
        self::assertFalse($this->classlikes->doesClassLikeExist('foo'));
    }

    public function testThreadDataKeepsTheKindsOfEveryWorker(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $worker_classlikes = new ClassLikes(
            $codebase->config,
            $this->storage_provider,
            $codebase->file_reference_provider,
            $codebase->scanner,
        );
        $worker_classlikes->addFullyQualifiedClassName('Foo');
        $this->classlikes->addFullyQualifiedInterfaceName('Foo');
        $this->classlikes->addFullyQualifiedTraitName('Bar');

        $this->classlikes->addThreadData($worker_classlikes->getThreadData());

        self::assertTrue($this->classlikes->classExists('Foo'));
        self::assertTrue($this->classlikes->interfaceExists('Foo'));
        self::assertTrue($this->classlikes->classHasCorrectCasing('Foo'));
        self::assertTrue($this->classlikes->interfaceHasCorrectCasing('Foo'));
        self::assertTrue($this->classlikes->traitExists('Bar'));
        self::assertFalse($this->classlikes->classExists('Bar'));
    }

    /**
     * A run of some files keeps the baseline entries of these issues, so one that consolidateAnalyzedData() reports
     * and the list lacks makes such a run report its entries as unused
     */
    public function testConsolidatedDataIssuesAreTheIssuesClassLikesReports(): void
    {
        $file_name = (string) (new ReflectionClass(ClassLikes::class))->getFileName();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $stmts = (new NodeTraverser(new NameResolver()))->traverse(
            $parser->parse((string) file_get_contents($file_name)) ?? [],
        );

        $reported = [];

        foreach ((new NodeFinder())->findInstanceOf($stmts, New_::class) as $new) {
            if ($new->class instanceof Name && is_a($new->class->toString(), CodeIssue::class, true)) {
                $reported[] = $new->class->toString();
            }
        }

        $reported = array_values(array_unique($reported));
        sort($reported);
        $listed = ClassLikes::CONSOLIDATED_DATA_ISSUES;
        sort($listed);

        self::assertSame($listed, $reported);
    }

    public function testMatchingClassLikeNamesListsClassesThenInterfaces(): void
    {
        $this->classlikes->addFullyQualifiedInterfaceName('Ns\FooInterface');
        $this->classlikes->addFullyQualifiedClassName('Ns\FooClass');
        $this->classlikes->addFullyQualifiedTraitName('Ns\FooTrait');
        $this->classlikes->addFullyQualifiedEnumName('Ns\FooEnum');

        self::assertSame(
            ['Ns\FooClass', 'Ns\FooInterface'],
            $this->classlikes->getMatchingClassLikeNames('\Ns\Foo'),
        );
    }
}
