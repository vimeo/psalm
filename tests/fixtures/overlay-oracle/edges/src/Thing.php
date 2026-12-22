<?php
namespace Edges;
/** @implements Holds<int> */
final class Thing implements Named, Holds { public int $p = 1; public function __invoke(): string { return ""; } }
