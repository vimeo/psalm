<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use Amp\Process\ProcessException;
use Closure;
use Composer\Autoload\ClassLoader;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Exception\ConfigCreationException;
use Psalm\Exception\ConfigException;
use Psalm\Internal\ConfigEditor;
use Psalm\Internal\TerminalText;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;
use Throwable;

use function array_any;
use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function implode;
use function ltrim;

use const PHP_EOL;

/**
 * The config `psalm --init` creates: the default one, with the changes of the plugins that keep it valid and safe
 *
 * @internal
 * @psalm-import-type Plugin from PluginFinder
 * @psalm-type PackageChange = array{package: string, change: ConfigChange}
 */
final class NewConfig
{
    /** @var list<string> */
    private array $report = [];

    /** @var array<string, non-empty-list<PackageChange>> by the reason */
    private array $refused = [];

    /** @var list<PackageChange> those that changed something */
    private array $applied = [];

    /**
     * @param non-empty-string $contents
     */
    private function __construct(private string $contents)
    {
    }

    /**
     * Leaves the config loaded for the analysis that picks the level. If the level is given, no class that a plugin
     * names is loaded here: see InitWorker.
     *
     * @param ?string $source_dir the directory given to `psalm --init`
     * @param ?int $level null if the analysis picks it: the config then has level 1
     * @param list<ClassLoader> $autoloaders
     * @throws ConfigCreationException
     */
    public static function create(
        string $current_dir,
        ?string $source_dir,
        ?int $level,
        string $vendor_dir,
        array $autoloaders,
    ): self {
        $no_source = null;
        try {
            $contents = Creator::getContents($current_dir, $source_dir, $level ?? 1, $vendor_dir);
        } catch (ConfigCreationException $no_source) {
            if ($source_dir !== null) {
                throw $no_source;
            }

            // a plugin may know the source
            $editor = ConfigEditor::edit(
                'the new config',
                Creator::getContents($current_dir, '.', $level ?? 1, $vendor_dir),
            );
            $editor->apply(new ConfigChange(
                [['projectFiles', [], ''], ['directory', ['name' => '.'], '']],
                removed: true,
            ));
            $contents = $editor->getContents();
        }

        try {
            $config = Config::loadFromXML($current_dir, $contents);
        } catch (Throwable $e) {
            if ($no_source !== null) {
                throw $no_source;
            }

            if ($level === null) {
                throw $e;
            }

            // the project has a problem that the next run reports: an invalid composer.json, for example
            return new self($contents);
        }
        $config->setComposerClassLoader($autoloaders);

        $source_paths = [];
        foreach ([...$config->getProjectDirectories(), ...$config->getProjectFiles()] as $path) {
            $path = Path::makeRelative($path, $current_dir);
            $source_paths[] = $path === '' ? '.' : $path;
        }

        $worker = new InitWorker($current_dir);
        try {
            $plugins = PluginFinder::find($config);
            $self = self::compose(
                $contents,
                $plugins,
                self::askPlugins($config, $plugins, $worker, $source_paths),
                static fn(string $original, string $changed): ?string
                    => $worker->check($source_dir, $original, $changed),
            );
        } catch (ProcessException $e) {
            $self = new self($contents);
            $self->report[] = TerminalText::toLine(
                'No plugin could be asked what the config needs: ' . $e->getMessage(),
            );
        } finally {
            $worker->stop();
        }

        if ($no_source !== null) {
            $files = (new SimpleXMLElement($self->contents))->projectFiles;
            if (!isset($files->directory) && !isset($files->file)) {
                throw $no_source;
            }
        }

        if ($level === null && $self->contents !== $contents) {
            Config::loadFromXML($current_dir, $self->contents);
        }

        return $self;
    }

    /**
     * @param array<string, Plugin> $plugins
     * @param list<string> $source_paths
     * @return array<string, PluginAnswer> by class
     * @throws ProcessException
     */
    private static function askPlugins(
        Config $config,
        array $plugins,
        InitWorker $worker,
        array $source_paths,
    ): array {
        if (!array_any(
            $plugins,
            static fn(array $plugin): bool => !$plugin['is_enabled']
                || PluginFinder::mayConfigureInit($config, $plugin['class']),
        )) {
            return [];
        }

        $answers = [];
        foreach ($plugins as ['class' => $class]) {
            $answers[$class] ??= $worker->ask($class, $source_paths);
        }

        return $answers;
    }

    /**
     * @param non-empty-string $contents
     * @param array<string, Plugin> $plugins by package, in an order that doesn't depend on composer.json
     * @param array<string, PluginAnswer> $answers by class
     * @param Closure(non-empty-string, non-empty-string): ?string $find_problem what is wrong with the second config,
     *     if anything: the first one is without the changes of the plugins
     */
    public static function compose(string $contents, array $plugins, array $answers, Closure $find_problem): self
    {
        $self = new self($contents);
        $self->edit(self::getEnablingChanges($plugins, $answers));
        $original = $self->contents;

        $changes = [];
        $notes = [];
        foreach ($plugins as $package => ['class' => $class, 'is_enabled' => $is_enabled]) {
            $answer = $answers[$class] ?? new PluginAnswer();
            foreach ($answer->changes as $change) {
                $changes[] = ['package' => $package, 'change' => $change];
            }
            if ($answer->error !== null) {
                $notes[] = $package . match (true) {
                    $answer->is_loadable => ' could not say what the config needs, so the config has none of its'
                        . ' settings: ',
                    $is_enabled => ' could not be loaded, and Psalm enables it: ',
                    default => ' could not be loaded, so the config leaves it out: ',
                } . $answer->error;
            }
            foreach ($answer->notes as $note) {
                $notes[] = $package . ': ' . $note;
            }
        }

        $self->applyAll(
            $self->withoutContradictions($changes),
            static fn(string $changed): ?string => $find_problem($original, $changed),
        );
        $self->report($notes);

        return $self;
    }

