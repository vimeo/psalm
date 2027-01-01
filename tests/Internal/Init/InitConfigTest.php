<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Init;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Plugin\InitConfig;
use Psalm\Tests\TemporaryDirectory;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Filesystem;

use function mkdir;
use function touch;

final class InitConfigTest extends TestCase
{
    private string $dir = '';

    #[Override]
    protected function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('psalm_init_config_');
        mkdir($this->dir . '/config');
        touch($this->dir . '/artisan');
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function create(string $children): InitConfig
    {
        $xml = '<psalm xmlns="https://getpsalm.org/schema/config" findUnusedCode="true">' . $children . '</psalm>';

        return new InitConfig(new SimpleXMLElement($xml), $this->dir);
    }

    private static function assertChildren(string $expected, InitConfig $init): void
    {
        $xml = '<psalm xmlns="https://getpsalm.org/schema/config" findUnusedCode="true">' . $expected . '</psalm>';
        self::assertXmlStringEqualsXmlString($xml, (string) $init->xml->asXML());
    }

    public function testSetReplacesAValue(): void
    {
        $init = $this->create('');
        $init->set('findUnusedCode', false);
        $init->set('allConstantsGlobal', true);
        $init->set('phpVersion', '8.3');
        $init->set('threads', 4);

        self::assertXmlStringEqualsXmlString(
            '<psalm xmlns="https://getpsalm.org/schema/config" findUnusedCode="false" allConstantsGlobal="true"'
                . ' phpVersion="8.3" threads="4"/>',
            (string) $init->xml->asXML(),
        );
    }

    public function testAddsProjectFilesThatExistAndAreNotListed(): void
    {
        $init = $this->create('<projectFiles><directory name="src"/></projectFiles>');
        $init->addProjectFiles(['src', 'config', 'lang', 'artisan', 'config']);

        self::assertChildren(
            '<projectFiles><directory name="src"/><directory name="config"/><file name="artisan"/></projectFiles>',
            $init,
        );
    }

    public function testIgnoredFilesMayBeMissing(): void
    {
        $init = $this->create(
            '<projectFiles><ignoreFiles><directory name="vendor"/></ignoreFiles></projectFiles>',
        );
        $init->addIgnoreFiles(['vendor', 'node_modules', 'artisan']);

        self::assertChildren(
            '<projectFiles><ignoreFiles allowMissingFiles="true"><directory name="vendor"/>'
                . '<directory name="node_modules"/><file name="artisan"/></ignoreFiles></projectFiles>',
            $init,
        );
    }

    public function testKeepsTheHandlerOfAnIssue(): void
    {
        $init = $this->create('<issueHandlers><RedundantCast errorLevel="suppress"/></issueHandlers>');
        $init->addIssueHandler('RedundantCast', 'info');
        $init->addIssueHandler('ClassMustBeFinal', 'info');

        self::assertChildren(
            '<issueHandlers><RedundantCast errorLevel="suppress"/><ClassMustBeFinal errorLevel="info"/></issueHandlers>',
            $init,
        );
    }

    public function testCreatesTheSection(): void
    {
        $init = $this->create('');
        $init->addForbiddenFunctions(['dd', 'dump']);
        $init->addForbiddenFunctions(['dd', 'Acme\A::b']);
        $init->addIssueHandler('ClassMustBeFinal', 'info');

        self::assertChildren(
            '<forbiddenFunctions><function name="dd"/><function name="dump"/><function name="Acme\A::b"/>'
                . '</forbiddenFunctions><issueHandlers><ClassMustBeFinal errorLevel="info"/></issueHandlers>',
            $init,
        );
    }
}
