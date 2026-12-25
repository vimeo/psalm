//// expect: no-errors
//// note: a memo set into a holder already passed where the holder of a typed memo is expected is typed by it.

final class Memo<TK, TV> {
  public function set(TK $k, TV $v): void {}
  public function get(TK $k): ?TV { return null; }
}

final class Holder<T> {
  public function __construct(public T $value) {}
  public function set(T $value): void {}
}

function takesHolder(Holder<Memo<string, int>> $h): void {}

function boundBeforeTheValue(): void {
  $holder = new Holder(new Memo());
  takesHolder($holder);
  $memo = new Memo();
  $holder->set($memo);
  $x = $memo->get('k');
  if ($x is nonnull) {
    $y = $x + 1;
  }
}
