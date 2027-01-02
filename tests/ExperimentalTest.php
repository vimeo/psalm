<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ExperimentalTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    #[Override]
    protected function makeConfig(): Config
    {
        $config = parent::makeConfig();
        $config->report_experimental_usage = true;
        return $config;
    }

    public function testExperimentalCodeIsNotReportedByDefault(): void
    {
        $this->project_analyzer->getConfig()->report_experimental_usage = false;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
            <?php
            /** @experimental */
            final class Client {
                /** @experimental */
                public const SIZE = 1;

                /** @experimental */
                public int $timeout = 1;

                /** @experimental */
                public function stream(): void {}
            }

            /** @experimental */
            function trace(): void {}

            $client = new Client();
            $client->stream();
            echo Client::SIZE, $client->timeout;
            trace();
            PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'experimentalCodeUsedInsideCodeThatIsExperimentalOrDeclaresIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {
                        public function send(): void {}
                    }

                    /** @experimental */
                    function trace(): void {}

                    /** @experimental */
                    function connect(): Client {
                        trace();
                        return new Client();
                    }

                    /** @experimental */
                    final class Pool {
                        public function get(): Client {
                            trace();
                            return new Client();
                        }
                    }

                    final class Service {
                        /** @experimental */
                        public const MODE = 1;

                        /** @experimental */
                        public int $timeout = 1;

                        /** @experimental */
                        public function stream(): Client {
                            $make = function (): Client {
                                trace();
                                return new Client();
                            };

                            return $make();
                        }

                        public function run(): int {
                            $this->stream();
                            return self::MODE + $this->timeout;
                        }
                    }
                    PHP,
            ],
            'experimentalMembersOfATraitUsedInsideTheClassUsingIt' => [
                'code' => <<<'PHP'
                    <?php
                    trait Timeouts {
                        /** @experimental */
                        public int $timeout = 1;
                    }

                    trait Streams {
                        use Timeouts;

                        /** @experimental */
                        public function stream(): void {}
                    }

                    final class Client {
                        use Streams;

                        public function run(): int {
                            $this->stream();
                            return $this->timeout;
                        }
                    }
                    PHP,
            ],
            'experimentalCodeUsedInTheDeclarationOfAnExperimentalPropertyOrConstant' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {
                        public const SIZE = 1;
                    }

                    final class Service {
                        /** @experimental */
                        public ?Client $client = null;

                        /**
                         * @experimental
                         * @var Client|null
                         */
                        public $documented = null;

                        /** @experimental */
                        public const SIZE = Client::SIZE;

                        public function __construct(
                            /** @experimental */
                            public ?Client $promoted = null,
                        ) {}
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'experimentalCodeUsedInTheDeclarationOfAnExperimentalPropertyOfATrait' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {}

                    trait HasClient {
                        /** @experimental */
                        public ?Client $client = null;

                        /**
                         * @experimental
                         * @var Client|null
                         */
                        public $documented = null;
                    }

                    final class Service {
                        use HasClient;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'experimentalCodeUsedInAnAnonymousClassCreatedInExperimentalCode' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {
                        public const SIZE = 1;
                    }

                    final class Service {
                        /** @experimental */
                        public function make(): object {
                            return new class {
                                public function client(): Client {
                                    return new Client();
                                }
                            };
                        }
                    }

                    /** @experimental */
                    function make(): object {
                        return new class {
                            public function size(): int {
                                return Client::SIZE;
                            }
                        };
                    }

                    /** @experimental */
                    final class Factory {
                        public function make(): object {
                            return new class {
                                public function size(): int {
                                    return Client::SIZE;
                                }
                            };
                        }
                    }
                    PHP,
            ],
            'implementationOfAnExperimentalInterfaceOrAbstractMethod' => [
                'code' => <<<'PHP'
                    <?php
                    interface Stream {
                        /** @experimental */
                        public function open(): void;
                    }

                    abstract class Job {
                        /** @experimental */
                        abstract public function run(): void;
                    }

                    final class FileStream implements Stream {
                        public function open(): void {}
                    }

                    final class SendJob extends Job {
                        public function run(): void {}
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
            'newOfAnExperimentalClass' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {}

                    $client = new Client();
                    PHP,
                'error_message' => 'ExperimentalClass',
            ],
            'experimentalInterfaceInAParameterType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    interface Exporter {}

                    function export(Exporter $exporter): void {}
                    PHP,
                'error_message' => 'Interface Exporter is marked as experimental',
            ],
            'classExtendingAnExperimentalClass' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    abstract class Base {}

                    final class Child extends Base {}
                    PHP,
                'error_message' => 'Class Base is marked as experimental',
            ],
            'classImplementingAnExperimentalInterface' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    interface Exporter {}

                    final class FileExporter implements Exporter {}
                    PHP,
                'error_message' => 'Interface Exporter is marked as experimental',
            ],
            'interfaceExtendingAnExperimentalInterface' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    interface Exporter {}

                    interface BatchExporter extends Exporter {}
                    PHP,
                'error_message' => 'Interface Exporter is marked as experimental',
            ],
            'classUsingAnExperimentalTrait' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    trait Retries {}

                    final class Client {
                        use Retries;
                    }
                    PHP,
                'error_message' => 'Trait Retries is marked as experimental',
            ],
            'callOfAnExperimentalMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        /** @experimental */
                        public function stream(): void {}
                    }

                    (new Client())->stream();
                    PHP,
                'error_message' => 'The method Client::stream has been marked as experimental',
            ],
            'staticCallOfAnExperimentalMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        /** @experimental */
                        public static function create(): void {}
                    }

                    Client::create();
                    PHP,
                'error_message' => 'The method Client::create has been marked as experimental',
            ],
            'callOfAnExperimentalParentMethodInASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Client {
                        /** @experimental */
                        public function stream(): void {}
                    }

                    final class LoggingClient extends Client {
                        public function run(): void {
                            parent::stream();
                        }
                    }
                    PHP,
                'error_message' => 'The method Client::stream has been marked as experimental',
            ],
            'callOfAnExperimentalMethodOfATraitOutsideTheClassUsingIt' => [
                'code' => <<<'PHP'
                    <?php
                    trait Streams {
                        /** @experimental */
                        public function stream(): void {}
                    }

                    final class Client {
                        use Streams;
                    }

                    (new Client())->stream();
                    PHP,
                'error_message' => 'The method Streams::stream has been marked as experimental',
            ],
            'newOfAClassWithAnExperimentalConstructor' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        /** @experimental */
                        public function __construct() {}
                    }

                    $client = new Client();
                    PHP,
                'error_message' => 'The method Client::__construct has been marked as experimental',
            ],
            'overrideOfAnExperimentalMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class Client {
                        /** @experimental */
                        public function stream(): void {}
                    }

                    final class LoggingClient extends Client {
                        #[Override]
                        public function stream(): void {}
                    }
                    PHP,
                'error_message' => 'overrides the experimental method Client::stream',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'callOfAnExperimentalFunction' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    function trace(): void {}

                    trace();
                    PHP,
                'error_message' => 'The function trace has been marked as experimental',
            ],
            'callOfAnExperimentalFunctionInAClosureOfAnOrdinaryFunction' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    function trace(): void {}

                    function run(): void {
                        $f = function (): void {
                            trace();
                        };
                        $f();
                    }
                    PHP,
                'error_message' => 'The function trace has been marked as experimental',
            ],
            'readOfAnExperimentalPropertyOfATraitOutsideTheClassUsingIt' => [
                'code' => <<<'PHP'
                    <?php
                    trait Timeouts {
                        /** @experimental */
                        public int $timeout = 1;
                    }

                    final class Client {
                        use Timeouts;
                    }

                    echo (new Client())->timeout;
                    PHP,
                'error_message' => 'Timeouts::$timeout is marked experimental',
            ],
            'readOfAnExperimentalProperty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        /** @experimental */
                        public int $timeout = 10;
                    }

                    echo (new Client())->timeout;
                    PHP,
                'error_message' => 'Client::$timeout is marked experimental',
            ],
            'writeOfAnExperimentalStaticProperty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        /** @experimental */
                        public static int $timeout = 10;
                    }

                    Client::$timeout = 5;
                    PHP,
                'error_message' => 'Client::$timeout is marked experimental',
            ],
            'readOfAnExperimentalPromotedProperty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Client {
                        public function __construct(
                            /** @experimental */
                            public int $timeout = 10,
                        ) {}
                    }

                    echo (new Client())->timeout;
                    PHP,
                'error_message' => 'Client::$timeout is marked experimental',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideOfAnExperimentalProperty' => [
                'code' => <<<'PHP'
                    <?php
                    class Client {
                        /** @experimental */
                        public int $timeout = 10;
                    }

                    final class SlowClient extends Client {
                        public int $timeout = 60;
                    }
                    PHP,
                'error_message' => 'overrides the experimental property Client::$timeout',
            ],
            'fetchOfAnExperimentalClassConstant' => [
                'code' => <<<'PHP'
                    <?php
                    final class Limits {
                        /** @experimental */
                        public const BATCH_SIZE = 100;
                    }

                    echo Limits::BATCH_SIZE;
                    PHP,
                'error_message' => 'Constant Limits::BATCH_SIZE is marked as experimental',
            ],
            'fetchOfAnExperimentalConstantOfATraitOutsideTheClassUsingIt' => [
                'code' => <<<'PHP'
                    <?php
                    trait Sizes {
                        /** @experimental */
                        public const SIZE = 10;
                    }

                    final class Client {
                        use Sizes;
                    }

                    echo Client::SIZE;
                    PHP,
                'error_message' => 'Constant Client::SIZE is marked as experimental',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'experimentalClassInADocblockType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {}

                    /** @param Client $client */
                    function send($client): void {
                        echo get_class($client);
                    }
                    PHP,
                'error_message' => 'ExperimentalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:12',
            ],
            'experimentalClassInTheTypeOfAnOrdinaryPropertyNextToAnExperimentalOne' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {}

                    final class Service {
                        /** @experimental */
                        public ?Client $client = null;

                        public ?Client $other = null;
                    }
                    PHP,
                'error_message' => 'ExperimentalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:12',
            ],
            'experimentalCodeUsedInAnAnonymousClassCreatedInOrdinaryCode' => [
                'code' => <<<'PHP'
                    <?php
                    /** @experimental */
                    final class Client {
                        public const SIZE = 1;
                    }

                    function make(): object {
                        return new class {
                            public function size(): int {
                                return Client::SIZE;
                            }
                        };
                    }
                    PHP,
                'error_message' => 'ExperimentalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:20',
            ],
            'fetchOfAnExperimentalEnumCase' => [
                'code' => <<<'PHP'
                    <?php
                    enum Mode {
                        case Sync;

                        /** @experimental */
                        case Stream;
                    }

                    $mode = Mode::Stream;
                    PHP,
                'error_message' => 'Enum Case Mode::Stream is marked as experimental',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}
