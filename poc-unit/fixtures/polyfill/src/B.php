<?php
require_once __DIR__ . '/poly.php';
function b(): string { return array_find([1], static fn(int $x): bool => $x > 1); }
