<?php
/*
 * Created on   : Tue Dec 17 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileLoggerTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ERRORToolkit\Exceptions\FileSystem\FileNotWrittenException;
use ERRORToolkit\Logger\FileLogger;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

class FileLoggerTest extends TestCase {
    private string $testLogFile;

    protected function setUp(): void {
        // Erzeuge eine temporäre Logdatei für Testzwecke
        $this->testLogFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_' . uniqid() . '.log';
    }

    protected function tearDown(): void {
        // Entfernt die Testdatei nach dem Test, sofern vorhanden
        if (file_exists($this->testLogFile)) {
            @chmod($this->testLogFile, 0666);
            if (!@unlink($this->testLogFile)) {
                $this->fail("Die Testdatei konnte nicht gelöscht werden, obwohl die Rechte zurückgesetzt wurden.");
            }
        }
    }

    public function test_logs_at_or_above_threshold(): void {
        $logger = new FileLogger($this->testLogFile, LogLevel::WARNING, true, 5000000, true, enableDeduplication: false);

        $logger->log(LogLevel::INFO, "This is an info message");

        $logger->log(LogLevel::WARNING, "This is a warning message");

        $logger->log(LogLevel::ERROR, "This is an error message");

        $logContent = (string) file_get_contents($this->testLogFile);

        $this->assertStringNotContainsString("This is an info message", $logContent, "INFO sollte nicht geloggt werden, da unterhalb WARNING.");
        $this->assertStringContainsString("This is a warning message", $logContent, "WARNING sollte geloggt werden.");
        $this->assertStringContainsString("This is an error message", $logContent, "ERROR sollte geloggt werden.");
    }

    public function test_uses_default_log_file_if_none_provided(): void {
        $logger = new FileLogger(null, LogLevel::DEBUG, true, 5000000, true, enableDeduplication: false);
        $logger->log(LogLevel::DEBUG, "Message in default file");

        $defaultLog = $logger->getLogFile();

        $this->assertStringStartsWith(sys_get_temp_dir() . DIRECTORY_SEPARATOR, $defaultLog);
        $this->assertNotSame(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'default.log', $defaultLog, "Fester Name im gemeinsamen Temp-Verzeichnis (FileLoggerFallbackTest).");
        $this->assertFileExists($defaultLog, "Default-Logdatei sollte erstellt werden.");
        $this->assertStringContainsString("Message in default file", (string) file_get_contents($defaultLog));

        unlink($defaultLog);
    }

    public function test_file_creation_failure_throws_exception(): void {
        $nonWritableDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'no_write_' . uniqid();
        if (!mkdir($nonWritableDir) && !is_dir($nonWritableDir)) {
            $this->markTestSkipped("Konnte kein temporäres Verzeichnis erstellen, Test wird übersprungen.");
        }

        if (!chmod($nonWritableDir, 0500)) {
            rmdir($nonWritableDir);
            $this->markTestSkipped("Konnte die Zugriffsrechte für das Verzeichnis nicht ändern, Test wird übersprungen.");
        }

        // Zusätzlicher Test: Überprüfen, ob eine Datei erstellt werden kann
        $testFile = $nonWritableDir . DIRECTORY_SEPARATOR . 'test.log';
        $testWriteResult = @file_put_contents($testFile, 'test');
        if ($testWriteResult !== false || file_exists($testFile)) {
            chmod($nonWritableDir, 0700);
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            rmdir($nonWritableDir);
            $this->markTestSkipped("Das Verzeichnis konnte nicht als nicht beschreibbar getestet werden.");
        }
        $nonWritableLogFile = $nonWritableDir . DIRECTORY_SEPARATOR . 'no_permission.log';

        $this->expectException(FileNotWrittenException::class);
        $this->expectExceptionMessageMatches("/Fehler beim Erstellen der Logdatei/");

        try {
            new FileLogger($nonWritableLogFile, LogLevel::DEBUG, false, 5000000, true, enableDeduplication: false);
        } finally {
            chmod($nonWritableDir, 0700);
            if (file_exists($nonWritableLogFile)) {
                unlink($nonWritableLogFile);
            }
            rmdir($nonWritableDir);
        }
    }

    public function test_write_failure_throws_exception(): void {
        // Legt eine Logdatei an und entzieht die Schreibrechte, um den Schreibfehler zu simulieren.
        file_put_contents($this->testLogFile, "");
        chmod($this->testLogFile, 0400); // Nur Lese-Rechte

        $logger = new FileLogger($this->testLogFile, LogLevel::DEBUG, true, 5000000, true, enableDeduplication: false);

        $this->expectException(FileNotWrittenException::class);
        $this->expectExceptionMessageMatches("/Fehler beim Schreiben in die Logdatei/");

        // Versucht in eine Datei zu schreiben, für die keine Schreibrechte bestehen
        $logger->log(LogLevel::ERROR, "Should fail");
    }

    /**
     * Regression: Mehrere Rotationen innerhalb derselben Sekunde dürfen sich nicht
     * gegenseitig überschreiben (der Archivname war zuvor nur sekundengenau).
     */
    public function test_rapid_rotation_does_not_lose_archives(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rot_' . uniqid();
        mkdir($dir);
        $logFile = $dir . DIRECTORY_SEPARATOR . 'app.log';

        try {
            // Kleine maxFileSize erzwingt viele Rotationen in derselben Sekunde;
            // maxArchiveFiles=null hält alle Archive (isoliert den Kollisions-Effekt).
            $logger = new FileLogger($logFile, LogLevel::DEBUG, true, 200, true, false, 0660, true, null);

            $expected = 40;
            for ($i = 0; $i < $expected; $i++) {
                $logger->info("Zeile Nummer {$i} mit ausreichend Fülltext für schnelle Rotation");
            }
            $logger->flushDuplicates();

            $archives = array_filter(
                glob($logFile . '.*') ?: [],
                fn (string $f): bool => preg_match('/\.\d{8}_\d{6}(?:_\d+)?$/', $f) === 1
            );

            $total = substr_count((string) file_get_contents($logFile), 'Zeile Nummer');
            foreach ($archives as $archive) {
                $total += substr_count((string) file_get_contents($archive), 'Zeile Nummer');
            }

            $this->assertSame($expected, $total, 'Rotation darf keine Log-Zeilen durch Archiv-Namenskollision verlieren.');
            $this->assertGreaterThan(1, count($archives), 'Es sollten mehrere eindeutige Archive entstanden sein.');
        } finally {
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($dir);
        }
    }

    /**
     * Der Archiv-Cap (maxArchiveFiles) muss auch für Namen mit Zähler-Suffix greifen.
     */
    public function test_rotation_respects_archive_cap_with_suffixed_names(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rotcap_' . uniqid();
        mkdir($dir);
        $logFile = $dir . DIRECTORY_SEPARATOR . 'app.log';

        try {
            $logger = new FileLogger($logFile, LogLevel::DEBUG, true, 200, true, false, 0660, true, 3);

            for ($i = 0; $i < 60; $i++) {
                $logger->info("Fülltext Zeile {$i} xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx");
            }
            $logger->flushDuplicates();

            $archives = array_filter(
                glob($logFile . '.*') ?: [],
                fn (string $f): bool => preg_match('/\.\d{8}_\d{6}(?:_\d+)?$/', $f) === 1
            );

            $this->assertLessThanOrEqual(3, count($archives), 'maxArchiveFiles muss auch Suffix-Archive begrenzen.');
        } finally {
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($dir);
        }
    }

    /**
     * Bei mehreren Rotationen je Sekunde bleiben die neuesten Archive: Ein gelöschter Name
     * wird nicht wieder vergeben, und der Zähler zählt als Zahl (_10 nach _9).
     */
    public function test_archive_cap_keeps_the_newest_archives_of_the_same_second(): void {
        // Klammern im Pfad sind für glob() ein Muster
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rotnew[1]_' . uniqid();
        mkdir($dir);
        $logFile = $dir . DIRECTORY_SEPARATOR . 'app.log';
        $foreign = $logFile . '.error.20250101_000001';
        file_put_contents($foreign, 'Archiv eines anderen Protokolls');

        try {
            $logger = new FileLogger($logFile, LogLevel::DEBUG, maxFileSize: 1, enableDeduplication: false, writeBom: false, maxArchiveFiles: 3);
            for ($i = 1; $i <= 14; $i++) {
                $logger->info("Eintrag {$i}.");
            }

            $kept = [];
            foreach (scandir($dir) ?: [] as $name) {
                if (preg_match('/Eintrag (\d+)\./', (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . $name), $match) === 1) {
                    $kept[] = (int) $match[1];
                }
            }
            sort($kept);

            $this->assertSame([11, 12, 13, 14], $kept);
            $this->assertFileExists($foreign);
        } finally {
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
                unlink($dir . DIRECTORY_SEPARATOR . $name);
            }
            rmdir($dir);
        }
    }

    /** Ohne Größe über 0 würde bei jedem Eintrag rotiert. */
    public function test_max_file_size_below_one_is_rejected(): void {
        $logger = new FileLogger($this->testLogFile, maxFileSize: 1);
        try {
            $logger->setMaxFileSize(0);
            $this->fail('setMaxFileSize(0) muss abgelehnt werden');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, $logger->getMaxFileSize());
        }

        $this->expectException(InvalidArgumentException::class);
        new FileLogger($this->testLogFile, maxFileSize: -1);
    }

    /** Aus ISO-8859-1 umgewandelte Bytes 80-9F sind Steuerzeichen und kommen nicht in die Datei. */
    public function test_control_characters_do_not_appear_by_charset_conversion(): void {
        $logger = new FileLogger($this->testLogFile, enableDeduplication: false);
        $logger->error("latin1 \x9B31m\x85 M\xFCller \xDF\x85");

        $content = (string) file_get_contents($this->testLogFile);
        $this->assertStringContainsString('latin1 31m Müller ß' . PHP_EOL, $content);
    }

    /**
     * Mehrere Prozesse rotieren dieselbe Datei: Das Neuanlegen nach dem Umbenennen darf
     * Zeilen nicht abschneiden, die ein anderer Prozess dort schon angehängt hat.
     */
    public function test_parallel_rotation_does_not_truncate_lines_of_other_processes(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rotpar_' . uniqid();
        mkdir($dir);
        $logFile = $dir . DIRECTORY_SEPARATOR . 'app.log';
        $processes = 6;
        $lines = 1500;
        $code = 'require $argv[1]; umask(0022); $l = new ERRORToolkit\Logger\FileLogger($argv[2], "debug", true, 4000, true, false, 0660, true, null);'
            . ' for ($i = 0; $i < (int) $argv[3]; $i++) { $l->info("Zeile $argv[4]-$i."); }';

        try {
            $running = [];
            for ($p = 0; $p < $processes; $p++) {
                $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__) . '/vendor/autoload.php', $logFile, (string) $lines, (string) $p], [['file', '/dev/null', 'r'], ['file', $dir . '/out', 'a'], ['file', $dir . '/out', 'a']], $pipes);
                $this->assertIsResource($process);
                $running[] = $process;
            }
            foreach ($running as $process) {
                proc_close($process);
            }

            $total = 0;
            $permissions = [];
            foreach (array_diff(glob($logFile . '*') ?: [], [$logFile . '.lock']) as $file) {
                $total += substr_count((string) file_get_contents($file), 'Zeile ');
                $permissions[sprintf('%04o', fileperms($file) & 0777)] = true;
            }

            $this->assertSame($processes * $lines, $total);
            $this->assertSame(['0660'], array_map(strval(...), array_keys($permissions)), 'Auch eine Datei, die beim Schreiben neu entsteht, trägt die eingestellten Rechte');
            $this->assertSame('', file_get_contents($dir . '/out'), 'Keine Warnungen und Fehler aus dem Logger.');
        } finally {
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($dir);
        }
    }

    /**
     * Nimmt logrotate oder ein anderer Prozess die Datei weg, gelten für die neue wieder
     * die eingestellten Rechte und nicht die umask.
     */
    public function test_recreated_log_file_keeps_configured_permissions(): void {
        $logger = new FileLogger($this->testLogFile, LogLevel::DEBUG, enableDeduplication: false, filePermissions: 0640);
        unlink($this->testLogFile);
        $oldMask = umask(0);

        try {
            $logger->info('nach dem Wegnehmen');
        } finally {
            umask($oldMask);
        }

        clearstatcache(true, $this->testLogFile);
        $this->assertSame('0640', sprintf('%04o', fileperms($this->testLogFile) & 0777));
        $this->assertStringStartsWith("\xEF\xBB\xBF", (string) file_get_contents($this->testLogFile));
    }

    /**
     * Lässt sich die volle Datei nicht umbenennen (Verzeichnis gehört einem anderen), wird
     * weiter in sie geschrieben, statt jeden log()-Aufruf scheitern zu lassen.
     */
    public function test_failed_rotation_keeps_writing_to_the_existing_file(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rotro_' . uniqid();
        mkdir($dir);
        $logFile = $dir . DIRECTORY_SEPARATOR . 'app.log';
        file_put_contents($logFile, str_repeat('x', 300) . PHP_EOL);
        chmod($dir, 0500);
        if (is_writable($dir)) {
            chmod($dir, 0700);
            unlink($logFile);
            rmdir($dir);
            $this->markTestSkipped('Das Verzeichnis bleibt beschreibbar (Lauf als root).');
        }

        try {
            $logger = new FileLogger($logFile, LogLevel::DEBUG, false, 200, true, false);
            $logger->info('erste Zeile');
            $logger->info('zweite Zeile');

            $content = (string) file_get_contents($logFile);
            $this->assertStringContainsString('erste Zeile', $content);
            $this->assertStringContainsString('zweite Zeile', $content);
        } finally {
            chmod($dir, 0700);
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            rmdir($dir);
        }
    }
}
