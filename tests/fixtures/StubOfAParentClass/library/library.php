<?php

declare(strict_types=1);

namespace Library;

use Exception;
use LogicException;

trait Checks
{
    /**
     * @psalm-assert-if-true int $value
     */
    public function check(mixed $value): bool
    {
        return \is_int($value);
    }
}

class Base
{
    use Checks;

    /** @var string */
    public const FORMAT = 'xml';
}

class Child extends Base
{
}

class GrandChild extends Child
{
}

class Record
{
    /** @var int */
    public $id = 1;
}

class NamedRecord extends Record
{
}

class User extends NamedRecord
{
}

/**
 * @property int $size
 * @property int $color
 */
class Magic
{
    public function __get(string $name): mixed
    {
        return $name;
    }

    public function __set(string $name, mixed $value): void
    {
    }
}

class MagicChild extends Magic
{
}

/**
 * @template T
 */
class Box
{
    /**
     * @return T
     */
    public function get()
    {
        throw new Exception();
    }
}

/**
 * @template T
 * @extends Box<int>
 */
class LabelledBox extends Box
{
}

class Label extends LabelledBox
{
}

class Job
{
    /**
     * @throws LogicException
     */
    public function run(): void
    {
    }
}

class MailJob extends Job
{
    public function run(): void
    {
    }
}

interface Marker
{
}

interface SubMarker extends Marker
{
}

interface AnnotatedMarker
{
}

/**
 * @psalm-yield int
 */
class Promise
{
}

class ChildPromise extends Promise
{
}

class OwnPromise extends Promise
{
}
