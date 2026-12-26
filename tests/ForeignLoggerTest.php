<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ForeignLoggerTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ArrayObject;
use ERRORToolkit\{ErrorHandler, LogFilter, LoggerRegistry};
use ERRORToolkit\Logger\ConsoleLogger;
use ERRORToolkit\Traits\ErrorLog;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel};
use RuntimeException;
use Stringable;

/** Fixture ohne eigenen Logger: jeder Aufruf geht über die Registry. */
class ForeignLoggerConsumer {
    use ErrorLog;
}

/**
 * Logger außerhalb dieses Pakets (Laravel, Monolog) schwärzen nicht und lassen
 * Zeilenumbrüche stehen; beides muss vor der Weitergabe geschehen sein.
 */
class ForeignLoggerTest extends TestCase {
    private const FORGED = "\n[2026-12-25 10:00:00] production.INFO: forged";

    /** @var ArrayObject<int, array{string, string, array<array-key, mixed>}> */
    private ArrayObject $entries;

    protected function setUp(): void {
        $this->entries = new ArrayObject;
        LoggerRegistry::resetLogger();
        LoggerRegistry::setLogger(new class($this->entries) extends AbstractLogger {
            /** @param ArrayObject<int, array{string, string, array<array-key, mixed>}> $entries */
            public function __construct(private readonly ArrayObject $entries) {}

            /** @param array<array-key, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void {
                $this->entries->append([is_string($level) ? $level : '', (string) $message, $context]);
            }
        });
    }

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
    }

    /** @return array{string, string, array<array-key, mixed>} */
    private function lastEntry(): array {
        $entry = $this->entries[count($this->entries) - 1] ?? null;
        $this->assertNotNull($entry, 'Der Logger hat keinen Eintrag bekommen');

        return $entry;
    }

    public function test_secrets_in_the_context_are_redacted_and_the_context_stays_an_array(): void {
        ForeignLoggerConsumer::logError('Token abgelehnt', [
            'authorization' => 'Bearer SECRET3',
            'response_headers' => ['Set-Cookie' => 'sid=SECRET4', 'Content-Type' => 'text/html'],
            'attempt' => 2,
        ]);

        $this->assertSame([LogLevel::ERROR, 'Token abgelehnt', [
            'authorization' => '[redacted]',
            'response_headers' => ['Set-Cookie' => '[redacted]', 'Content-Type' => 'text/html'],
            'attempt' => 2,
        ]], $this->lastEntry());
    }

    public function test_control_characters_are_removed_from_the_message(): void {
        ForeignLoggerConsumer::logError('Token abgelehnt' . self::FORGED . "\x1B[31m");

        $this->assertSame('Token abgelehnt[2026-12-25 10:00:00] production.INFO: forged[31m', $this->lastEntry()[1]);
    }

    public function test_control_characters_in_placeholder_values_are_removed(): void {
        ForeignLoggerConsumer::logError('Datei {file} abgelehnt', ['file' => 'a.csv' . self::FORGED]);

        $this->assertStringNotContainsString("\n", $this->lastEntry()[1]);
    }

    /** Laravels Formatter gibt das "\n" des Kontext-JSON wieder als Umbruch aus. */
    public function test_line_breaks_in_context_texts_are_written_out(): void {
        ForeignLoggerConsumer::logError('Antwort', [
            'body' => "erste\r\nzweite" . self::FORGED,
            'nested' => ["key\n[x]" => "a\rb\x00c\td"],
        ]);

        $this->assertSame([
            'body' => 'erste\nzweite\n[2026-12-25 10:00:00] production.INFO: forged',
            'nested' => ['key\n[x]' => "a\\nbc\td"],
        ], $this->lastEntry()[2]);
    }

    public function test_a_stack_trace_keeps_its_lines_but_no_other_break(): void {
        ForeignLoggerConsumer::logException(new RuntimeException('kaputt' . self::FORGED));
        [, $message, $context] = $this->lastEntry();

        $this->assertStringNotContainsString("\n", $message);
        $this->assertIsString($context['message']);
        $this->assertStringNotContainsString("\n", $context['message']);
        $this->assertIsString($context['trace']);
        $this->assertStringContainsString("\n#1 ", $context['trace']);

        ForeignLoggerConsumer::logError('x', ['trace' => "#0 {main}\n#1 a" . self::FORGED . "\r\n#2 b"]);
        $this->assertSame("#0 {main}\n#1 a\\n[2026-12-25 10:00:00] production.INFO: forged\n#2 b", $this->lastEntry()[2]['trace']);
    }

    public function test_an_exception_in_the_context_stays_an_object(): void {
        $exception = new RuntimeException('kaputt');
        ForeignLoggerConsumer::logError('Fehler', ['exception' => $exception, 'token' => 'SECRET']);

        $this->assertSame(['exception' => $exception, 'token' => '[redacted]'], $this->lastEntry()[2]);
    }

    public function test_every_logging_variant_is_covered(): void {
        $context = ['password' => 'SECRET'];
        ForeignLoggerConsumer::logErrorIf(true, "a\nb", $context);
        ForeignLoggerConsumer::logErrorUnless(false, "a\nb", $context);
        ForeignLoggerConsumer::logErrorAndReturn(1, "a\nb", $context);
        try {
            ForeignLoggerConsumer::logErrorAndThrow(RuntimeException::class, "a\nb", $context);
        } catch (RuntimeException $e) {
            $this->assertSame("a\nb", $e->getMessage(), 'Die Exception selbst behält ihren Text');
        }

        $this->assertCount(4, $this->entries);
        foreach ($this->entries as $entry) {
            $this->assertSame([LogLevel::ERROR, 'ab', ['password' => '[redacted]']], $entry);
        }
    }

    public function test_the_error_handler_cleans_entries_for_a_foreign_logger_but_not_for_listeners(): void {
        $handler = ErrorHandler::createUnregistered();
        $heard = null;
        $handler->addListener(LogLevel::CRITICAL, static function (string $message) use (&$heard): void {
            $heard = $message;
        });
        $handler->handleException(new RuntimeException('kaputt' . self::FORGED));

        $this->assertStringNotContainsString("\n", $this->lastEntry()[1]);
        $this->assertIsString($heard);
        $this->assertStringContainsString(self::FORGED, $heard);
    }

    public function test_without_a_logger_a_line_break_cannot_forge_a_line(): void {
        LoggerRegistry::resetLogger();
        $file = tempnam(sys_get_temp_dir(), 'etk_foreign_');
        $this->assertNotFalse($file);
        ini_set('error_log', $file);
        try {
            ForeignLoggerConsumer::logError('Token abgelehnt' . self::FORGED);
            ErrorHandler::createUnregistered()->handleException(new RuntimeException('kaputt' . self::FORGED));
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        } finally {
            ini_restore('error_log');
            @unlink($file);
        }

        $this->assertCount(2, $lines);
    }

    /**
     * Monolog setzt Platzhalter selbst noch einmal ein. "{internal}" aus einem Wert (Dateiname,
     * Antwort eines Dienstes) darf dort nicht durch einen anderen Kontextwert ersetzt werden.
     */
    public function test_a_placeholder_inside_a_value_is_not_replaced_by_another_value(): void {
        $context = ['name' => '{internal}', 'internal' => 'INTERNAL-VALUE'];
        $exception = new RuntimeException('Vorlage {line} fehlt');

        ForeignLoggerConsumer::logError('Upload {name} {unknown}', $context);
        $this->assertSame('Upload { internal } {unknown}', $this->lastEntryInterpolatedAgain());
        ForeignLoggerConsumer::logException($exception);
        $this->assertStringContainsString('Vorlage { line } fehlt', $this->lastEntryInterpolatedAgain());
        ErrorHandler::createUnregistered()->handleException($exception);
        $this->assertStringContainsString('Vorlage { line } fehlt', $this->lastEntryInterpolatedAgain());
    }

    /** Der Kontext der letzten Zeile noch einmal eingesetzt, wie es der PsrLogMessageProcessor tut. */
    private function lastEntryInterpolatedAgain(): string {
        [, $message, $context] = $this->lastEntry();
        foreach ($context as $key => $value) {
            $message = str_replace('{' . $key . '}', is_scalar($value) ? (string) $value : '[object]', $message);
        }

        return $message;
    }

    public function test_own_loggers_insert_each_value_once(): void {
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        LoggerRegistry::setLogger(new ConsoleLogger(LogLevel::DEBUG, false, $stream));
        $context = ['name' => '{internal}', 'internal' => 'INTERNAL-VALUE'];

        ForeignLoggerConsumer::logError('Upload {name}', $context);
        LogFilter::set(static fn (string $text): string => $text);
        try {
            ForeignLoggerConsumer::logError('Mit Filter {name}', $context);
        } finally {
            LogFilter::set(null);
        }
        ForeignLoggerConsumer::logException(new RuntimeException('Vorlage {line} fehlt'));
        ErrorHandler::createUnregistered()->handleException(new RuntimeException('Datei {file} fehlt'));
        rewind($stream);
        $output = (string) stream_get_contents($stream);

        $this->assertStringContainsString(']: Upload {internal} {', $output);
        $this->assertStringContainsString(']: Mit Filter { internal } {', $output);
        $this->assertStringContainsString('RuntimeException: Vorlage { line } fehlt in ', $output);
        $this->assertStringContainsString('RuntimeException: Datei { file } fehlt in ', $output);
    }

    /** U+0085, U+2028 und U+2029 brechen in manchen Anzeigen um wie "\n". */
    public function test_unicode_line_separators_in_context_texts_are_written_out(): void {
        ForeignLoggerConsumer::logError("a\u{2028}b", ['body' => "a\u{2028}b\u{85}c\u{9B}31m Straße €"]);

        $this->assertSame([LogLevel::ERROR, 'ab', ['body' => 'a\nb\nc31m Straße €']], $this->lastEntry());
    }

    /** Die eigenen Logger erledigen beides selbst und bekommen Nachricht und Kontext wie gemeldet. */
    public function test_own_loggers_receive_the_entry_unchanged(): void {
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        $logger = new class(LogLevel::DEBUG, false, $stream) extends ConsoleLogger {
            /** @var array{string, array<array-key, mixed>}|null */
            public ?array $received = null;

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->received = [(string) $message, $context];
                parent::log($level, $message, $context);
            }
        };
        LoggerRegistry::setLogger($logger);

        ForeignLoggerConsumer::logError("a\nb {token}", ['token' => 'SECRET']);
        rewind($stream);

        $this->assertSame(["a\nb {token}", ['token' => 'SECRET']], $logger->received);
        $this->assertStringContainsString('ab [redacted] {"token":"[redacted]"}', (string) stream_get_contents($stream));
    }
}
