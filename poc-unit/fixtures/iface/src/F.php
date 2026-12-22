<?php
namespace App;
final class F {
    public static function take(I $i): void {}
    public static function run(A $a): void { self::take($a->getB()); }
}
