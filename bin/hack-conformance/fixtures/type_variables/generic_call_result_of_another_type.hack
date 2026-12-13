//// expect: error
//// psalm-error: IncompatibleTypeParameters
//// note: the argument gives the type parameter of the call a value (string)
////       that the declared return type does not allow.

final class Coll<T> {
  public function __construct(private vec<T> $items) {}
  public function add(T $item): void { $this->items[] = $item; }
}

function box<Tv>(Tv $value): Coll<Tv> { return new Coll(vec[$value]); }

function strings(): Coll<int> {
  return box("a");
}
