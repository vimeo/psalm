<?php
// Cost of reading a public property directly vs through __get on a "ghost" whose properties were unset().
final class Real { public array $methods = ['a' => 1, 'b' => 2]; public ?string $parent_class = 'X'; public bool $abstract = false;
    public ?Real $target = null; public static array $log = [];
    public function &__get(string $name): mixed { self::$log[$name] = true; return $this->target->$name; } }
$real = new Real(); $ghost = new Real(); $ghost->target = $real; unset($ghost->methods, $ghost->parent_class, $ghost->abstract);
$n = 5_000_000;
foreach (['plain' => $real, 'ghost' => $ghost] as $label => $o) {
    $t = hrtime(true); $x = 0;
    for ($i = 0; $i < $n; $i++) { if ($o->parent_class !== null && !$o->abstract && isset($o->methods['a'])) $x++; }
    printf("%s: %.1f ns per iteration of 3 property reads (%d)\n", $label, (hrtime(true) - $t) / $n, $x);
}
// by-reference write through the ghost still reaches the real object
$ghost->methods['c'] = 3; var_dump(isset($real->methods['c']), array_keys(Real::$log));
