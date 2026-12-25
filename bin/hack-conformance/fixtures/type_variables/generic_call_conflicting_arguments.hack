//// expect: error
//// psalm-error: ArgumentTypeCoercion
//// note: the object a generic call returns can't be a Coll<Animal> and a
////       Coll<Dog> at once, as the one of a `new`.

abstract class Animal {}
final class Dog extends Animal {}

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function box<TValue>(TValue $value): Coll<TValue> {
  return new Coll(vec[$value]);
}

function takeAnimals(Coll<Animal> $animals): void {}
function takeDogs(Coll<Dog> $dogs): void {}

function f(): void {
  $c = box(new Dog());
  takeAnimals($c);
  takeDogs($c);
}
