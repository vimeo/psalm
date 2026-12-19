<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;

/**
 * The stubs of stubs/libraries for monolog/monolog and psr/log, which Psalm loads because the code below declares
 * classes of the packages, as their sources do: their taints and capabilities
 */
final class MonologLibraryStubsTest extends LibraryStubsTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            namespace Psr\Log {
                interface LoggerInterface {}
                class LogLevel {}
                trait LoggerTrait {
                    public function emergency(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::EMERGENCY, $message, $context);
                    }
                    public function alert(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::ALERT, $message, $context);
                    }
                    public function critical(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::CRITICAL, $message, $context);
                    }
                    public function error(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::ERROR, $message, $context);
                    }
                    public function warning(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::WARNING, $message, $context);
                    }
                    public function notice(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::NOTICE, $message, $context);
                    }
                    public function info(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::INFO, $message, $context);
                    }
                    public function debug(string|\Stringable $message, array $context = []): void {
                        $this->log(LogLevel::DEBUG, $message, $context);
                    }
                    abstract public function log($level, string|\Stringable $message, array $context = []): void;
                }
                abstract class AbstractLogger implements LoggerInterface {
                    use LoggerTrait;
                }
                class NullLogger extends AbstractLogger {
                    public function log($level, string|\Stringable $message, array $context = []): void {}
                }
            }

            namespace Monolog {
                enum Level: int {
                    case Debug = 100;
                }
                interface ResettableInterface {}
                class LogRecord {}
                class JsonSerializableDateTimeImmutable {}
                class Logger implements \Psr\Log\LoggerInterface, ResettableInterface {}
            }

            namespace Monolog\Formatter {
                interface FormatterInterface {}
                class NormalizerFormatter implements FormatterInterface {}
                class LineFormatter extends NormalizerFormatter {}
                class JsonFormatter extends NormalizerFormatter {
                    public const BATCH_MODE_JSON = 1;
                }
            }

            namespace Monolog\Processor {
                interface ProcessorInterface {}
                class WebProcessor implements ProcessorInterface {}
            }

            namespace Monolog\Handler {
                use Monolog\Formatter\FormatterInterface;

                interface HandlerInterface {}
                interface ProcessableHandlerInterface {}
                trait ProcessableHandlerTrait {}
                interface FormattableHandlerInterface {}
                trait FormattableHandlerTrait {}
                abstract class Handler implements HandlerInterface {}
                abstract class AbstractHandler extends Handler implements \Monolog\ResettableInterface {}
                abstract class AbstractProcessingHandler extends AbstractHandler implements
                    ProcessableHandlerInterface,
                    FormattableHandlerInterface
                {
                    use ProcessableHandlerTrait;
                    use FormattableHandlerTrait;
                }
                class StreamHandler extends AbstractProcessingHandler {}
                class SocketHandler extends AbstractProcessingHandler {}
                class ErrorLogHandler extends AbstractProcessingHandler {
                    public const OPERATING_SYSTEM = 0;
                }
                class GroupHandler extends Handler implements
                    ProcessableHandlerInterface,
                    \Monolog\ResettableInterface
                {
                    use ProcessableHandlerTrait;
                }
                class BufferHandler extends AbstractHandler implements
                    ProcessableHandlerInterface,
                    FormattableHandlerInterface
                {
                    use ProcessableHandlerTrait;

                    public function setFormatter(FormatterInterface $formatter): HandlerInterface {
                        return $this;
                    }

                    public function getFormatter(): FormatterInterface {
                        throw new \LogicException();
                    }
                }
                class ElasticaHandler extends AbstractProcessingHandler {
                    public function setFormatter(FormatterInterface $formatter): HandlerInterface {
                        return parent::setFormatter($formatter);
                    }
                }
                class PsrHandler extends AbstractHandler implements FormattableHandlerInterface {
                    protected ?FormatterInterface $formatter = null;

                    public function setFormatter(FormatterInterface $formatter): HandlerInterface {
                        $this->formatter = $formatter;

                        return $this;
                    }

                    public function getFormatter(): FormatterInterface {
                        if ($this->formatter === null) {
                            throw new \LogicException();
                        }

                        return $this->formatter;
                    }
                }
            }';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getReportedIssueTypePrefixes(): array
    {
        return ['Tainted', 'Impure', 'ImmutableDependency'];
    }

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    #[Override]
    public static function providerTaints(): array
    {
        return [
            'handlerTargets' => [
                '<?php
                    $input = (string) $_GET["input"];
                    new Monolog\Handler\StreamHandler($input);
                    new Monolog\Handler\SocketHandler($input);
                    new Monolog\Handler\StreamHandler("php://stderr");',
                [
                    'TaintedFile on line 3',
                    'TaintedSSRF on line 4',
                ],
            ],
            'psrLoggerLeaksPersonalData' => [
                '<?php
                    /** @psalm-taint-source pii */
                    function email(): string { return ""; }
                    /** @psalm-taint-source user_secret */
                    function password(): string { return ""; }

                    final class FileLogger extends Psr\Log\AbstractLogger {
                        /** @psalm-capabilities read-props */
                        public function log($level, string|\Stringable $message, array $context = []): void {}
                    }

                    function logAll(Psr\Log\LoggerInterface $logger, FileLogger $file, Psr\Log\NullLogger $null): void {
                        $email = email();
                        $logger->emergency($email);
                        $logger->alert("login of " . $email);
                        $logger->critical("login of {$email}");
                        $logger->error("login", ["email" => $email]);
                        $logger->warning("login", ["user" => ["email" => $email]]);
                        $logger->notice("login", context: [$email => true]);
                        $logger->info(sprintf("login of %s", $email));
                        $logger->debug("login", ["user" => json_encode(["email" => $email])]);
                        $logger->log("info", $email);
                        $logger->log("info", "login", ["email" => $email]);
                        $file->info($email);
                        $file->log("info", "login", ["email" => $email]);
                        $null->info($email);
                        $logger->info("login", ["email" => hash("sha256", $email)]);
                        $logger->info("login", ["id" => 1]);
                        $logger->info(password());
                        $logger->info("login", ["password" => password()]);
                    }',
                [
                    'TaintedPii on line 14',
                    'TaintedPii on line 15',
                    'TaintedPii on line 16',
                    'TaintedPii on line 17',
                    'TaintedPii on line 18',
                    'TaintedPii on line 19',
                    'TaintedPii on line 20',
                    'TaintedPii on line 21',
                    'TaintedPii on line 22',
                    'TaintedPii on line 23',
                    'TaintedPii on line 24',
                    'TaintedPii on line 25',
                    'TaintedPii on line 26',
                ],
            ],
            'monologLoggerLeaksPersonalData' => [
                '<?php
                    /** @psalm-taint-source pii */
                    function email(): string { return ""; }

                    function logAll(Monolog\Logger $logger): void {
                        $logger->info(email());
                        $logger->error("login", ["email" => email()]);
                        $logger->log("info", email());
                        $logger->addRecord(Monolog\Level::Debug, email());
                        $logger->addRecord(Monolog\Level::Debug, "login", ["email" => email()]);
                        $logger->info("login", ["email" => md5(email())]);
                    }',
                [
                    'TaintedPii on line 10',
                    'TaintedPii on line 6',
                    'TaintedPii on line 7',
                    'TaintedPii on line 8',
                    'TaintedPii on line 9',
                ],
            ],
            'loggerCapabilities' => [
                '<?php
                    /** @psalm-capabilities read-props */
                    function getChannel(Monolog\Logger $logger): string {
                        return $logger->getName();
                    }

                    /** @psalm-capabilities read-props */
                    function logInfo(Monolog\Logger $logger): void {
                        $logger->info("message");
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function logWithoutWritingReferences(Monolog\Logger $logger): void {
                        $logger->info("message");
                    }

                    /** @psalm-pure */
                    function getLevel(): Monolog\Level {
                        return Monolog\Logger::toMonologLevel("debug");
                    }',
                [
                    'ImpureMethodCall on line 9',
                ],
            ],
            'psrLoggerCapabilities' => [
                '<?php
                    /** @psalm-capabilities read-props */
                    function logInfo(Psr\Log\LoggerInterface $logger): void {
                        $logger->info("message");
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function logWithoutWritingReferences(Psr\Log\LoggerInterface $logger): void {
                        $logger->info("message");
                    }',
                [
                    'ImpureMethodCall on line 4',
                ],
            ],
            'psrLoggerImplementationCapabilities' => [
                '<?php
                    final class CountingLogger extends Psr\Log\AbstractLogger {
                        public int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            ++$this->count;
                        }
                    }

                    final class CountingTraitLogger implements Psr\Log\LoggerInterface {
                        use Psr\Log\LoggerTrait;

                        public int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            ++$this->count;
                        }
                    }

                    final class SilentLogger extends Psr\Log\NullLogger {}

                    final class UnannotatedLogger extends Psr\Log\AbstractLogger {
                        public function log($level, string|\Stringable $message, array $context = []): void {}
                    }

                    /** @psalm-capabilities read-props */
                    function logInfo(
                        Psr\Log\AbstractLogger $logger,
                        CountingTraitLogger $trait_logger,
                        Psr\Log\NullLogger $null_logger
                    ): void {
                        $logger->info("message");
                        $trait_logger->info("message");
                        $null_logger->log("info", "message");
                    }',
                [
                    'ImpureMethodCall on line 34',
                    'ImpureMethodCall on line 35',
                    'ImpureMethodCall on line 36',
                ],
            ],
            'psrLoggerConvertsItsMessage' => [
                '<?php
                    final class EchoLogger implements Psr\Log\LoggerInterface {
                        use Psr\Log\LoggerTrait;

                        /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            echo (string) $message;
                            echo "> $message";
                            echo $message;
                        }
                    }

                    final class ForwardingLogger extends Psr\Log\AbstractLogger {
                        public function __construct(private Psr\Log\LoggerInterface $inner) {}

                        /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            $this->inner->log($level, $message, $context);
                        }
                    }

                    final class BufferingLogger extends Psr\Log\AbstractLogger {
                        /** @var list<string> */
                        public array $lines = [];

                        /** @psalm-capabilities read-props|write-this-props */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            $this->lines[] = (string) $message;
                        }
                    }',
                [],
            ],
            'psrLoggerUnannotatedImplementations' => [
                '<?php
                    final class AuditLogger implements Psr\Log\LoggerInterface {
                        use Psr\Log\LoggerTrait;

                        public function __construct(private Psr\Log\LoggerInterface $parent) {}

                        public function log($level, string|\Stringable $message, array $context = []): void {
                            $this->parent->log($level, $message, $context);
                        }
                    }

                    final class StderrLogger implements Psr\Log\LoggerInterface {
                        use Psr\Log\LoggerTrait;

                        public function log($level, string|\Stringable $message, array $context = []): void {
                            file_put_contents("php://stderr", "$message\n", FILE_APPEND);
                        }
                    }

                    final class CastLogger extends Psr\Log\AbstractLogger {
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            echo (string) $message;
                        }
                    }',
                [],
            ],
            'psrLoggerObjectMessageCapabilities' => [
                '<?php
                    final class Uuid {
                        /** @psalm-pure */
                        public function __toString(): string {
                            return "x";
                        }
                    }

                    final class Unannotated {
                        public function __toString(): string {
                            return "x";
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function logAll(
                        Psr\Log\LoggerInterface $logger,
                        Monolog\Logger $monolog,
                        Uuid $uuid,
                        Unannotated $unannotated,
                        \Stringable $stringable,
                        string|Unannotated $maybe
                    ): void {
                        $logger->info("message");
                        $logger->info($uuid);
                        $logger->info($unannotated);
                        $logger->info($stringable);
                        $logger->info($maybe);
                        $monolog->info($uuid);
                        $monolog->info($unannotated);
                    }',
                [
                    'ImpureMethodCall on line 26',
                    'ImpureMethodCall on line 27',
                    'ImpureMethodCall on line 28',
                    'ImpureMethodCall on line 30',
                ],
            ],
            'psrLoggerRedocumentingItsMessage' => [
                '<?php
                    final class Unknown {
                        public function __toString(): string {
                            return "x";
                        }
                    }

                    final class EchoLogger extends Psr\Log\AbstractLogger {
                        /**
                         * @param string|\Stringable $message
                         * @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time
                         */
                        public function log($level, string|\Stringable $message, array $context = []): void {
                            echo (string) $message;
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function logIt(EchoLogger $logger, Unknown $unknown): void {
                        $logger->log("info", "message");
                        $logger->log("info", $unknown);
                    }',
                [
                    'ImpureMethodCall on line 21',
                ],
            ],
            'psrLoggerObjectMessageCostsItsConversion' => [
                '<?php
                    final class Message {
                        /** @psalm-capabilities write-this-props|write-props|read-globals|write-globals|write-refs|io|time */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function logIt(Psr\Log\LoggerInterface $logger, Message $message): void {
                        echo (string) $message;
                        $logger->info($message);
                    }',
                [],
            ],
            'handlerSetupCapabilities' => [
                '<?php
                    /** @psalm-capabilities write-this-props|read-globals|io */
                    function makeHandler(): Monolog\Handler\StreamHandler {
                        $handler = new Monolog\Handler\StreamHandler("php://stderr");
                        $handler->setFormatter(new Monolog\Formatter\LineFormatter());

                        return $handler;
                    }',
                [],
            ],
            'formattableHandlerSubclassCapabilities' => [
                '<?php
                    final class MyHandler extends Monolog\Handler\BufferHandler {}',
                [],
            ],
            'formattableHandlerOverridingSubclassCapabilities' => [
                '<?php
                    use Monolog\Formatter\FormatterInterface;
                    use Monolog\Formatter\LineFormatter;
                    use Monolog\Handler\HandlerInterface;

                    final class MyElasticaHandler extends Monolog\Handler\ElasticaHandler {
                        /** @psalm-capabilities read-globals|io */
                        protected function getDefaultFormatter(): FormatterInterface {
                            return new LineFormatter();
                        }
                    }

                    final class MyPsrHandler extends Monolog\Handler\PsrHandler {
                        /** @psalm-capabilities read-props */
                        public function getFormatter(): FormatterInterface {
                            return parent::getFormatter();
                        }
                    }

                    final class UnannotatedHandler extends Monolog\Handler\BufferHandler {
                        public function setFormatter(FormatterInterface $formatter): HandlerInterface {
                            return parent::setFormatter($formatter);
                        }
                    }',
                [],
            ],
        ];
    }
}
