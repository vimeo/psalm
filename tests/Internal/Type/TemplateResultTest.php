<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Type;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

final class TemplateResultTest extends TestCase
{
    public function testExtendedParamsAreFollowedThroughClassesInBetween(): void
    {
        $result = TemplateResult::fromExtendedParams([
            'Base' => ['T' => self::getTemplate('U', 'Middle')],
            'Middle' => ['U' => self::getTemplate('V', 'Child')],
        ]);

        self::assertSame('V:Child as mixed', $result->lower_bounds['T']['Base'][0]->type->getId());
        self::assertSame('V:Child as mixed', $result->lower_bounds['U']['Middle'][0]->type->getId());
    }

    public function testExtendedParamsOfClassesExtendingEachOther(): void
    {
        $result = TemplateResult::fromExtendedParams([
            'A' => ['T' => self::getTemplate('T', 'B')],
            'B' => ['T' => self::getTemplate('T', 'A')],
        ]);

        self::assertSame('T:A as mixed', $result->lower_bounds['T']['A'][0]->type->getId());
    }

    /**
     * @psalm-pure
     */
    private static function getTemplate(string $name, string $class): Union
    {
        return new Union([new TTemplateParam($name, Type::getMixed(), $class)]);
    }
}
