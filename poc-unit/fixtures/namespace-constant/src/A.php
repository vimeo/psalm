<?php
namespace Consts;

enum Suit { case Hearts; const D = 'd'; }

const NAME = \PHP_VERSION . 'x';
const LIST_OF = [1, 2, 3];
const SUM = LIST_OF[0] + LIST_OF[1];
const PICK = \PHP_INT_SIZE === 8 ? 'a' : 5;
const NESTED = [NAME => Suit::D, 'n' => LIST_OF[2] ?? null];
/** @var positive-int */
const DOC = 5 * 3;
