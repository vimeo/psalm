<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;

final class ExceptionCodeTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'RuntimeException' => [
            'code' => '<?php
                /** @var \RuntimeException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'CustomRuntimeException' => [
            'code' => '<?php
                class CustomRuntimeException extends \RuntimeException {}

                /** @var CustomRuntimeException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int'],
        ];
        yield 'LogicException' => [
            'code' => '<?php
                /** @var \LogicException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int'],
        ];
        yield 'PDOException' => [
            'code' => '<?php
                /** @var \PDOException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'CustomPDOException' => [
            'code' => '<?php
                class StorageException extends \PDOException {}
                final class DuplicateKeyException extends StorageException {}

                /** @var StorageException $e */
                $code = $e->getCode();
                /** @var DuplicateKeyException $e */
                $grandchild_code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string', '$grandchild_code' => 'int|string'],
        ];
        yield 'compareCodeOfCustomPDOExceptionWithSqlState' => [
            'code' => '<?php
                final class StorageException extends PDOException {}

                function isDuplicate(StorageException $e): bool
                {
                    return $e->getCode() === "23000";
                }
            ',
        ];
        yield 'codeInsideCustomPDOException' => [
            'code' => '<?php
                class StorageException extends PDOException
                {
                    public function isDuplicate(): bool
                    {
                        return $this->getCode() === "23000";
                    }
                }
            ',
        ];
        yield 'IntersectionWithPDOException' => [
            'code' => '<?php
                interface Marker extends \Throwable {}

                /** @var Marker&\PDOException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'compareCodeOfIntersectionWithPDOExceptionWithSqlState' => [
            'code' => '<?php
                interface Marker extends \Throwable {}

                function isDuplicate(Marker $e): bool
                {
                    return $e instanceof \PDOException && $e->getCode() === "23000";
                }
            ',
        ];
        yield 'IntersectionOfPDOExceptionWithAnInterface' => [
            'code' => '<?php
                interface Marker extends \Throwable {}

                /** @var \PDOException&Marker $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'IntersectionWithChildOfPDOException' => [
            'code' => '<?php
                interface Marker extends \Throwable {}
                class StorageException extends \PDOException {}

                /** @var Marker&StorageException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'IntersectionWithoutPDOException' => [
            'code' => '<?php
                interface Marker extends \Throwable {}

                /** @var Marker&\LogicException $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int'],
        ];
        yield 'CustomThrowable' => [
            'code' => '<?php
                interface CustomThrowable extends \Throwable {}

                /** @var CustomThrowable $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int'],
        ];
        yield 'Throwable' => [
            'code' => '<?php
                /** @var \Throwable $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
        yield 'Exception' => [
            'code' => '<?php
                /** @var \Exception $e */
                $code = $e->getCode();
            ',
            'assertions' => ['$code' => 'int|string'],
        ];
    }

    public function testGetCodeOfAnIntersectionWithAnUndefinedClassReportsIt(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface Marker extends \Throwable {}

                function f(): void
                {
                    /** @var Marker&UnknownThing $e */
                    $e = g();
                    $e->getCode();
                }

                /** @return mixed */
                function g() { return null; }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertContains(
            'UndefinedDocblockClass',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }
}
