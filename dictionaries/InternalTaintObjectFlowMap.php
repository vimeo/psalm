<?php

declare(strict_types=1);

/**
 * The methods of the builtin classes that keep data given to them in the object they are called on, or give back
 * the data that object keeps. An entry also applies to the classes extending the class it names, unless they or a
 * closer parent have their own entry for the method. The object is followed as an array would be (the variable or
 * the property holding it), and an entry says:
 *
 * - `in`: the offset of each parameter whose taints the object keeps => the path it flows through: as an element
 *   (`arrayvalue-assignment`), as a key (`arraykey-assignment`), or as a whole (`=`, the parameter holds what it adds,
 *   e.g. another container);
 * - `out`: the path through which what the object keeps flows into the return value: one of its elements
 *   (`arrayvalue-fetch`), one of its keys (`arraykey-fetch`), all of it (`=`), or, for a generator, what its body
 *   returns (`return`);
 * - `keeps`: whether the method puts or gives back each value as it is, in one piece. Without it, it may cut, split or
 *   replace a string, or put text before it, so that a value after the start of a URL is no longer after it (see
 *   TaintShadows): a line of a file, a match of a pattern, ...;
 * - `key`: the offset of the parameter naming the element the method puts or takes: when given a literal, only that
 *   element's taints flow, as with `$array['key']`.
 *
 * What a builtin object is built from flows into it through the `@psalm-flow (...) -> return` of its constructor in
 * the stubs. A generator keeps what it yields, as the values and keys of an array, and what it returns (see
 * YieldAnalyzer::taintGenerator()).
 *
 * Plugins get the `out` path of a method with Codebase::getReceiverTaintPath().
 *
 * @var array<lowercase-string, array{in?: non-empty-array<int, non-empty-string>, out?: non-empty-string, key?: int, keeps?: true}>
 */
return [
    // ArrayAccess containers
    'arrayiterator::append' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'arrayiterator::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'arrayiterator::getarraycopy' => ['out' => '=', 'keeps' => true],
    'arrayiterator::key' => ['out' => 'arraykey-fetch', 'keeps' => true],
    'arrayiterator::offsetget' => ['out' => 'arrayvalue-fetch', 'key' => 0, 'keeps' => true],
    'arrayiterator::offsetset' => ['in' => [0 => 'arraykey-assignment', 1 => 'arrayvalue-assignment'], 'key' => 0, 'keeps' => true],
    'arrayobject::append' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'arrayobject::exchangearray' => ['in' => [0 => '='], 'out' => '=', 'keeps' => true],
    'arrayobject::getarraycopy' => ['out' => '=', 'keeps' => true],
    'arrayobject::getiterator' => ['out' => '=', 'keeps' => true],
    'arrayobject::offsetget' => ['out' => 'arrayvalue-fetch', 'key' => 0, 'keeps' => true],
    'arrayobject::offsetset' => ['in' => [0 => 'arraykey-assignment', 1 => 'arrayvalue-assignment'], 'key' => 0, 'keeps' => true],
    'splfixedarray::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splfixedarray::offsetget' => ['out' => 'arrayvalue-fetch', 'key' => 0, 'keeps' => true],
    'splfixedarray::offsetset' => ['in' => [1 => 'arrayvalue-assignment'], 'key' => 0, 'keeps' => true],
    'splfixedarray::toarray' => ['out' => '=', 'keeps' => true],
    'splobjectstorage::addall' => ['in' => [0 => '='], 'keeps' => true],
    'splobjectstorage::attach' => ['in' => [0 => 'arraykey-assignment', 1 => 'arrayvalue-assignment'], 'keeps' => true],
    'splobjectstorage::current' => ['out' => 'arraykey-fetch', 'keeps' => true],
    'splobjectstorage::getinfo' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splobjectstorage::offsetget' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splobjectstorage::offsetset' => ['in' => [0 => 'arraykey-assignment', 1 => 'arrayvalue-assignment'], 'keeps' => true],
    'splobjectstorage::setinfo' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    // lists, queues and heaps
    'spldoublylinkedlist::add' => ['in' => [1 => 'arrayvalue-assignment'], 'keeps' => true],
    'spldoublylinkedlist::bottom' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'spldoublylinkedlist::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'spldoublylinkedlist::offsetget' => ['out' => 'arrayvalue-fetch', 'key' => 0, 'keeps' => true],
    'spldoublylinkedlist::offsetset' => ['in' => [1 => 'arrayvalue-assignment'], 'key' => 0, 'keeps' => true],
    'spldoublylinkedlist::pop' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'spldoublylinkedlist::push' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'spldoublylinkedlist::shift' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'spldoublylinkedlist::top' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'spldoublylinkedlist::unshift' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'splqueue::dequeue' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splqueue::enqueue' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'splheap::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splheap::extract' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splheap::insert' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'splheap::top' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splpriorityqueue::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splpriorityqueue::extract' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'splpriorityqueue::insert' => ['in' => [0 => 'arrayvalue-assignment'], 'keeps' => true],
    'splpriorityqueue::top' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    // generators
    'generator::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'generator::getreturn' => ['out' => 'return', 'keeps' => true],
    'generator::key' => ['out' => 'arraykey-fetch', 'keeps' => true],
    'generator::send' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    // iterators over other iterators
    'appenditerator::append' => ['in' => [0 => '='], 'keeps' => true],
    'iteratoriterator::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'iteratoriterator::getinneriterator' => ['out' => '=', 'keeps' => true],
    'iteratoriterator::key' => ['out' => 'arraykey-fetch', 'keeps' => true],
    'regexiterator::current' => ['out' => 'arrayvalue-fetch'],
    'regexiterator::key' => ['out' => 'arraykey-fetch'],
    'recursiveiteratoriterator::current' => ['out' => 'arrayvalue-fetch', 'keeps' => true],
    'recursiveiteratoriterator::getinneriterator' => ['out' => '=', 'keeps' => true],
    'recursiveiteratoriterator::key' => ['out' => 'arraykey-fetch', 'keeps' => true],
    'recursivetreeiterator::current' => ['out' => 'arrayvalue-fetch'],
    'recursivetreeiterator::key' => ['out' => 'arraykey-fetch'],
    // files: what is written can be read back
    'splfileobject::current' => ['out' => '='],
    'splfileobject::fgetcsv' => ['out' => '='],
    'splfileobject::fgets' => ['out' => '='],
    'splfileobject::fread' => ['out' => '='],
    'splfileobject::fwrite' => ['in' => [0 => '=']],
];
