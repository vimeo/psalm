//// expect: error
//// psalm-error: LessSpecificReturnStatement
//// note: mk(new Kitten()) may return a Cat, so it is a Cat, which is not a Kitten.
class Animal {}
class Cat extends Animal {}
final class Kitten extends Cat {}

function mk<T super Cat>(T $v): T { return new Cat(); }

function test(): Kitten { return mk(new Kitten()); }
