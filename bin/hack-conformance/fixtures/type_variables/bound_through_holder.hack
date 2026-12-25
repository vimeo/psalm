//// expect: no-errors
//// note: a holder constructed with an empty memo, then passed where the holder of a typed memo is expected, types the memo.

final class Memo<TK, TV> {
  public function set(TK $k, TV $v): void {}
  public function get(TK $k): ?TV { return null; }
}

final class Holder<T> {
  public function __construct(public T $value) {}
}

function takesHolder(Holder<Memo<string, int>> $h): void {}

function boundThroughHolder(): void {
  $memo = new Memo();
  $holder = new Holder($memo);
  takesHolder($holder);
  $x = $memo->get('k');
  if ($x is nonnull) {
    $y = $x + 1;
  }
}
