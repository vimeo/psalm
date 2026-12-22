<?php
if (!function_exists('array_find')) {
    function array_find(array $list, callable $c): int { return count($list); }
}
