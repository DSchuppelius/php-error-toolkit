<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LogFilterTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use Closure;
use ERRORToolkit\Contracts\Abstracts\LoggerAbstract;
use ERRORToolkit\{ErrorHandler, LogFilter, LoggerRegistry};
use ERRORToolkit\Logger\{ConsoleLogger, FileLogger};
use ERRORToolkit\Traits\ErrorLog;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

/** Der Trait-Logger dieser Klasse wird nie gesetzt: sie geht über die Registry oder den Rückfall. */
class LogFilterTestClass {
    use ErrorLog;
}

class LogFilterTest extends TestCase {
    /** @var resource */
    private $stream;

    protected function setUp(): void {
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            $this->fail('Konnte keinen Memory-Stream öffnen.');
        }
        $this->stream = $stream;
    }

    protected function tearDown(): void {
        LogFilter::set(null);
        LoggerRegistry::resetLogger();
    }

    private function logger(string $level = LogLevel::DEBUG, bool $deduplicate = false): ConsoleLogger {
        return new ConsoleLogger($level, $deduplicate, $this->stream);
    }

    private function written(): string {
        rewind($this->stream);

        return stream_get_contents($this->stream) ?: '';
    }

    /** Ersetzt jedes "alice" durch "***". */
    private static function hideAlice(): Closure {
        return static fn (string $text): string => str_replace('alice', '***', $text);
    }

    /** Protokolliert dasselbe ohne und mit einem Filter, der nichts ändert, und vergleicht die Zeilen. */
    private function assertSameLine(string $message, mixed $context): void {
        $lines = [];
        foreach ([null, static fn (string $text): string => $text] as $filter) {
            ftruncate($this->stream, 0);
            LogFilter::set($filter);
            $this->logger()->warning($message, is_array($context) ? $context : ['value' => $context]);
            $lines[] = preg_replace('/\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\]/', '[t]', $this->written());
        }
        $this->assertSame($lines[0], $lines[1]);
    }

    public function test_without_a_filter_nothing_changes(): void {
        $this->assertNull(LogFilter::get());
        $this->assertFalse(LogFilter::isActive());
        $this->assertSame('alice', LogFilter::apply('alice'));
        $this->assertSame(['alice' => 'alice'], LogFilter::applyToContext(['alice' => 'alice']));

        $this->logger()->info('user alice', ['name' => 'alice']);
        $this->assertStringContainsString(': user alice {"name":"alice"}', $this->written());
    }

    public function test_a_filter_that_changes_nothing_leaves_the_line_as_it_was(): void {
        $this->assertSameLine('plain', []);
        $this->assertSameLine('with {a} and {missing}', ['a' => 'x/ü', 'n' => 1, 'f' => 0.1, 'g' => 2.0, 'b' => false, 'z' => null]);
        $this->assertSameLine('nested', ['list' => ['a', ['k' => 'v']], 'map' => ['x' => ['y' => 1]], 'empty' => []]);
        $this->assertSameLine('objects', [
            'exception' => new RuntimeException('text'),
            'object' => (object) ['a' => (object) [], 'b' => [], 'c' => 1.5],
            'enum' => \ERRORToolkit\Enums\LogType::cases()[0],
        ]);
        $this->assertSameLine('hex', [LoggerAbstract::CONTEXT_KEY_MESSAGE_HEX => true]);
        $this->assertSameLine('secret {password}', ['password' => 'hunter2']);
    }

    public function test_message_and_placeholders_are_filtered(): void {
        LogFilter::set(self::hideAlice());

        $this->logger()->info('user alice via {name}', ['name' => 'alice']);

        $this->assertStringContainsString(': user *** via *** {"name":"***"}', $this->written());
    }

    /** Erst zusammengesetzt ergibt sich der Text, den der Filter kennt. */
    public function test_the_filter_sees_the_finished_message(): void {
        LogFilter::set(self::hideAlice());

        $this->logger()->info('user {first}{second}', ['first' => 'al', 'second' => 'ice']);

        $this->assertStringContainsString(': user *** ', $this->written());
    }

    public function test_nested_context_values_and_keys_are_filtered(): void {
        LogFilter::set(self::hideAlice());

        $this->logger()->info('nested', ['a' => ['b' => ['alice', 7, true, null]], 'files' => ['alice' => 1]]);

        $this->assertStringContainsString('{"a":{"b":["***",7,true,null]},"files":{"***":1}}', $this->written());
    }

    public function test_keys_that_become_equal_do_not_replace_each_other(): void {
        LogFilter::set(static fn (string $text): string => str_replace(['alice', 'bob'], '***', $text));

        $this->assertSame(
            ['***' => 1, '*** (2)' => 2, 'carol' => 3],
            LogFilter::applyToContext(['alice' => 1, 'bob' => 2, 'carol' => 3])
        );
    }

    public function test_objects_in_the_context_are_filtered(): void {
        LogFilter::set(self::hideAlice());

        $json = new class implements JsonSerializable {
            /** @return array<string, mixed> */
            public function jsonSerialize(): array {
                return ['user' => ['name' => 'alice']];
            }
        };
        $public = new class {
            public string $name = 'alice';
            public ?object $self = null;
        };
        $public->self = $public;

        $this->logger()->info('objects', ['json' => $json, 'public' => $public]);

        $output = $this->written();
        $this->assertStringNotContainsString('alice', $output);
        $this->assertStringContainsString('"json":{"user":{"name":"***"}}', $output);
        $this->assertStringContainsString('"public":{"name":"***"', $output);
    }

    public function test_exception_texts_and_traces_are_filtered(): void {
        LogFilter::set(static fn (string $text): string => str_replace(['alice', 'LogFilterTest.php'], ['***', 'hidden.php'], $text));
        LoggerRegistry::setLogger(new ConsoleLogger(LogLevel::ERROR, false, $this->stream));

        LogFilterTestClass::logException(new RuntimeException('outer alice', 0, new RuntimeException('inner alice')));
        LogFilterTestClass::logError('failed: {exception}', ['exception' => new RuntimeException('direct alice')]);

        $output = $this->written();
        $this->assertStringNotContainsString('alice', $output);
        $this->assertStringNotContainsString('LogFilterTest.php', $output, 'Pfade in Spur und Kontext');
        $this->assertStringContainsString('outer ***', $output);
        $this->assertStringContainsString('"message":"inner ***"', $output);
        $this->assertStringContainsString('direct ***', $output);
        $this->assertStringContainsString('hidden.php', $output);
    }

    public function test_secrets_stay_masked_when_the_filter_changes_their_key(): void {
        LogFilter::set(static fn (string $text): string => str_replace('password', 'word', $text));

        $this->logger()->info('login {password}', ['password' => 'hunter2']);

        $output = $this->written();
        $this->assertStringNotContainsString('hunter2', $output);
        $this->assertStringContainsString('{"word":"[redacted]"}', $output);
    }

    public function test_hex_lines_show_the_filtered_text(): void {
        LogFilter::set(static fn (string $text): string => str_replace('ABC', 'X', $text));

        $this->logger()->info('ABC', [LoggerAbstract::CONTEXT_KEY_MESSAGE_HEX => true]);

        $output = $this->written();
        $this->assertStringContainsString('[hex]: 58', $output);
        $this->assertStringNotContainsString('41', (string) strstr($output, '[hex]'));
    }

    public function test_deduplication_compares_and_keeps_the_filtered_text(): void {
        LogFilter::set(static fn (string $text): string => str_replace(['alice', 'bob'], '***', $text));
        $logger = $this->logger(deduplicate: true);

        $logger->info('user alice', ['name' => 'alice']);
        $logger->info('user bob', ['name' => 'bob']);
        $logger->flushDuplicates();

        $output = $this->written();
        $this->assertSame(2, substr_count($output, 'user ***'));
        $this->assertStringContainsString('user *** (x1) {"name":"***"}', $output);
        $this->assertStringNotContainsString('alice', $output);
    }

    public function test_entries_below_the_log_level_do_not_reach_the_filter(): void {
        $calls = 0;
        LogFilter::set(static function (string $text) use (&$calls): string {
            $calls++;

            return $text;
        });

        $logger = $this->logger(LogLevel::WARNING);
        $logger->debug('debug', ['a' => 'b']);
        $logger->notice('notice', ['a' => 'b']);
        LogFilterTestClass::logInfo('ohne Logger unterdrückt');
        $this->assertSame(0, $calls);

        $logger->warning('warning', ['a' => 'b']);
        $this->assertGreaterThan(0, $calls);
    }

    public function test_a_failing_filter_withholds_the_text_and_logging_goes_on(): void {
        LogFilter::set(static function (string $text): string {
            if (str_contains($text, 'alice')) {
                throw new RuntimeException('cannot handle ' . $text);
            }

            return $text;
        });

        $logger = $this->logger();
        $logger->error('user alice', ['name' => 'alice', 'id' => 7]);
        $logger->error('user carol');

        $output = $this->written();
        $this->assertStringNotContainsString('alice', $output);
        $this->assertStringContainsString(': ' . LogFilter::WITHHELD . ' {"name":"' . LogFilter::WITHHELD . '","id":7}', $output);
        $this->assertStringContainsString('user carol', $output);
    }

    public function test_a_filter_without_a_string_result_counts_as_failed(): void {
        /** @phpstan-ignore argument.type (genau dieser Fehlgebrauch wird geprüft) */
        LogFilter::set(static fn (string $text) => null);

        $this->logger()->error('user alice');

        $output = $this->written();
        $this->assertStringNotContainsString('alice', $output);
        $this->assertStringContainsString(LogFilter::WITHHELD, $output);
    }

    public function test_lines_logged_by_the_filter_itself_are_dropped(): void {
        LoggerRegistry::setLogger($this->logger());
        LogFilter::set(static function (string $text): string {
            LogFilterTestClass::logError('inside the filter: ' . $text);
            self::assertSame(LogFilter::WITHHELD, LogFilter::apply($text));

            return str_replace('alice', '***', $text);
        });

        LogFilterTestClass::logError('user alice');

        $output = $this->written();
        $this->assertSame(1, substr_count($output, "\n"));
        $this->assertStringContainsString(': user ***', $output);
        $this->assertFalse(LogFilter::isRunning());
    }

    public function test_the_file_logger_writes_filtered_lines(): void {
        LogFilter::set(self::hideAlice());
        $file = tempnam(sys_get_temp_dir(), 'etk_filter_');
        $this->assertNotFalse($file);

        try {
            (new FileLogger($file))->warning('user alice');
            $this->assertStringContainsString('user ***', (string) file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    public function test_fallback_without_a_logger_is_filtered(): void {
        LogFilter::set(self::hideAlice());

        $output = $this->withErrorLog(static function (): void {
            LogFilterTestClass::logWarning('user alice via {name}', ['name' => 'alice']);
        });

        $this->assertStringContainsString('user *** via ***', $output);
        $this->assertStringNotContainsString('alice', $output);
    }

    public function test_error_handler_without_a_logger_is_filtered_and_listeners_are_not(): void {
        LogFilter::set(self::hideAlice());
        $handler = ErrorHandler::createUnregistered();
        $seen = '';
        $handler->addListener(LogLevel::CRITICAL, static function (string $message) use (&$seen): void {
            $seen = $message;
        });

        $output = $this->withErrorLog(static function () use ($handler): void {
            $handler->handleException(new RuntimeException('user alice'));
        });

        $this->assertStringContainsString('user ***', $output);
        $this->assertStringNotContainsString('alice', $output);
        $this->assertStringContainsString('user alice', $seen);
    }

    /** Im Terminal ohne Logger und beim Abbruch durch eine Ausnahme: beides landet auf STDERR. */
    public function test_stderr_output_of_a_process_is_filtered(): void {
        // Als Skriptdatei: `php -r` ruft den Exception-Handler nicht auf, über STDIN fehlt vor PHP 8.3 STDERR
        $script = tempnam(sys_get_temp_dir(), 'etk_filter_');
        $this->assertNotFalse($script);
        file_put_contents($script, '<?php require $argv[1];'
            . 'final class Probe { use ERRORToolkit\Traits\ErrorLog; }'
            . 'ERRORToolkit\LogFilter::set(static fn (string $t): string => str_replace("alice", "***", $t));'
            . 'Probe::logError("fallback alice");'
            . 'ERRORToolkit\ErrorHandler::register(new Psr\Log\NullLogger);'
            . 'throw new RuntimeException("crash alice");');

        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'error_log=', '-d', 'display_errors=0', $script, dirname(__DIR__) . '/vendor/autoload.php'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $this->assertNotFalse($process);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            $this->assertSame(255, proc_close($process), $stdout . $stderr);
        } finally {
            @unlink($script);
        }

        $this->assertStringContainsString('fallback ***', $stderr);
        $this->assertStringContainsString('crash ***', $stderr);
        $this->assertStringNotContainsString('alice', $stdout . $stderr);
    }

    /** Führt $run mit einer eigenen error_log-Datei aus und liefert deren Inhalt. */
    private function withErrorLog(Closure $run): string {
        $file = tempnam(sys_get_temp_dir(), 'etk_filter_');
        $this->assertNotFalse($file);
        ini_set('error_log', $file);

        try {
            $run();

            return (string) file_get_contents($file);
        } finally {
            ini_restore('error_log');
            @unlink($file);
        }
    }
}
