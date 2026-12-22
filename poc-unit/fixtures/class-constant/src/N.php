<?php
final class N {
    /** @param A::X_* $x */
    public function n(string $x): string { /** @psalm-trace $x */ return $x; }
    public function o(): string { return $this->n('one'); }
}
