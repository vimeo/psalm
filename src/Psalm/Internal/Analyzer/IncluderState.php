<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use ReflectionClass;

use function array_diff_key;
use function array_keys;
use function get_object_vars;

/**
 * An object holding what the code of an included file finds in the file including it. While IncludedBodies records what
 * a body reads of that file, the properties are taken away: any code that uses one, without asking for it through
 * IncludedBodies::ask(), puts them back and ends the recording, so that the body is analysed for each file.
 *
 * self::OWN_STATE names the properties that don't depend on the file including the code: all others are sealed.
 *
 * @internal
 */
trait IncluderState
{
    /** What answers the questions asked while this object is sealed */
    private ?self $unsealed = null;

    public function seal(): void
    {
        // a clone of the object that was sealed
        $this->unseal();

        $unsealed = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();

        foreach (array_keys(get_object_vars($this)) as $name) {
            $unsealed->{$name} = $this->{$name};

            if (!isset(self::OWN_STATE[$name])) {
                unset($this->{$name});
            }
        }

        $this->unsealed = $unsealed;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function unseal(): void
    {
        $unsealed = $this->unsealed;

        if ($unsealed === null) {
            return;
        }

        $this->unsealed = null;

        foreach (array_keys(array_diff_key(get_object_vars($unsealed), self::OWN_STATE)) as $name) {
            $this->{$name} = $unsealed->{$name};
        }
    }

    /** @psalm-mutation-free */
    public function getUnsealed(): ?self
    {
        return $this->unsealed;
    }

    public function &__get(string $name): mixed
    {
        $this->endRecording();

        return $this->{$name};
    }

    public function __set(string $name, mixed $value): void
    {
        $this->endRecording();

        $this->{$name} = $value;
    }

    public function __isset(string $name): bool
    {
        $this->endRecording();

        return isset($this->{$name});
    }

    private function endRecording(): void
    {
        IncludedBodies::endRecording();

        // a clone of the object that was sealed
        $this->unseal();
    }
}
