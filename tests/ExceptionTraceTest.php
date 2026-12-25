<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ExceptionTraceTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ERRORToolkit\ErrorHandler;
use ERRORToolkit\Helper\ExceptionTrace;
use ERRORToolkit\Logger\ConsoleLogger;
use ERRORToolkit\Traits\ErrorLog;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel};
use RuntimeException;
use Stringable;
use Throwable;

class ExceptionTraceTest extends TestCase {
    private const SECRET = 'geheim-4711';

    protected function setUp(): void {
        // Vorgabe von PHP ohne php.ini: Die Spur nennt den Anfang jedes Zeichenketten-Arguments
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');
    }

    protected function tearDown(): void {
        ini_restore('zend.exception_ignore_args');
        ini_restore('zend.exception_string_param_max_len');
    }

    private static function fail2login(string $password): never {
        throw new RuntimeException('Anmeldung fehlgeschlagen', 7, self::innerException($password . '-innen'));
    }

    private static function innerException(string $password): Throwable {
        return new RuntimeException('innen');
    }

    private static function exceptionWithSecret(): Throwable {
        try {
            self::fail2login(self::SECRET);
        } catch (RuntimeException $e) {
            return $e;
        }
    }

    public function test_php_would_show_the_argument(): void {
        $this->assertStringContainsString(self::SECRET, self::exceptionWithSecret()->getTraceAsString());
    }

    public function test_trace_names_location_and_function_but_no_arguments(): void {
        $exception = self::exceptionWithSecret();
        $trace = ExceptionTrace::toString($exception);

        $this->assertStringNotContainsString(self::SECRET, $trace);
        $this->assertStringContainsString(__FILE__ . '(', $trace);
        $this->assertStringContainsString(self::class . '::fail2login()', $trace);

        // Zeile für Zeile dieselben Fundstellen wie bei PHP, nur mit leeren Klammern
        $strip = static fn (string $text): string => (string) preg_replace('/\(.*\)$/m', '()', (string) preg_replace('/^(#\d+ .*?\(\d+\)): /m', '$1 ', $text));
        $this->assertSame($strip($exception->getTraceAsString()), $strip($trace));
    }

    public function test_description_contains_the_whole_chain(): void {
        $description = ExceptionTrace::describe(self::exceptionWithSecret());

        $this->assertStringNotContainsString(self::SECRET, $description);
        $this->assertStringStartsWith('RuntimeException: innen in ' . __FILE__ . ':', $description);
        $this->assertStringContainsString("\n\nNext RuntimeException: Anmeldung fehlgeschlagen in " . __FILE__ . ':', $description);
        $this->assertSame(2, substr_count($description, "\nStack trace:\n#0 "));
    }

    public function test_error_handler_logs_the_trace_without_arguments(): void {
        $logger = new class extends AbstractLogger {
            /** @var array<string, mixed> */
            public array $context = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->context = $context;
            }
        };

        ErrorHandler::createUnregistered($logger)->handleException(self::exceptionWithSecret());

        $this->assertIsString($logger->context['trace']);
        $this->assertStringContainsString('fail2login()', $logger->context['trace']);
        $this->assertStringNotContainsString(self::SECRET, $logger->context['trace']);
    }

    public function test_trait_and_placeholder_log_the_trace_without_arguments(): void {
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        $logger = new ConsoleLogger(LogLevel::DEBUG, enableDeduplication: false, stream: $stream);
        $consumer = new class {
            use ErrorLog;
        };
        $consumer::setLogger($logger);

        $consumer::logException(self::exceptionWithSecret());
        $logger->error('Abbruch: {exception}', ['exception' => self::exceptionWithSecret()]);

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        $this->assertSame(2, substr_count($output, 'Anmeldung fehlgeschlagen in '));
        $this->assertStringContainsString('fail2login()', $output);
        $this->assertStringNotContainsString(self::SECRET, $output);
    }
}
