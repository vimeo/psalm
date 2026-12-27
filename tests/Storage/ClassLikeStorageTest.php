<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\TaintKind;

use function array_map;

final class ClassLikeStorageTest extends TestCase
{
    public function testTheVarianceOfATemplateFollowsBothVarianceArrays(): void
    {
        $storage = new ClassLikeStorage('C');
        // as a plugin writes them: template_covariants stays where covariance is read from
        $storage->template_covariants = [0 => false, 1 => true, 3 => true];
        $storage->template_contravariants = [2 => true, 3 => true];

        self::assertSame(
            [
                TemplateVariance::Invariant,
                TemplateVariance::Covariant,
                TemplateVariance::Contravariant,
                TemplateVariance::Contravariant,
                TemplateVariance::Invariant,
            ],
            array_map($storage->getTemplateVariance(...), [0, 1, 2, 3, 4]),
        );
    }

    public function testThePropertyReadTaintSourcesOfSeveralPluginsAddUp(): void
    {
        $storage = new ClassLikeStorage('C');
        $storage->addPropertyReadTaintSource('email', TaintKind::PII);
        $storage->addPropertyReadTaintSource('email', 0);
        $storage->addPropertyReadTaintSource('email', TaintKind::INPUT_HTML);
        $storage->addPropertyReadTaintSource('phone', 0);
        $storage->addPropertyReadTaintSource('phone', TaintKind::PII);
        $storage->addPropertyReadTaintSource('nick', 0);

        self::assertSame(
            ['email' => TaintKind::PII | TaintKind::INPUT_HTML, 'phone' => TaintKind::PII, 'nick' => 0],
            $storage->declared_plugin_property_taint_sources,
        );
    }

    #[TestWith([''])]
    #[TestWith(['$email'])]
    public function testAPropertyReadTaintSourceNeedsAPropertyNameWithoutDollar(string $property_name): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ClassLikeStorage('C'))->addPropertyReadTaintSource($property_name, TaintKind::PII);
    }
}
