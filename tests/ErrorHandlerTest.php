<?php
/*
 * Created on   : Fri Apr 04 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ErrorHandlerTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ErrorException;
use ERRORToolkit\{ErrorHandler, LoggerRegistry};
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\{LogLevel, LoggerInterface, NullLogger};

class ErrorHandlerTest extends TestCase {
    private int $originalErrorReporting;

    protected function setUp(): void {
        // PHPUnit 11.5 setzt error_reporting auf 245 (nur Core/Compile),
        // was Warnings/Notices/Deprecations ausschließt. Für direkte
        // handleError()-Aufrufe brauchen wir die reale E_ALL-Konfiguration.
        $this->originalErrorReporting = error_reporting(E_ALL);
    }

    protected function tearDown(): void {
        error_reporting($this->originalErrorReporting);
        LoggerRegistry::resetLogger();
    }

    // --- createUnregistered ---------------------------------------

    public function test_create_unregistered_returns_instance(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $this->assertInstanceOf(ErrorHandler::class, $handler);
        $this->assertFalse($handler->isRegistered());
    }

    // --- handleError: Logging -------------------------------------

    public function test_warning_is_logged_as_warning(): void {
        $logger = $this->createMockLogger(LogLevel::WARNING, '[E_WARNING]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_WARNING, 'Test warning', __FILE__, __LINE__);
    }

    public function test_notice_is_logged_as_notice(): void {
        $logger = $this->createMockLogger(LogLevel::NOTICE, '[E_NOTICE]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_NOTICE, 'Test notice', __FILE__, __LINE__);
    }

    public function test_deprecated_is_logged_as_notice(): void {
        $logger = $this->createMockLogger(LogLevel::NOTICE, '[E_DEPRECATED]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_DEPRECATED, 'Deprecated feature', __FILE__, __LINE__);
    }

    public function test_user_warning_is_logged_as_warning(): void {
        $logger = $this->createMockLogger(LogLevel::WARNING, '[E_USER_WARNING]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_USER_WARNING, 'User warning', __FILE__, __LINE__);
    }

    public function test_user_notice_is_logged_as_notice(): void {
        $logger = $this->createMockLogger(LogLevel::NOTICE, '[E_USER_NOTICE]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_USER_NOTICE, 'User notice', __FILE__, __LINE__);
    }

    public function test_user_deprecated_is_logged_as_notice(): void {
        $logger = $this->createMockLogger(LogLevel::NOTICE, '[E_USER_DEPRECATED]');
        $handler = ErrorHandler::createUnregistered($logger);

        $handler->handleError(E_USER_DEPRECATED, 'User deprecated', __FILE__, __LINE__);
    }

    // --- handleError: error_reporting() Respekt -------------------

    public function test_suppressed_error_is_not_logged(): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('log');

        $handler = ErrorHandler::createUnregistered($logger);

        // Simuliere @ Operator: error_reporting(0)
        error_reporting(0);
        try {
            $result = $handler->handleError(E_WARNING, 'Suppressed', __FILE__, __LINE__);
            $this->assertFalse($result);
        } finally {
            error_reporting(E_ALL);
        }
    }

    public function test_handle_error_returns_true_when_handled(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $result = $handler->handleError(E_WARNING, 'Handled', __FILE__, __LINE__);
        $this->assertTrue($result);
    }

    // --- handleError: throwOnWarning ------------------------------

    public function test_throw_on_warning_throws_error_exception(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger, throwOnWarning: true);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Severe warning');

        $handler->handleError(E_WARNING, 'Severe warning', __FILE__, __LINE__);
    }

    public function test_throw_on_warning_does_not_throw_for_notice(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger, throwOnWarning: true);

        $result = $handler->handleError(E_NOTICE, 'Just a notice', __FILE__, __LINE__);
        $this->assertTrue($result);
    }

    public function test_throw_on_warning_does_not_throw_for_deprecated(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger, throwOnWarning: true);

        $result = $handler->handleError(E_DEPRECATED, 'Deprecated', __FILE__, __LINE__);
        $this->assertTrue($result);
    }

    // --- handleError: Immer-werfen bei E_USER_ERROR / E_RECOVERABLE_ERROR -

    public function test_user_error_always_throws(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Fatal user error');

        $handler->handleError(E_USER_ERROR, 'Fatal user error', __FILE__, __LINE__);
    }

    public function test_recoverable_error_always_throws(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Recoverable error');

        $handler->handleError(E_RECOVERABLE_ERROR, 'Recoverable error', __FILE__, __LINE__);
    }

    // --- handleError: Context enthält Details ---------------------

    public function test_error_context_contains_file_and_line(): void {
        $capturedContext = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $context) use (&$capturedContext) {
                    $capturedContext = $context;
                    return true;
                })
            );

        $handler = ErrorHandler::createUnregistered($logger);
        $handler->handleError(E_WARNING, 'test', '/some/file.php', 42);

        $this->assertSame('/some/file.php', $capturedContext['file']);
        $this->assertSame(42, $capturedContext['line']);
        $this->assertSame(E_WARNING, $capturedContext['severity']);
        $this->assertSame('E_WARNING', $capturedContext['severity_name']);
    }

    // --- handleException ------------------------------------------

    public function test_handle_exception_logs_critical(): void {
        $logger = $this->createMockLogger(LogLevel::CRITICAL, 'Nicht-gefangene Exception');
        $handler = ErrorHandler::createUnregistered($logger);

        $exception = new \RuntimeException('Something broke', 42);
        $handler->handleException($exception);
    }

    public function test_handle_exception_context_contains_details(): void {
        $capturedContext = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                LogLevel::CRITICAL,
                $this->anything(),
                $this->callback(function (array $context) use (&$capturedContext) {
                    $capturedContext = $context;
                    return true;
                })
            );

        $handler = ErrorHandler::createUnregistered($logger);
        $exception = new \InvalidArgumentException('Bad arg', 99);
        $handler->handleException($exception);

        $this->assertSame('InvalidArgumentException', $capturedContext['exception']);
        $this->assertSame('Bad arg', $capturedContext['message']);
        $this->assertSame(99, $capturedContext['code']);
        $this->assertArrayHasKey('trace', $capturedContext);
    }

    // --- handleShutdown -------------------------------------------

    public function test_handle_shutdown_with_no_error_does_nothing(): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('log');

        $handler = ErrorHandler::createUnregistered($logger);

        if (error_get_last() === null) {
            $handler->handleShutdown();
        } else {
            $this->markTestSkipped('error_get_last() ist nicht null');
        }
    }

    // --- Logger Fallback ------------------------------------------

    public function test_falls_back_to_logger_registry(): void {
        $logger = $this->createMockLogger(LogLevel::WARNING, '[E_WARNING]');
        LoggerRegistry::setLogger($logger);

        // Kein Logger übergeben -> nutzt LoggerRegistry
        $handler = ErrorHandler::createUnregistered();

        $handler->handleError(E_WARNING, 'Registry fallback', __FILE__, __LINE__);
    }

    public function test_falls_back_to_error_log_when_no_logger(): void {
        $this->expectNotToPerformAssertions();

        LoggerRegistry::resetLogger();
        $handler = ErrorHandler::createUnregistered();

        // error_log() Fallback -> kein Crash erwartet
        $handler->handleError(E_NOTICE, 'No logger available', __FILE__, __LINE__);
    }

    /**
     * Ein Logger, der selbst wirft (volle Platte, fehlende Rechte), darf den gemeldeten
     * Fehler weder verdecken noch den Handler abbrechen.
     */
    public function test_failing_logger_does_not_hide_the_original_error(): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('log')->willThrowException(new \RuntimeException('Platte voll'));
        $errorLog = tempnam(sys_get_temp_dir(), 'etk_handler_');
        $this->assertNotFalse($errorLog);
        ini_set('error_log', $errorLog);

        try {
            $handler = ErrorHandler::createUnregistered($logger);
            $handler->handleException(new \RuntimeException('eigentlicher Fehler'));
            $handled = $handler->handleError(E_WARNING, 'eigentliche Warnung', __FILE__, __LINE__);
            $output = (string) file_get_contents($errorLog);
        } finally {
            ini_restore('error_log');
            unlink($errorLog);
        }

        $this->assertTrue($handled);
        $this->assertStringContainsString('eigentlicher Fehler', $output);
        $this->assertStringContainsString('eigentliche Warnung', $output);
        $this->assertStringContainsString('Platte voll', $output);
    }

    // --- Integration: register/unregister (separater Prozess) -----

    #[RunInSeparateProcess]
    public function test_register_and_unregister_lifecycle(): void {
        $handler = ErrorHandler::register(new NullLogger);
        $this->assertTrue($handler->isRegistered());

        $handler->unregister();
        $this->assertFalse($handler->isRegistered());
    }

    #[RunInSeparateProcess]
    public function test_unregister_twice_is_harmless(): void {
        $handler = ErrorHandler::register(new NullLogger);
        $handler->unregister();
        $handler->unregister();
        $this->assertFalse($handler->isRegistered());
    }

    #[RunInSeparateProcess]
    public function test_trigger_user_warning_is_captured(): void {
        $captured = false;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('log')
            ->willReturnCallback(function () use (&$captured) {
                $captured = true;
            });

        $handler = ErrorHandler::register($logger);

        trigger_error('Integration test warning', E_USER_WARNING);

        $this->assertTrue($captured, 'Logger wurde nicht aufgerufen');
        $handler->unregister();
    }

    #[RunInSeparateProcess]
    public function test_trigger_user_notice_is_captured(): void {
        $captured = false;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('log')
            ->willReturnCallback(function () use (&$captured) {
                $captured = true;
            });

        $handler = ErrorHandler::register($logger);

        trigger_error('Integration test notice', E_USER_NOTICE);

        $this->assertTrue($captured, 'Logger wurde nicht aufgerufen');
        $handler->unregister();
    }

    // --- Mehrfach-Registrierung ---------------------------------

    #[RunInSeparateProcess]
    public function test_double_register_throws_logic_exception(): void {
        $handler = ErrorHandler::register(new NullLogger);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('bereits registriert');

        ErrorHandler::register(new NullLogger);
    }

    #[RunInSeparateProcess]
    public function test_can_re_register_after_unregister(): void {
        $handler = ErrorHandler::register(new NullLogger);
        $handler->unregister();

        $handler2 = ErrorHandler::register(new NullLogger);
        $this->assertTrue($handler2->isRegistered());
        $handler2->unregister();
    }

    #[RunInSeparateProcess]
    public function test_get_active_instance_returns_registered_handler(): void {
        $this->assertNull(ErrorHandler::getActiveInstance());

        $handler = ErrorHandler::register(new NullLogger);
        $this->assertSame($handler, ErrorHandler::getActiveInstance());

        $handler->unregister();
        $this->assertNull(ErrorHandler::getActiveInstance());
    }

    // --- Listener/Callback-System ---------------------------------

    public function test_listener_is_called_on_matching_level(): void {
        $called = false;
        $capturedMessage = '';
        $capturedContext = [];

        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $handler->addListener(LogLevel::WARNING, function (string $message, array $context) use (&$called, &$capturedMessage, &$capturedContext) {
            $called = true;
            $capturedMessage = $message;
            $capturedContext = $context;
        });

        $handler->handleError(E_WARNING, 'Listener test', __FILE__, __LINE__);

        $this->assertTrue($called, 'Listener wurde nicht aufgerufen');
        $this->assertStringContainsString('Listener test', $capturedMessage);
        $this->assertSame('E_WARNING', $capturedContext['severity_name']);
    }

    public function test_listener_is_not_called_on_different_level(): void {
        $called = false;

        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $handler->addListener(LogLevel::CRITICAL, function () use (&$called) {
            $called = true;
        });

        // E_WARNING -> LogLevel::WARNING, nicht CRITICAL
        $handler->handleError(E_WARNING, 'No listener expected', __FILE__, __LINE__);

        $this->assertFalse($called, 'Listener sollte nicht aufgerufen werden');
    }

    public function test_multiple_listeners_on_same_level(): void {
        $count = 0;

        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $handler->addListener(LogLevel::WARNING, function () use (&$count) {
            $count++;
        });
        $handler->addListener(LogLevel::WARNING, function () use (&$count) {
            $count++;
        });

        $handler->handleError(E_WARNING, 'Multi listener', __FILE__, __LINE__);

        $this->assertSame(2, $count);
    }

    public function test_listener_exception_does_not_crash_handler(): void {
        $secondCalled = false;

        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $handler->addListener(LogLevel::WARNING, function () {
            throw new \RuntimeException('Listener kaputt');
        });
        $handler->addListener(LogLevel::WARNING, function () use (&$secondCalled) {
            $secondCalled = true;
        });

        // Handler darf nicht crashen trotz fehlerhaftem Listener
        $result = $handler->handleError(E_WARNING, 'Robust test', __FILE__, __LINE__);

        $this->assertTrue($result);
        $this->assertTrue($secondCalled, 'Zweiter Listener muss trotzdem aufgerufen werden');
    }

    public function test_listener_on_exception_level(): void {
        $called = false;

        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $handler->addListener(LogLevel::CRITICAL, function () use (&$called) {
            $called = true;
        });

        $handler->handleException(new \RuntimeException('Test'));

        $this->assertTrue($called, 'CRITICAL-Listener sollte bei Exception aufgerufen werden');
    }

    public function test_add_listener_returns_self_for_chaining(): void {
        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $result = $handler->addListener(LogLevel::WARNING, function () {});
        $this->assertSame($handler, $result);
    }

    // --- exitOnException ------------------------------------------

    public function test_exit_on_exception_default_false_for_unregistered(): void {
        $this->expectNotToPerformAssertions();

        // createUnregistered hat exitOnException=false als Default
        $handler = ErrorHandler::createUnregistered(new NullLogger);
        $exception = new \RuntimeException('No exit');

        // Sollte NICHT exit() aufrufen -> einfach zurückkehren (kein Exit = Erfolg)
        $handler->handleException($exception);
    }

    // --- HTTP-Status ----------------------------------------------

    /**
     * Ohne Handler beantwortet PHP eine ungefangene Exception mit 500. Mit Handler darf sie
     * nicht als leere Erfolgsseite ankommen - und keine Einzelheiten verraten.
     */
    public function test_uncaught_exception_in_the_web_answers_with_status_500(): void {
        $script = 'require $_SERVER["DOCUMENT_ROOT"] . "/autoload.php"; ini_set("display_errors", "0");'
            . ' ERRORToolkit\ErrorHandler::register(new Psr\Log\NullLogger, exitOnException: isset($_GET["exit"]));'
            . ' if (isset($_GET["status"])) { http_response_code((int) $_GET["status"]); }'
            . ' if (isset($_GET["sent"])) { echo "Anfang"; flush(); }'
            . ' throw new RuntimeException("geheimer Pfad");';

        $answers = $this->requestFromWebServer($script, ['?exit=1', '?', '?exit=1&status=503', '?exit=1&status=302', '?exit=1&sent=1']);

        $this->assertSame([
            '?exit=1' => [500, ''],
            '?' => [500, ''],
            '?exit=1&status=503' => [503, ''],
            '?exit=1&status=302' => [500, ''],
            '?exit=1&sent=1' => [200, 'Anfang'],
        ], $answers);
    }

    /** Ein Framework, das den Handler selbst aufruft, bestimmt seine Antwort auch selbst. */
    public function test_unregistered_handler_leaves_the_http_status_alone(): void {
        $script = 'require $_SERVER["DOCUMENT_ROOT"] . "/autoload.php";'
            . ' ERRORToolkit\ErrorHandler::createUnregistered(new Psr\Log\NullLogger)->handleException(new RuntimeException("x"));'
            . ' echo "Fehlerseite";';

        $this->assertSame(['?' => [200, 'Fehlerseite']], $this->requestFromWebServer($script, ['?']));
    }

    // --- Hilfsmethoden --------------------------------------------

    /**
     * Führt das Skript im eingebauten Webserver aus (die CLI kennt keinen HTTP-Status).
     *
     * @param list<string> $queries
     * @return array<string, array{int, string}> Abfrage => Status und Inhalt
     */
    private function requestFromWebServer(string $script, array $queries): array {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ertk_web_' . uniqid();
        mkdir($root);
        file_put_contents($root . '/autoload.php', '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';');
        file_put_contents($root . '/index.php', '<?php ' . $script);
        $log = ['file', $root . '/server.log', 'a'];
        $server = proc_open([PHP_BINARY, '-S', $address, '-t', $root], [['pipe', 'r'], $log, $log], $pipes);
        $this->assertIsResource($server);

        try {
            $answers = [];
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
            $deadline = microtime(true) + 10;
            foreach ($queries as $query) {
                // Der Server braucht einen Augenblick, bis er Verbindungen annimmt
                while (($answer = @fopen("http://$address/index.php$query", 'r', false, $context)) === false) {
                    $this->assertLessThan($deadline, microtime(true), 'Webserver antwortet nicht: ' . file_get_contents($root . '/server.log'));
                    usleep(20_000);
                }
                $headers = stream_get_meta_data($answer)['wrapper_data'] ?? null;
                $statusLine = is_array($headers) && is_string($headers[0] ?? null) ? $headers[0] : '';
                $answers[$query] = [(int) (explode(' ', $statusLine)[1] ?? 0), (string) stream_get_contents($answer)];
                fclose($answer);
            }

            return $answers;
        } finally {
            proc_terminate($server);
            proc_close($server);
            array_map('unlink', glob($root . '/*') ?: []);
            rmdir($root);
        }
    }

    private function createMockLogger(string $expectedLevel, string $messageContains): LoggerInterface {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                $expectedLevel,
                $this->stringContains($messageContains),
                $this->callback(fn (mixed $value): bool => is_array($value))
            );
        return $logger;
    }
}
