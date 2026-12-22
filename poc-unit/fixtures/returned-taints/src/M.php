<?php
final class M {
    public static function source(): string { return "dirty"; }
    public static function loop(): string { return self::source(); }
}
