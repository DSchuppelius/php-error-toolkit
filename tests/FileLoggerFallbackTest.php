<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileLoggerFallbackTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ERRORToolkit\Helper\{OsHelper, ProcessHelper};
use PHPUnit\Framework\TestCase;

/**
 * Rückfall-Logdatei des FileLoggers. Läuft in eigenen PHP-Prozessen mit eigenem
 * TMPDIR: sys_get_temp_dir() merkt sich seinen Wert je Prozess, und das echte
 * Temp-Verzeichnis des Rechners bleibt unberührt.
 */
class FileLoggerFallbackTest extends TestCase {
    private string $root;
    private string $temp;

    protected function setUp(): void {
        if (OsHelper::isWindows() || !function_exists('posix_geteuid')) {
            $this->markTestSkipped('Dateirechte und Nutzer-IDs brauchen ein Unix mit posix.');
        }

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ertk_fallback_' . bin2hex(random_bytes(6));
        $this->temp = $this->root . '/tmp';
        mkdir($this->temp, 0700, true);
    }

    protected function tearDown(): void {
        if (isset($this->root)) {
            ProcessHelper::run(['rm', '-rf', $this->root]);
        }
    }

    /**
     * Legt im Unterprozess einen FileLogger an, schreibt eine Zeile und liefert den Pfad.
     *
     * @param list<string> $phpOptions
     */
    private function logInSubprocess(?string $logFile, array $phpOptions = []): string {
        $code = 'umask(0); require $argv[1]; $l = new ERRORToolkit\Logger\FileLogger($argv[2] === "" ? null : $argv[2]);'
            . ' $l->error("Testzeile"); echo $l->getLogFile();';
        $command = ['env', 'TMPDIR=' . $this->temp, PHP_BINARY, ...$phpOptions, '-r', $code, '--', dirname(__DIR__) . '/vendor/autoload.php', (string) $logFile];
        $result = ProcessHelper::run($command);

        $this->assertNotNull($result);
        $this->assertSame(0, $result['exitCode'], $result['output']);

        return $result['output'];
    }

    private function ownDirectory(): string {
        return $this->temp . '/php-error-toolkit-' . posix_geteuid();
    }

    private static function mode(string $path): string {
        clearstatcache(true, $path);

        return sprintf('%04o', fileperms($path) & 0777);
    }

    public function test_fallback_uses_a_directory_only_the_own_user_can_enter(): void {
        $logFile = $this->logInSubprocess(null);

        $this->assertSame($this->ownDirectory() . '/default.log', $logFile);
        $this->assertSame('0700', self::mode($this->ownDirectory()));
        $this->assertSame('0600', self::mode($logFile));
        $this->assertStringContainsString('Testzeile', (string) file_get_contents($logFile));

        // Der nächste Prozess schreibt in dieselbe Datei weiter
        $this->assertSame($logFile, $this->logInSubprocess(null));
        $this->assertSame(2, substr_count((string) file_get_contents($logFile), 'Testzeile'));
    }

    public function test_planted_default_log_link_is_not_followed(): void {
        $victim = $this->root . '/victim.php';
        file_put_contents($victim, 'unberuehrt');
        symlink($victim, $this->temp . '/default.log');

        $this->logInSubprocess($this->root . '/fehlt/app.log');

        $this->assertSame('unberuehrt', file_get_contents($victim));
    }

    public function test_planted_directory_link_is_not_followed(): void {
        $target = $this->root . '/fremd';
        mkdir($target, 0700);
        symlink($target, $this->ownDirectory());

        $logFile = $this->logInSubprocess(null);

        $this->assertSame([], glob($target . '/*'));
        $this->assertStringStartsWith($this->temp . '/php-error-toolkit-', $logFile);
        $this->assertSame('0600', self::mode($logFile));
        $this->assertStringContainsString('Testzeile', (string) file_get_contents($logFile));
    }

    public function test_directory_open_to_others_is_not_used(): void {
        mkdir($this->ownDirectory());
        chmod($this->ownDirectory(), 0777);

        $first = $this->logInSubprocess(null);
        $second = $this->logInSubprocess(null);

        $this->assertSame([], glob($this->ownDirectory() . '/*'));
        $this->assertSame('0600', self::mode($first));
        $this->assertNotSame($first, $second, 'Ohne eigenen Ordner bekommt jeder Prozess einen eigenen Namen.');
    }

    public function test_fallback_without_posix_finds_the_same_directory(): void {
        $logFile = $this->logInSubprocess(null, ['-d', 'disable_functions=posix_geteuid']);

        $this->assertSame($this->ownDirectory() . '/default.log', $logFile);
    }

    public function test_unusable_log_directory_is_reported_in_the_php_error_log(): void {
        $errorLog = $this->root . '/php_errors.log';
        $wanted = $this->root . '/fehlt/app.log';

        $logFile = $this->logInSubprocess($wanted, ['-d', 'error_log=' . $errorLog]);

        $report = (string) file_get_contents($errorLog);
        $this->assertStringContainsString($wanted, $report);
        $this->assertStringContainsString($logFile, $report);
        $this->assertStringNotContainsString('Testzeile', $report);
    }
}
