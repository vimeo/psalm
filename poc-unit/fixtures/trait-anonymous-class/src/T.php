<?php
class Told { public function __construct(protected string $s) {} public function s(): string { return $this->s; } }
trait T {
    public function make(string $s): Told {
        return new class($s) extends Told {
            private Closure $c;
            public int $unset;
            public function __construct(string $s) { parent::__construct($s); $this->c = static fn(): int => 1; }
            public function __destruct() { ($this->c)(); }
        };
    }
}
