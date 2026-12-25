<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Psalm\Tests\TestCase;
use UnexpectedValueException;

final class FunctionsTest extends TestCase
{
    public function testFindStorageIsNullWhereGetStorageThrows(): void
    {
        $this->addFile('somefile.php', '<?php function declared(): void {}');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan('somefile.php');
        $codebase->scanFiles();

        $functions = $codebase->functions;

        $storage = $functions->findStorage(null, 'declared', 'somefile.php', 'somefile.php');
        $this->assertSame('declared', $storage?->cased_name);
        $this->assertSame($storage, $functions->getStorage(null, 'declared', 'somefile.php', 'somefile.php'));

        $this->assertNull($functions->findStorage(null, 'missing', 'somefile.php', 'somefile.php'));
        $this->assertNull($functions->findStorage(null, 'missing'));

        $codebase->file_storage_provider->get('somefile.php')->declaring_function_ids['broken'] = 'somefile.php';
        $this->assertNull($functions->findStorage(null, 'broken', 'somefile.php', 'somefile.php'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Expecting missing to have storage in somefile.php');
        $functions->getStorage(null, 'missing', 'somefile.php', 'somefile.php');
    }
}
