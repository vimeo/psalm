<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use ReflectionClass;

use function array_diff_key;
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

        foreach (get_object_vars($this) as $name => $value) {
            $unsealed->{$name} = $value;

            if (!isset(self::OWN_STATE[$name])) {
                unset($this->{$name});
            }
        }

        $this->unsealed = $unsealed;
    }

    public function unseal(): void
    {
        if ($this->unsealed === null) {
            return;
        }

        $values = array_diff_key(get_object_vars($this->unsealed), self::OWN_STATE);
        $this->unsealed = null;

        foreach ($values as $name => $value) {
            $this->{$name} = $value;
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
