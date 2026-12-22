<?php
namespace Edges;
final class Consumer {
    public function named(): Named { return Maker::make(); }
    /** @return Holds<int> */
    public function holds(): Holds { return Maker::make(); }
    /** @return callable(): string */
    public function calls(): callable { return Maker::make(); }
    /** @return object{p: int} */
    public function shaped(): object { return Maker::make(); }
}
