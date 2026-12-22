<?php
namespace Edges;
trait Sized { public function size(): int { return strlen($this->value()); } }
