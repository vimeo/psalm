//// expect: error
//// psalm-error: InvalidReturnStatement
//// note: an invariant argument pins the type parameter of the call, as the
////       function may return the object it was given.

abstract class Animal {}
final class Dog extends Animal {}
final class Cat extends Animal {}

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function same<Tv>(Coll<Tv> $c): Coll<Tv> { return $c; }

function animals(Coll<Dog> $dogs): Coll<Animal> {
  return same($dogs);
}
