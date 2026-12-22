<?php
namespace Edges;
final class Text { public function __toString(): string { return ""; } }
final class Cast { public function f(bool $b): string { return $b ? new Text() : "/foo"; } }
