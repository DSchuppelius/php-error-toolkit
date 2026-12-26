<?php
/*
 * Created on   : Fri Jan 10 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ErrorLogTraitTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use BadMethodCallException;
use ERRORToolkit\Logger\ConsoleLogger;
use ERRORToolkit\LoggerRegistry;
use ERRORToolkit\Traits\ErrorLog;
use Exception;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel, LoggerInterface, NullLogger};
use RuntimeException;
use Stringable;

/**
 * Testklasse die das ErrorLog Trait verwendet
 */
class ErrorLogTestClass {
    use ErrorLog;
}

/**
 * Eigene Fixture für Fallback-Tests: Der Trait-Logger dieser Klasse wird
 * nie gesetzt, damit logInternal() in den Fallback-Pfad läuft.
 */
class ErrorLogFallbackTestClass {
    use ErrorLog;
}

/**
 * Eigene Fixture für Registry-Wechsel-Tests: Der Trait-Logger dieser Klasse
 * wird nie explizit gesetzt, damit logInternal() immer über die Registry geht.
 */
class ErrorLogRegistrySwitchTestClass {
    use ErrorLog;
}

/** Eigene Fixture: bekommt ihren Logger wie ein API-Client im Konstruktor. */
class ErrorLogConstructorTestClass {
    use ErrorLog;

    public function __construct(?LoggerInterface $logger = null) {
        $this->initializeLogger($logger);
    }
}

/** Eigene Fixture: Je Klasse wird ein gescheiterter Logger nur einmal gemeldet. */
class ErrorLogBrokenLoggerTestClass {
    use ErrorLog;
}

class ErrorLogTraitTest extends TestCase {
    private ErrorLogTestClass $testInstance;

    /** @var resource */
    private $stream;

