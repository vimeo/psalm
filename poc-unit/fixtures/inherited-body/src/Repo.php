<?php
abstract class Repo {
    protected string $table = '';
    public function show(string $s): string { echo $this->table . $s; return $this->wrap($s); }
    protected function wrap(string $s): string { return $s; }
}
