//// expect: error
//// psalm-error: IncompatibleTypeParameters
//// note: the callback only takes a Dog, so the object it was given to can't be
////       returned as a Handler<Animal>, which would pass it any animal.

abstract class Animal {}
final class Dog extends Animal {}

final class Handler<T> {
  public function __construct(private (function(T): void) $callback, private T $last) {}
  public function handle(T $item): void { $this->last = $item; }
}

function animals(): Handler<Animal> {
  $h = new Handler((Dog $_): void ==> {}, new Dog());
  return $h;
}