    protected function setUp(): void {
        $this->testInstance = new ErrorLogTestClass;
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            $this->fail('Konnte keinen Memory-Stream öffnen.');
        }
        $this->stream = $stream;
        // Logger auf DEBUG setzen um alle Nachrichten zu erfassen
        // Deduplizierung deaktivieren für sofortige Ausgabe in Tests
        $logger = new ConsoleLogger(LogLevel::DEBUG, enableDeduplication: false, stream: $this->stream);
        LoggerRegistry::setLogger($logger);
        ErrorLogTestClass::setLogger($logger);
    }

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
    }

    private function getStreamOutput(): string {
        rewind($this->stream);
        return stream_get_contents($this->stream) ?: '';
    }

    private function resetStream(): void {
        ftruncate($this->stream, 0);
        rewind($this->stream);
    }

    /**
     * Test: logInfo() als Instanzmethode
     */
    public function test_log_info_instance(): void {
        $this->testInstance->logInfo("Test info message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Test info message", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: logError() als Instanzmethode
     */
    public function test_log_error_instance(): void {
        $this->testInstance->logError("Test error message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Test error message", $output);
        $this->assertStringContainsString("error", strtolower($output));
    }

    /**
     * Test: logWarning() als Instanzmethode
     */
    public function test_log_warning_instance(): void {
        $this->testInstance->logWarning("Test warning message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Test warning message", $output);
        $this->assertStringContainsString("warning", strtolower($output));
    }

    /**
     * Test: logDebug() als Instanzmethode
     */
    public function test_log_debug_instance(): void {
        $this->testInstance->logDebug("Test debug message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Test debug message", $output);
        $this->assertStringContainsString("debug", strtolower($output));
    }

    /**
     * Test: logInfoHex() als Instanzmethode
     */
    public function test_log_info_hex_instance(): void {
        $this->testInstance->logInfoHex("ABC");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("ABC\n", $output);
        $this->assertStringContainsString("[str]: A  B  C", $output);
        $this->assertStringContainsString("[hex]: 41 42 43", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: logCritical() als Instanzmethode
     */
    public function test_log_critical_instance(): void {
        $this->testInstance->logCritical("Test critical message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Test critical message", $output);
        $this->assertStringContainsString("critical", strtolower($output));
    }

    /**
     * Test: logInfo() als statische Methode
     */
    public function test_log_info_static(): void {
        ErrorLogTestClass::logInfo("Static info message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Static info message", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: logError() als statische Methode
     */
    public function test_log_error_static(): void {
        ErrorLogTestClass::logError("Static error message");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Static error message", $output);
        $this->assertStringContainsString("error", strtolower($output));
    }

    /**
     * Test: logInfoHex() als statische Methode
     */
    public function test_log_info_hex_static(): void {
        ErrorLogTestClass::logInfoHex("XYZ");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("XYZ\n", $output);
        $this->assertStringContainsString("[str]: X  Y  Z", $output);
        $this->assertStringContainsString("[hex]: 58 59 5A", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: logErrorAndThrow() als Instanzmethode
     */
    public function test_log_error_and_throw_instance(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Error that throws");

        try {
            $this->testInstance->logErrorAndThrow(RuntimeException::class, "Error that throws");
        } finally {
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Error that throws", $output);
            $this->assertStringContainsString("error", strtolower($output));
        }
    }

    /**
     * Test: logCriticalAndThrow() als statische Methode
     */
    public function test_log_critical_and_throw_static(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Critical static error");

        try {
            ErrorLogTestClass::logCriticalAndThrow(RuntimeException::class, "Critical static error");
        } finally {
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Critical static error", $output);
            $this->assertStringContainsString("critical", strtolower($output));
        }
    }

    /**
     * Test: logAndThrow mit Kontext
     */
    public function test_log_and_throw_with_context(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Error with context");

        try {
            $this->testInstance->logErrorAndThrow(
                RuntimeException::class,
                "Error with context",
                ['user_id' => 123, 'action' => 'test']
            );
        } finally {
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Error with context", $output);
        }
    }

    /**
     * Test: logAndThrow mit vorheriger Exception (Chaining)
     */
    public function test_log_and_throw_with_previous_exception(): void {
        $previousException = new Exception("Previous error");

        try {
            $this->testInstance->logErrorAndThrow(
                RuntimeException::class,
                "Chained error",
                [],
                $previousException
            );
        } catch (RuntimeException $e) {
            $this->assertSame("Chained error", $e->getMessage());
            $this->assertSame($previousException, $e->getPrevious());
        }
    }

    /**
     * Test: Ungültige Methode wirft BadMethodCallException (Instanz)
     */
    public function test_invalid_method_throws_bad_method_call_exception_instance(): void {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/existiert nicht/');

        // Dynamischer Methodenname: Aufruf einer nicht existierenden Magic-Methode
        // löst __call() aus, das eine BadMethodCallException werfen muss.
        $method = $this->invalidMethodName();
        $this->testInstance->$method("test");
    }

    /**
     * Test: Ungültige Methode wirft BadMethodCallException (statisch)
     */
    public function test_invalid_method_throws_bad_method_call_exception_static(): void {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/existiert nicht/');

        // Dynamischer Methodenname: Aufruf einer nicht existierenden statischen
        // Magic-Methode löst __callStatic() aus, das eine BadMethodCallException werfen muss.
        $method = $this->invalidMethodName();
        ErrorLogTestClass::$method("test");
    }

    /**
     * Liefert einen zur Laufzeit zusammengesetzten, nicht existierenden Magic-Methodennamen.
     * Der Name ist bewusst kein Literal, da er ein nicht abgedecktes Log-Level ("Invalid")
     * verwendet, um das Fehlerverhalten von __call()/__callStatic() zu testen.
     */
    private function invalidMethodName(): string {
        return 'log' . ucfirst('invalid') . 'Method';
    }

    /**
     * Test: Alle Log-Level als Instanzmethoden
     */
    public function test_all_log_levels_instance(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level;
            $message = "Test {$level} message";

            $this->testInstance->$method($message);
            $output = $this->getStreamOutput();
            $this->resetStream();

            $this->assertStringContainsString($message, $output, "Level {$level} sollte geloggt werden");
        }
    }

    /**
     * Test: Alle Log-Level als statische Methoden
     */
    public function test_all_log_levels_static(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level;
            $message = "Static test {$level} message";

            ErrorLogTestClass::$method($message);
            $output = $this->getStreamOutput();
            $this->resetStream();

            $this->assertStringContainsString($message, $output, "Level {$level} sollte statisch geloggt werden");
        }
    }

    /**
     * Test: Alle expliziten LogAndThrow-Varianten (Error, Critical, Alert, Emergency)
     */
    public function test_all_log_and_throw_levels(): void {
        $levels = ['Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level . 'AndThrow';
            $message = "AndThrow test for {$level}";

            try {
                $this->testInstance->$method(RuntimeException::class, $message);
            } catch (RuntimeException $e) {
                $output = $this->getStreamOutput();
                $this->resetStream();
                $this->assertSame($message, $e->getMessage());
                $this->assertStringContainsString($message, $output);
            }
        }
    }

    // ========================================================================
    // Tests für die neuen erweiterten Funktionen
    // ========================================================================

    /**
     * Test: hasLogger() gibt true zurück wenn Logger gesetzt
     */
    public function test_has_logger_returns_true(): void {
        $this->assertTrue(ErrorLogTestClass::hasLogger());
    }

    /**
     * Test: getLogger() gibt den gesetzten Logger zurück
     */
    public function test_get_logger_returns_logger(): void {
        $logger = ErrorLogTestClass::getLogger();
        $this->assertInstanceOf(ConsoleLogger::class, $logger);
    }

    /**
     * Test: logException() loggt eine Exception mit Details
     */
    public function test_log_exception(): void {
        $exception = new RuntimeException("Test exception message");

        ErrorLogTestClass::logException($exception);
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("RuntimeException", $output);
        $this->assertStringContainsString("Test exception message", $output);
        $this->assertStringContainsString("error", strtolower($output));
    }

    /**
     * Test: logException() mit benutzerdefiniertem Level
     */
    public function test_log_exception_with_custom_level(): void {
        $exception = new InvalidArgumentException("Invalid argument");

        ErrorLogTestClass::logException($exception, LogLevel::WARNING);
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("InvalidArgumentException", $output);
        $this->assertStringContainsString("warning", strtolower($output));
    }

    /**
     * Test: logException() mit verketteter Exception
     */
    public function test_log_exception_with_previous_exception(): void {
        $previous = new Exception("Previous exception");
        $exception = new RuntimeException("Main exception", 0, $previous);

        ErrorLogTestClass::logException($exception);
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Main exception", $output);
    }

    /**
     * Test: logWarningIf() loggt nur wenn Bedingung wahr ist
     */
    public function test_log_warning_if_true(): void {
        ErrorLogTestClass::logWarningIf(true, "Should be logged");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Should be logged", $output);
        $this->assertStringContainsString("warning", strtolower($output));
    }

    /**
     * Test: logWarningIf() loggt nicht wenn Bedingung falsch ist
     */
    public function test_log_warning_if_false(): void {
        ErrorLogTestClass::logWarningIf(false, "Should NOT be logged");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertEmpty(trim($output));
    }

    /**
     * Test: logErrorUnless() loggt nur wenn Bedingung falsch ist
     */
    public function test_log_error_unless_false(): void {
        ErrorLogTestClass::logErrorUnless(false, "Should be logged");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Should be logged", $output);
        $this->assertStringContainsString("error", strtolower($output));
    }

    /**
     * Test: logErrorUnless() loggt nicht wenn Bedingung wahr ist
     */
    public function test_log_error_unless_true(): void {
        ErrorLogTestClass::logErrorUnless(true, "Should NOT be logged");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertEmpty(trim($output));
    }

    /**
     * Test: Alle Log-Level If Varianten
     */
    public function test_all_log_levels_if(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level . 'If';

            // Test mit true - sollte loggen
            ErrorLogTestClass::$method(true, "Conditional {$level} message");
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Conditional {$level} message", $output, "log{$level}If(true) sollte loggen");

            // Test mit false - sollte nicht loggen
            ErrorLogTestClass::$method(false, "Should not appear");
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertEmpty(trim($output), "log{$level}If(false) sollte nicht loggen");
        }
    }

    /**
     * Test: Alle Log-Level Unless Varianten
     */
    public function test_all_log_levels_unless(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level . 'Unless';

            // Test mit false - sollte loggen
            ErrorLogTestClass::$method(false, "Unless {$level} message");
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Unless {$level} message", $output, "log{$level}Unless(false) sollte loggen");

            // Test mit true - sollte nicht loggen
            ErrorLogTestClass::$method(true, "Should not appear");
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertEmpty(trim($output), "log{$level}Unless(true) sollte nicht loggen");
        }
    }

    /**
     * Test: logDebugWithTimer() führt Callback aus und loggt Zeit
     */
    public function test_log_debug_with_timer(): void {
        $result = ErrorLogTestClass::logDebugWithTimer(function () {
            usleep(10000); // 10ms warten
            return "timer result";
        }, "Test operation");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame("timer result", $result);
        $this->assertStringContainsString("Test operation", $output);
        $this->assertStringContainsString("completed", $output);
        $this->assertStringContainsString("ms", $output);
        $this->assertStringContainsString("debug", strtolower($output));
    }

    /**
     * Test: logInfoWithTimer() führt Callback aus und loggt Zeit auf Info-Level
     */
    public function test_log_info_with_timer(): void {
        $result = ErrorLogTestClass::logInfoWithTimer(function () {
            return 42;
        }, "Calculate answer");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame(42, $result);
        $this->assertStringContainsString("Calculate answer", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: logWarningWithTimer() loggt Fehler bei Exception
     */
    public function test_log_warning_with_timer_on_exception(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Timer callback failed");

        try {
            ErrorLogTestClass::logWarningWithTimer(function () {
                throw new RuntimeException("Timer callback failed");
            }, "Failing operation");
        } finally {
            $output = $this->getStreamOutput();
            $this->resetStream();
            $this->assertStringContainsString("Failing operation", $output);
            $this->assertStringContainsString("failed", strtolower($output));
        }
    }

    /**
     * Test: Alle Log-Level WithTimer Varianten
     */
    public function test_all_log_levels_with_timer(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level . 'WithTimer';

            $result = ErrorLogTestClass::$method(function () use ($level) {
                return "result_{$level}";
            }, "Operation {$level}");
            $output = $this->getStreamOutput();
            $this->resetStream();

            $this->assertSame("result_{$level}", $result, "log{$level}WithTimer sollte Ergebnis zurückgeben");
            $this->assertStringContainsString("Operation {$level}", $output, "log{$level}WithTimer sollte Description loggen");
            $this->assertStringContainsString("completed", $output);
        }
    }

    /**
     * Test: logDebugAndReturn() loggt und gibt Wert zurück
     */
    public function test_log_debug_and_return(): void {
        $result = ErrorLogTestClass::logDebugAndReturn(
            ["key" => "value"],
            "Returning data"
        );
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame(["key" => "value"], $result);
        $this->assertStringContainsString("Returning data", $output);
        $this->assertStringContainsString("debug", strtolower($output));
    }

    /**
     * Test: logInfoAndReturn() loggt auf Info-Level und gibt Wert zurück
     */
    public function test_log_info_and_return(): void {
        $result = ErrorLogTestClass::logInfoAndReturn("string value", "String returned");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame("string value", $result);
        $this->assertStringContainsString("String returned", $output);
        $this->assertStringContainsString("info", strtolower($output));
    }

    /**
     * Test: Alle Log-Level AndReturn Varianten
     */
    public function test_all_log_levels_and_return(): void {
        $levels = ['Debug', 'Info', 'Notice', 'Warning', 'Error', 'Critical', 'Alert', 'Emergency'];

        foreach ($levels as $level) {
            $method = 'log' . $level . 'AndReturn';
            $expectedValue = "value_{$level}";

            $result = ErrorLogTestClass::$method($expectedValue, "Return {$level} message");
            $output = $this->getStreamOutput();
            $this->resetStream();

            $this->assertSame($expectedValue, $result, "log{$level}AndReturn sollte Wert zurückgeben");
            $this->assertStringContainsString("Return {$level} message", $output, "log{$level}AndReturn sollte Nachricht loggen");
        }
    }

    /**
     * Test: logWarningAndReturn() mit Kontext
     */
    public function test_log_warning_and_return_with_context(): void {
        $result = ErrorLogTestClass::logWarningAndReturn(
            null,
            "Warning with context",
            ['user_id' => 123]
        );
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertNull($result);
        $this->assertStringContainsString("Warning with context", $output);
        $this->assertStringContainsString("warning", strtolower($output));
    }

    /**
     * Test: logInfoIf() als Instanzmethode
     */
    public function test_log_info_if_instance(): void {
        $this->testInstance->logInfoIf(true, "Instance conditional log");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertStringContainsString("Instance conditional log", $output);
    }

    /**
     * Test: logDebugAndReturn() als Instanzmethode
     */
    public function test_log_debug_and_return_instance(): void {
        $result = $this->testInstance->logDebugAndReturn(100, "Instance return");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame(100, $result);
        $this->assertStringContainsString("Instance return", $output);
    }

    /**
     * Test: logInfoWithTimer() als Instanzmethode
     */
    public function test_log_info_with_timer_instance(): void {
        $result = $this->testInstance->logInfoWithTimer(function () {
            return "instance timer result";
        }, "Instance timer operation");
        $output = $this->getStreamOutput();
        $this->resetStream();

        $this->assertSame("instance timer result", $result);
        $this->assertStringContainsString("Instance timer operation", $output);
    }

    /**
     * Test: logWithTimer mit ungültigem Argument wirft Exception
     */
    public function test_log_with_timer_invalid_argument_throws_exception(): void {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/Closure/');

        // Dynamischer Methodenname: bewusst ungültiges erstes Argument (keine Closure),
        // damit zur Laufzeit eine BadMethodCallException ausgelöst wird.
        $method = $this->withTimerMethodName();
        ErrorLogTestClass::$method("not a closure", "Invalid");
    }

    /**
     * Liefert den zur Laufzeit zusammengesetzten Namen einer WithTimer-Magic-Methode.
     * Der Name ist bewusst kein Literal, da der Aufruf gezielt mit einem ungültigen
     * (Nicht-Closure-)Argument erfolgt, um das Fehlerverhalten zu testen.
     */
    private function withTimerMethodName(): string {
        return 'log' . ucfirst('debug') . 'WithTimer';
    }

    /**
     * Test: createDebugContext() enthält Debug-Informationen
     */
    public function test_create_debug_context(): void {
        $context = ErrorLogTestClass::createDebugContext(['custom' => 'value']);

        $this->assertArrayHasKey('_debug', $context);
        $this->assertArrayHasKey('custom', $context);
        $this->assertSame('value', $context['custom']);

        $debug = $context['_debug'];
        $this->assertArrayHasKey('memory_usage', $debug);
        $this->assertArrayHasKey('memory_peak', $debug);
        $this->assertArrayHasKey('timestamp', $debug);
        $this->assertArrayHasKey('file', $debug);
        $this->assertArrayHasKey('line', $debug);
    }

    /**
     * Test: interpolateMessage() ersetzt Platzhalter
     */
    public function test_interpolate_message(): void {
        $message = "User {user} performed {action} on {item}";
        $context = [
            'user' => 'admin',
            'action' => 'delete',
            'item' => 'file.txt',
        ];

        $result = ErrorLogTestClass::interpolateMessage($message, $context);

        $this->assertSame("User admin performed delete on file.txt", $result);
    }

    /**
     * Test: interpolateMessage() behandelt verschiedene Typen
     */
    public function test_interpolate_message_with_different_types(): void {
        $message = "Count: {count}, Data: {data}, Object: {obj}";
        $context = [
            'count' => 42,
            'data' => ['a', 'b'],
            'obj' => new class {
                public function __toString() {
                    return 'MyObject';
                }
            },
        ];

        $result = ErrorLogTestClass::interpolateMessage($message, $context);

        $this->assertStringContainsString("Count: 42", $result);
        $this->assertStringContainsString('["a","b"]', $result);
        $this->assertStringContainsString("MyObject", $result);
    }

    /**
     * Test: interpolateMessage() ignoriert interne Schlüssel
     */
    public function test_interpolate_message_ignores_internal_keys(): void {
        $message = "Value: {value}, Debug: {_debug}";
        $context = [
            'value' => 'test',
            '_debug' => 'should not appear',
        ];

        $result = ErrorLogTestClass::interpolateMessage($message, $context);

        $this->assertStringContainsString("Value: test", $result);
        $this->assertStringContainsString("{_debug}", $result); // Bleibt unersetzt
    }

    /**
     * Test: logErrorAndThrow() mit Exception-Code
     */
    public function test_log_error_and_throw_with_code(): void {
        try {
            ErrorLogTestClass::logErrorAndThrow(
                RuntimeException::class,
                "Error with code",
                [],
                null,
                42
            );
        } catch (RuntimeException $e) {
            $this->assertSame(42, $e->getCode());
        }
    }

    /**
     * Test: createDebugContext() zeigt externen Caller, nicht interne Trait-Methoden
     *
     * Stellt sicher, dass interne Methoden wie doLogAndThrow, handleStandardLog etc.
     * im Debug-Kontext nicht erscheinen, sondern die erste externe aufrufende Methode.
     */
    public function test_create_debug_context_shows_external_caller(): void {
        // Rufe createDebugContext aus einer Wrapper-Methode auf
        $context = $this->wrapperMethodForDebugContext();

        $this->assertArrayHasKey('_debug', $context);
        $debug = $context['_debug'];

        // Die Funktion sollte wrapperMethodForDebugContext sein, nicht eine interne Trait-Methode
        $this->assertSame('wrapperMethodForDebugContext', $debug['function']);
        $this->assertSame(self::class, $debug['class']);
        $this->assertStringContainsString('ErrorLogTraitTest.php', $debug['file']);
        $this->assertGreaterThan(0, $debug['line']);
    }

    /**
     * Wrapper-Methode zum Testen des externen Callers
     *
     * @return array<string, mixed>
     */
    private function wrapperMethodForDebugContext(): array {
        return ErrorLogTestClass::createDebugContext(['extra' => 'data']);
    }

    /**
     * Test: Interne Trait-Methoden erscheinen nicht im Debug-Kontext
     *
     * Simuliert einen Aufruf wie ConfigLoader::logErrorAndThrow() und prüft,
     * dass doLogAndThrow nicht als Caller erscheint.
     */
    public function test_internal_methods_are_skipped_in_debug_context(): void {
        $context = $this->simulateExternalLibraryCall();

        $this->assertArrayHasKey('_debug', $context);
        $debug = $context['_debug'];

        // Die internen Methoden sollten NICHT erscheinen
        $internalMethods = [
            'doLogAndThrow',
            'logErrorAndThrow',
            'handleStandardLog',
            'handleMagicCall',
            'logInternal',
            '__call',
            '__callStatic',
        ];

        $this->assertNotContains(
            $debug['function'],
            $internalMethods,
            "Interne Trait-Methode '{$debug['function']}' sollte nicht im Debug-Kontext erscheinen"
        );
    }

    /**
     * Simuliert einen externen Bibliotheksaufruf
     *
     * @return array<string, mixed>
     */
    private function simulateExternalLibraryCall(): array {
        return ErrorLogTestClass::createDebugContext();
    }

    /**
     * Test: Verschachtelte Aufrufe zeigen den korrekten externen Caller
     */
    public function test_nested_calls_show_correct_external_caller(): void {
        $context = $this->outerMethod();

        $this->assertArrayHasKey('_debug', $context);
        $debug = $context['_debug'];

        // Sollte innerMethod zeigen (die createDebugContext direkt aufruft)
        $this->assertSame('innerMethod', $debug['function']);
    }

    /**
     * @return array<string, mixed>
     */
    private function outerMethod(): array {
        return $this->innerMethod();
    }

    /**
     * @return array<string, mixed>
     */
    private function innerMethod(): array {
        return ErrorLogTestClass::createDebugContext();
    }

    /**
     * Test: Bei Aufruf ohne Klassen-Kontext (Script) wird {script} als Funktion zurückgegeben
     *
     * Dieser Test simuliert einen Aufruf aus globalem Scope, indem geprüft wird,
     * dass die Funktion '{script}' zurückgegeben wird, wenn kein Caller-Frame existiert.
     */
    public function test_script_call_returns_script_as_function(): void {
        // Erstelle einen Kontext direkt aus der Test-Methode (wird als normaler Aufruf erkannt)
        $context = ErrorLogTestClass::createDebugContext();

        $this->assertArrayHasKey('_debug', $context);
        $debug = $context['_debug'];

        // Bei Test-Aufruf sollte die aufrufende Funktion angezeigt werden
        $this->assertNotNull($debug['function']);
        $this->assertNotEmpty($debug['file']);
        $this->assertGreaterThan(0, $debug['line']);
    }

    /**
     * Test: Debug-Kontext enthält alle erwarteten Felder
     */
    public function test_debug_context_contains_all_expected_fields(): void {
        $context = ErrorLogTestClass::createDebugContext(['custom' => 'value']);

        $this->assertArrayHasKey('_debug', $context);
        $this->assertArrayHasKey('custom', $context);
        $this->assertSame('value', $context['custom']);

        $debug = $context['_debug'];
        $this->assertArrayHasKey('memory_usage', $debug);
        $this->assertArrayHasKey('memory_peak', $debug);
        $this->assertArrayHasKey('timestamp', $debug);
        $this->assertArrayHasKey('file', $debug);
        $this->assertArrayHasKey('line', $debug);
        $this->assertArrayHasKey('function', $debug);
        $this->assertArrayHasKey('class', $debug);

        // Memory-Werte sollten positiv sein
        $this->assertGreaterThan(0, $debug['memory_usage']);
        $this->assertGreaterThan(0, $debug['memory_peak']);
        $this->assertIsFloat($debug['timestamp']);
    }

    /**
     * Test: Fallback-Logging (kein Logger registriert) enthält Level,
     * Nachricht und vor allem den Caller samt Datei/Zeile.
     */
    public function test_fallback_logging_includes_caller(): void {
        LoggerRegistry::resetLogger();

        $logFile = tempnam(sys_get_temp_dir(), 'etk_fallback_');
        $this->assertNotFalse($logFile);
        ini_set('error_log', $logFile);

        try {
            ErrorLogFallbackTestClass::logWarning('Fallback caller test');
            $output = (string) file_get_contents($logFile);
        } finally {
            ini_restore('error_log');
            @unlink($logFile);
        }

        $this->assertStringContainsString('[Warning]', $output);
        $this->assertStringContainsString('Fallback caller test', $output);
        // Die Quelle des Log-Aufrufs muss auch im Fallback sichtbar sein
        $this->assertStringContainsString(self::class . '::' . __FUNCTION__ . '()', $output);
        $this->assertStringContainsString(basename(__FILE__), $output);
    }

    /**
     * Test: Der Fallback (kein Logger registriert) unterdrückt Debug/Info —
     * die Diagnostik flutete sonst jeden nackten CLI-Aufruf mit seitenweisem
     * ClassLoader-/ConfigLoader-Echo auf STDERR. Notice und schwerer kommen
     * weiterhin durch; wer Debug will, registriert einen Logger.
     */
    public function test_fallback_logging_suppresses_debug_and_info(): void {
        LoggerRegistry::resetLogger();

        $logFile = tempnam(sys_get_temp_dir(), 'etk_fallback_');
        $this->assertNotFalse($logFile);
        ini_set('error_log', $logFile);

        try {
            ErrorLogFallbackTestClass::logDebug('debug soll verschwinden');
            ErrorLogFallbackTestClass::logInfo('info soll verschwinden');
            ErrorLogFallbackTestClass::logNotice('notice bleibt sichtbar');
            $output = (string) file_get_contents($logFile);
        } finally {
            ini_restore('error_log');
            @unlink($logFile);
        }

        $this->assertStringNotContainsString('debug soll verschwinden', $output);
        $this->assertStringNotContainsString('info soll verschwinden', $output);
        $this->assertStringContainsString('notice bleibt sichtbar', $output);
    }

    /**
     * Test: Ein Registry-Wechsel (neue Framework-App-Instanz im selben
     * Prozess: PHPUnit-Feature-Tests, Octane, Queue-Worker) muss beim
     * nächsten Log-Aufruf greifen — der Trait darf den zuvor über die
     * Registry aufgelösten Logger nicht statisch einfrieren.
     */
    public function test_registry_logger_switch_is_picked_up_without_stale_cache(): void {
        $streamA = fopen('php://memory', 'r+');
        $streamB = fopen('php://memory', 'r+');
        $this->assertNotFalse($streamA);
        $this->assertNotFalse($streamB);

        LoggerRegistry::resetLogger();
        LoggerRegistry::setLogger(new ConsoleLogger(LogLevel::DEBUG, enableDeduplication: false, stream: $streamA));
        ErrorLogRegistrySwitchTestClass::logInfo('first message');

        LoggerRegistry::resetLogger();
        LoggerRegistry::setLogger(new ConsoleLogger(LogLevel::DEBUG, enableDeduplication: false, stream: $streamB));
        ErrorLogRegistrySwitchTestClass::logInfo('second message');

        rewind($streamA);
        rewind($streamB);
        $outputA = (string) stream_get_contents($streamA);
        $outputB = (string) stream_get_contents($streamB);

        $this->assertStringContainsString('first message', $outputA);
        $this->assertStringNotContainsString('second message', $outputA);
        $this->assertStringContainsString('second message', $outputB);
    }

    /**
     * Test: Ein Logger, der einem einzelnen Objekt mitgegeben wird, gilt für dessen
     * Klasse. Der prozessweite Logger (oder der Resolver des Frameworks) bleibt.
     */
    public function test_logger_given_to_an_object_does_not_replace_the_process_wide_logger(): void {
        $processWide = new NullLogger;
        $own = new NullLogger;
        LoggerRegistry::resetLogger();
        LoggerRegistry::setLoggerResolver(static fn (): LoggerInterface => $processWide);

        new ErrorLogConstructorTestClass($own);
        new ErrorLogConstructorTestClass;

        $this->assertSame($own, ErrorLogConstructorTestClass::getLogger());
        $this->assertSame($processWide, LoggerRegistry::getLogger());
        $this->assertSame($processWide, ErrorLogRegistrySwitchTestClass::getLogger());
    }

    /**
     * Test: Ist sonst nichts eingerichtet, protokollieren auch die Klassen, die den Logger
     * nicht selbst bekommen (die HTTP-Exceptions eines Clients), in den Logger des Objekts.
     */
    public function test_logger_given_to_an_object_serves_other_classes_only_as_a_last_resort(): void {
        $own = new NullLogger;
        LoggerRegistry::resetLogger();
        new ErrorLogConstructorTestClass($own);
        $this->assertSame($own, ErrorLogRegistrySwitchTestClass::getLogger());

        $resolved = new NullLogger;
        LoggerRegistry::setLoggerResolver(static fn (): LoggerInterface => $resolved);
        $this->assertSame($resolved, ErrorLogRegistrySwitchTestClass::getLogger());

        LoggerRegistry::resetLogger();
        $this->assertNull(ErrorLogRegistrySwitchTestClass::getLogger());
    }

    /** Test: resetLogger() nimmt auch die Logger zurück, die Klassen für sich gesetzt haben. */
    public function test_reset_also_drops_the_loggers_of_single_classes(): void {
        new ErrorLogConstructorTestClass(new NullLogger);
        $this->assertTrue(ErrorLogConstructorTestClass::hasLogger());

        LoggerRegistry::resetLogger();
        $this->assertNull(ErrorLogConstructorTestClass::getLogger());
        $this->assertNull(ErrorLogTestClass::getLogger());
    }

    /** Test: setLogger() ohne Argument folgt der Registry, statt ihren jetzigen Logger festzuhalten. */
    public function test_set_logger_without_argument_follows_the_registry(): void {
        ErrorLogTestClass::setLogger();
        $next = new NullLogger;
        LoggerRegistry::setLogger($next);

        $this->assertSame($next, ErrorLogTestClass::getLogger());
    }

    /**
     * Test: Scheitert der Logger selbst, läuft der Aufrufer weiter und bekommt die
     * Exception, die er angefordert hat; der Eintrag geht in den Rückfall.
     */
    public function test_failing_logger_does_not_replace_the_requested_exception(): void {
        ErrorLogBrokenLoggerTestClass::setLogger(new class extends AbstractLogger {
            /** @param array<array-key, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void {
                throw new RuntimeException('Datenträger voll');
            }
        });
        $logFile = tempnam(sys_get_temp_dir(), 'etk_fallback_');
        $this->assertNotFalse($logFile);
        ini_set('error_log', $logFile);

        try {
            ErrorLogBrokenLoggerTestClass::logInfo('nur für den Logger');
            ErrorLogBrokenLoggerTestClass::logErrorAndThrow(InvalidArgumentException::class, 'Betrag {amount} fehlt', ['amount' => 5]);
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Betrag {amount} fehlt', $e->getMessage());
        } finally {
            ini_restore('error_log');
            $lines = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
            @unlink($logFile);
        }

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('RuntimeException: Datenträger voll', $lines[0]);
        $this->assertStringContainsString('Betrag 5 fehlt', $lines[1]);
    }

    /** Test: Eine unbekannte Stufe ist ein Fehler des Aufrufers und wird weiter geworfen (PSR-3). */
    public function test_unknown_level_still_reaches_the_caller(): void {
        $this->expectException(\Psr\Log\InvalidArgumentException::class);
        ErrorLogTestClass::logException(new RuntimeException('x'), 'verbose');
    }
}
