//// expect: no-errors
//// note: the type parameter of a call is solved from what the function does
////       with the result too: the argument only gives it a lower bound (Dog).

abstract class Animal {}
final class Dog extends Animal {}
final class Cat extends Animal {}

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function box<Tv>(Tv $value): Coll<Tv> { return new Coll(vec[$value]); }

function returned(): Coll<Animal> {
  return box(new Dog());
}

function widened(): Coll<Animal> {
  $c = box(new Dog());
  $c->add(new Cat());
  return $c;
}