    /**
     * @param ?int $level the one the analysis picked, or null if it was given
     */
    public function getContents(?int $level = null): string
    {
        if ($level === null) {
            return $this->contents;
        }

        $editor = ConfigEditor::edit('the new config', $this->contents);
        $editor->setAttribute('errorLevel', (string) $level);

        return $editor->getContents();
    }

    /**
     * The issues whose level the config sets
     *
     * @return array<string, true>
     */
    public function getHandledIssues(): array
    {
        $issues = [];
        foreach ((new SimpleXMLElement($this->contents))->issueHandlers ?? [] as $handlers) {
            foreach ($handlers->children() ?? [] as $type => $_) {
                $issues[$type] = true;
            }
        }

        return $issues;
    }

    /**
     * What the plugins changed, what of it is not in the config, and what they have to say
     *
     * @psalm-capabilities read-props
     */
    public function getReport(): string
    {
        return implode('', array_map(static fn(string $line): string => $line . PHP_EOL, $this->report));
    }

    /**
     * Those that list the plugins Psalm doesn't enable itself
     *
     * @param array<string, Plugin> $plugins
     * @param array<string, PluginAnswer> $answers
     * @return list<PackageChange>
     * @psalm-pure
     */
    private static function getEnablingChanges(array $plugins, array $answers): array
    {
        $changes = [];
        foreach ($plugins as $package => $plugin) {
            $answer = $answers[$plugin['class']] ?? new PluginAnswer();
            // one that is only installed next to Psalm is for this project if it changes something
            if ($answer->is_loadable
                && !$plugin['is_enabled']
                && ($plugin['is_required'] || $answer->changes !== [])
            ) {
                $changes[] = ['package' => $package, 'change' => new ConfigChange(
                    [['plugins', [], ''], ['pluginClass', ['class' => ltrim($plugin['class'], '\\')], '']],
                )];
            }
        }

        return $changes;
    }

    /**
     * Leaves out the changes that two plugins disagree about: what Psalm does without them stays
     *
     * @param list<PackageChange> $changes
     * @return list<PackageChange>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function withoutContradictions(array $changes): array
    {
        $kept = [];
        foreach ($changes as $change) {
            $against = array_filter(
                $changes,
                static fn(array $other): bool => $other['package'] !== $change['package']
                    && $change['change']->isContradictedBy($other['change']),
            );
            if ($against === []) {
                $kept[] = $change;
            } else {
                $packages = array_unique(array_column($against, 'package'));
                $this->refused['against ' . implode(' and ', $packages)][] = $change;
            }
        }

        return $kept;
    }

    /**
     * Applies all the changes or, if the config is then not valid or not safe, each one that keeps it so
     *
     * @param list<PackageChange> $changes
     * @param Closure(non-empty-string): ?string $find_problem
     */
    private function applyAll(array $changes, Closure $find_problem): void
    {
        if ($this->apply($changes, $find_problem) === null) {
            return;
        }

        foreach ($changes as $change) {
            $problem = $this->apply([$change], $find_problem);
            if ($problem !== null) {
                $this->refused[$problem][] = $change;
            }
        }
    }

    /**
     * @param list<PackageChange> $changes
     * @param Closure(non-empty-string): ?string $find_problem
     * @return ?string why the config can't have the changes, if it can't
     */
    private function apply(array $changes, Closure $find_problem): ?string
    {
        $contents = $this->contents;
        $applied = $this->applied;
        try {
            $this->edit($changes);
            $problem = $this->contents === $contents ? null : $find_problem($this->contents);
        } catch (ConfigException $e) {
            $problem = $e->getMessage();
        }

        if ($problem !== null) {
            $this->contents = $contents;
            $this->applied = $applied;
        }

        return $problem;
    }

    /**
     * @param list<PackageChange> $changes
     * @throws ConfigException
     */
    private function edit(array $changes): void
    {
        $editor = ConfigEditor::edit('the new config', $this->contents);
        foreach ($changes as $change) {
            $before = $editor->getContents();
            $editor->apply($change['change']);
            if ($editor->getContents() !== $before) {
                $this->applied[] = $change;
            }
        }
        $this->contents = $editor->getContents();
    }

    /**
     * @param list<string> $notes
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function report(array $notes): void
    {
        foreach (self::describe($this->applied) as $package => $places) {
            $this->report[] = TerminalText::toLine('Changed by ' . $package . ':');
            foreach ($places as $place => $descriptions) {
                $this->report[] = '    ' . TerminalText::toLine($place . ': ' . implode(', ', $descriptions));
            }
        }

        foreach ($this->refused as $problem => $changes) {
            foreach (self::describe($changes) as $package => $places) {
                foreach ($places as $place => $descriptions) {
                    $this->report[] = TerminalText::toLine('Not applied for ' . $package . ' (' . $problem . '): '
                        . $place . ': ' . implode(', ', $descriptions));
                }
            }
        }

        foreach ($notes as $note) {
            $this->report[] = TerminalText::toLine($note);
        }
    }

    /**
     * @param list<PackageChange> $changes
     * @return array<string, array<string, non-empty-list<string>>> by package and place
     * @psalm-capabilities read-props
     */
    private static function describe(array $changes): array
    {
        $descriptions = [];
        foreach ($changes as ['package' => $package, 'change' => $change]) {
            $descriptions[$package][$change->getPlace()][] = $change->describe();
        }

        return $descriptions;
    }
}
