//// expect: error
//// psalm-error: ArgumentTypeCoercion
//// note: what the constructor was given (Dog) fits both calls, but the object
////       can't be a Coll<Animal> and a Coll<Dog> at once: addCat() gives it a Cat.

abstract class Animal {}
final class Dog extends Animal {}
final class Cat extends Animal {}

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function addCat(Coll<Animal> $animals): void { $animals->add(new Cat()); }
function takeDogs(Coll<Dog> $dogs): void {}

function f(): void {
  $c = new Coll(vec[new Dog()]);
  addCat($c);
  takeDogs($c);
}
