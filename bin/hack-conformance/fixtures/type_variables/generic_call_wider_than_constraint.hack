//// expect: error
//// psalm-error: IncompatibleTypeParameters
//// note: the result can be widened, but not past the constraint of the template
////       of the function.

interface Being {}
abstract class Animal implements Being {}
final class Dog extends Animal {}

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function box<TValue as Animal>(TValue $value): Coll<TValue> {
  return new Coll(vec[$value]);
}

function beings(): Coll<Being> {
  return box(new Dog());
}
