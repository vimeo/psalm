<?php
function a(string $s): bool { return array_find([$s], static fn(string $x): bool => $x === 'a') !== null; }
