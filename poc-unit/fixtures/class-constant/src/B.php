<?php
final class B {
    /** @param A::X_* $x */
    public function b(string $x): string { /** @psalm-trace $x */ return $x; }
    public function o(): string { return $this->b('one'); }
}
