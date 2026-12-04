<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Fork\ReferenceBatch;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceProvider;

use function iterator_to_array;

final class ReferenceBatchTest extends TestCase
{
    public function testSplitsReferencesToTheSameMethodAcrossBatches(): void
    {
        $provider = new FileReferenceProvider(new FileProvider());
        $provider->setMethodDependencies([]);
        $provider->setMethodParamUses([]);

        try {
            for ($i = 0; $i < 1025; ++$i) {
                $caller = 'child' . $i . '::method';
                $provider->addMethodDependencyToClassMember($caller, 'parent::method');
                $provider->addMethodParamUse('parent::method', 0, $caller);
            }

            $dependencies = $provider->getAllMethodDependencies();
            $uses = $provider->getAllMethodParamUses();
            $batches = iterator_to_array(ReferenceBatch::collect($provider));
            $this->assertCount(3, $batches);

            $provider->setMethodDependencies([]);
            $provider->setMethodParamUses([]);
            $batches[0]->mergeInto($provider);
            $this->assertCount(1024, $provider->getAllMethodDependencies()['parent::method']);
            $batches[1]->mergeInto($provider);
            $batches[2]->mergeInto($provider);

            $this->assertEquals($dependencies, $provider->getAllMethodDependencies());
            $this->assertEquals($uses, $provider->getAllMethodParamUses());
        } finally {
            $provider->setMethodDependencies([]);
            $provider->setMethodParamUses([]);
        }
    }
}
