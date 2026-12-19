//// expect: error
//// psalm-error: IncompatibleTypeParameters
//// note: once a holder typed the memo, a value the memo cannot hold is reported (Hack: "Expected int but got string").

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
  $memo->set('k', 'not an int');
}
