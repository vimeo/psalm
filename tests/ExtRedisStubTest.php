<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ExtRedisStubTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'return types follow phpredis 6' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $read_timeout = $redis->getReadTimeout();
                        /** @psalm-check-type-exact $read_timeout = float */
                        $timeout = $redis->getTimeout();
                        /** @psalm-check-type-exact $timeout = false|float */
                        $added = $redis->zAdd('key', 1.0, 'member');
                        /** @psalm-check-type-exact $added = Redis|false|float|int */
                        $stored = $redis->geosearchstore('dst', 'src', 'member', 1, 'km');
                        /** @psalm-check-type-exact $stored = Redis|array<array-key, mixed>|false|int */
                        $size = $redis->dbSize();
                        /** @psalm-check-type-exact $size = Redis|false|int */
                        $length = $redis->xlen('key');
                        /** @psalm-check-type-exact $length = Redis|false|int */
                        $trimmed = $redis->xtrim('key', '1');
                        /** @psalm-check-type-exact $trimmed = Redis|false|int */
                        $diff = $redis->zdiffstore('dst', ['a']);
                        /** @psalm-check-type-exact $diff = Redis|false|int */
                        $bits = $redis->bitop('AND', 'dst', 'src');
                        /** @psalm-check-type-exact $bits = Redis|false|int */
                    }
                    PHP,
            ],
            'keys returns a list of strings' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $keys = $redis->keys('user:*');
                        /** @psalm-check-type-exact $keys = Redis|false|list<string> */
                    }
                    PHP,
            ],
            'hKeys returns a list of strings' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $fields = $redis->hKeys('user:1');
                        /** @psalm-check-type-exact $fields = Redis|false|list<string> */
                    }
                    PHP,
            ],
            'hVals returns a list' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $values = $redis->hVals('user:1');
                        /** @psalm-check-type-exact $values = Redis|false|list<mixed> */
                    }
                    PHP,
            ],
            'auth accepts a password or ACL credentials' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): bool {
                        return $redis->auth('password')
                            && $redis->auth(['password'])
                            && $redis->auth(['user', 'password'])
                            && $redis->auth(['pass' => 'password'])
                            && $redis->auth(['user' => 'user', 'pass' => 'password']);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'RedisCluster accepts a password or ACL credentials' => [
                'code' => <<<'PHP'
                    <?php
                    new RedisCluster(null, ['localhost:7000'], 1, 1, false, null);
                    new RedisCluster(null, ['localhost:7000'], 1, 1, false, 'password');
                    new RedisCluster(null, ['localhost:7000'], 1, 1, false, ['user', 'password']);
                    new RedisCluster(null, ['localhost:7000'], 1, 1, false, ['user' => 'user', 'pass' => 'password']);
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'Redis subclass with the phpredis 6 parameter names' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                    final class RedisProxy extends Redis {
                        public function blPop(string|array $key_or_keys, string|float|int $timeout_or_key, mixed ...$extra_args): Redis|array|null|false {
                            return parent::blPop($key_or_keys, $timeout_or_key, ...$extra_args);
                        }

                        public function flushAll(?bool $sync = null): Redis|bool {
                            return parent::flushAll($sync);
                        }

                        public function hDel(string $key, string $field, string ...$other_fields): Redis|int|false {
                            return parent::hDel($key, $field, ...$other_fields);
                        }

                        public function ping(?string $message = null): Redis|string|bool {
                            return parent::ping($message);
                        }

                        public function xrevrange(string $key, string $end, string $start, int $count = -1): Redis|array|bool {
                            return parent::xrevrange($key, $end, $start, $count);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'Redis subclass with the phpredis 6 parameter lists' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                    final class RedisProxy extends Redis {
                        public function unsubscribe(array $channels): Redis|array|bool {
                            return parent::unsubscribe($channels);
                        }

                        public function zdiffstore(string $dst, array $keys): Redis|int|false {
                            return parent::zdiffstore($dst, $keys);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'Redis writes accept any value' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $redis->set('k', null);
                        $redis->set('k', 1, ['nx', 'ex' => 10]);
                        $redis->hSet('h', 'f', 1, 'g', 2.5);
                        $redis->sAdd('s', 1, [2]);
                        $redis->lPushx('l', false);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'lPop and rPop return a list when given a count' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $one = $redis->lPop('l');
                        /** @psalm-check-type-exact $one = Redis|false|string */
                        $many = $redis->rPop('l', 2);
                        /** @psalm-check-type-exact $many = Redis|false|list<string> */
                    }
                    PHP,
            ],
            'incrByFloat returns a float' => [
                'code' => <<<'PHP'
                    <?php
                    function f(Redis $redis): void {
                        $value = $redis->incrByFloat('k', 0.5);
                        /** @psalm-check-type-exact $value = Redis|false|float */
                    }
                    PHP,
            ],
            'RedisException and RedisClusterException are RuntimeExceptions' => [
                'code' => <<<'PHP'
                    <?php
                    function f(RedisException $e): RuntimeException {
                        return $e;
                    }
                    function g(RedisClusterException $e): RuntimeException {
                        return $e;
                    }
                    PHP,
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'RedisCluster rejects a third positional credential' => [
                'code' => <<<'PHP'
                    <?php
                    new RedisCluster(null, ['localhost:7000'], 1, 1, false, ['user', 'password', 'extra']);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
        ];
    }
}
