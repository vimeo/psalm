<?php

declare(strict_types=1);

namespace Psalm\Tests\Plugin;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Init\ConfigChange;
use Psalm\Plugin\ConfigElement;

final class ConfigElementTest extends TestCase
{
    public function testAnElementNamedTwiceIsOneChange(): void
    {
        $psalm = new ConfigElement('psalm');
        $psalm->set('findUnusedCode', true)->set('findUnusedCode', false)->set('threads', 4)->set('phpVersion', null);
        $psalm->child('projectFiles')->child('directory', ['name' => './app/']);
        $psalm->child('projectFiles')->child('directory', ['name' => './app/', 'ignoreTypeStats' => true]);
        $psalm->child('stubs')->child('file', ['name' => 'a']);
        $psalm->child('stubs')->child('file', ['class' => 'a']);
        // only a way to another element
        $psalm->child('plugins');
        $psalm->child('taintAnalysis')->child('ignoreFiles');

        self::assertEquals([
            new ConfigChange([], ['findUnusedCode' => 'false']),
            new ConfigChange([], ['threads' => '4']),
            new ConfigChange([], ['phpVersion' => null]),
            new ConfigChange(
                [['projectFiles', [], ''], ['directory', ['name' => 'app'], '']],
                ['ignoreTypeStats' => 'true'],
            ),
            new ConfigChange([['stubs', [], ''], ['file', ['name' => 'a'], '']]),
            new ConfigChange([['stubs', [], ''], ['file', ['class' => 'a'], '']]),
        ], $psalm->getChanges());
    }

    public function testAClassHasOneNameButNotInTheOptionsOfAPlugin(): void
    {
        $psalm = new ConfigElement('psalm');
        $psalm->child('ignoreExceptions')->child('class', ['name' => '\Acme\E'])->set('onlyGlobalScope', true);
        $psalm->child('ignoreExceptions')->child('class', ['name' => 'Acme\E'])->set('onlyGlobalScope', false);
        $plugin = $psalm->child('plugins')->child('pluginClass', ['class' => '\Acme\P']);
        $plugin->child('class', ['name' => 'A']);
        $plugin->child('class', ['name' => '\A']);

        $path = [['plugins', [], ''], ['pluginClass', ['class' => 'Acme\P'], '']];
        self::assertEquals([
            new ConfigChange(
                [['ignoreExceptions', [], ''], ['class', ['name' => 'Acme\E'], '']],
                ['onlyGlobalScope' => 'false'],
            ),
            new ConfigChange([...$path, ['class', ['name' => 'A'], '']]),
            new ConfigChange([...$path, ['class', ['name' => '\A'], '']]),
        ], $psalm->getChanges());
    }

    public function testAddsAnOptionThatIsThere(): void
    {
        $psalm = new ConfigElement('psalm');
        $plugin = $psalm->child('plugins')->child('pluginClass', ['class' => 'P']);
        $plugin->add('replace', ['name' => 'a'])->set('name', 'b')->child('to', text: 'c');
        $plugin->add('replace', ['name' => 'b']);
        $plugin->add('replace')->remove();

        $path = [['plugins', [], ''], ['pluginClass', ['class' => 'P'], '']];
        $replace = [...$path, ['replace', [], '']];
        self::assertEquals([
            new ConfigChange($replace, ['name' => 'b'], is_added: true, children: [
                new ConfigChange([...$replace, ['to', [], 'c']]),
            ]),
            new ConfigChange($replace, ['name' => 'b'], is_added: true),
        ], $psalm->getChanges());
    }

    /**
     * @return iterable<string, array{Closure(ConfigElement): mixed, string}>
     */
    public static function provideInvalidCalls(): iterable
    {
        yield 'a name with a space' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('foo bar'),
            '"foo bar" is not the name of an element or attribute',
        ];
        yield 'an attribute that is markup' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('a="1" b', true),
            'is not the name of an element or attribute',
        ];
        yield 'a prefix' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('xi:include', ['href' => 'a.xml']),
            '"xi:include" is not the name',
        ];
        yield 'a namespace' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('include', ['xmlns' => 'http://www.w3.org/2001/XInclude']),
            '"xmlns" is not the name',
        ];
        yield 'a line break' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('name', "a\nb"),
            'A value must be one line of UTF-8 without control characters',
        ];
        yield 'another encoding' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('a', text: "\xe9"),
            'A value must be one line of UTF-8',
        ];
        yield 'the end of a comment' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('stubs')->comment('a --> b'),
            'An XML comment cannot contain "--"',
        ];
        yield 'an element that cannot be repeated' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('projectFiles')->add('directory', ['name' => 'a']),
            'Only the options in <pluginClass> can repeat an element: use child() for <directory>',
        ];
        yield 'another name for an element' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('pluginClass')->child('option', ['name' => 'a'])->set('name', 'b'),
            'The attribute "name" says which <option> is meant: give it to child()',
        ];
        yield 'a name for an element without one' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('stubs')->child('file')->set('name', 'b'),
            'The attribute "name" says which <file> is meant: give it to child()',
        ];
    }

    /**
     * @param Closure(ConfigElement): mixed $configure
     */
    #[DataProvider('provideInvalidCalls')]
    public function testRejectsWhatIsNoXml(Closure $configure, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $configure(new ConfigElement('psalm'));
    }
}
