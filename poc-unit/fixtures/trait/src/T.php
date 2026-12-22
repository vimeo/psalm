<?php
trait T {
    public function id(int $x): string { return $x; }
    /** @psalm-suppress InvalidReturnType, InvalidReturnStatement */
    public function quiet(int $x): string { return $x; }
}
