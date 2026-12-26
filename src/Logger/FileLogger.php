<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : FileLogger.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ERRORToolkit\Logger;

use ERRORToolkit\Contracts\Abstracts\LoggerAbstract;
use ERRORToolkit\Exceptions\FileSystem\FileNotWrittenException;
use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\Helper\OsHelper;
use InvalidArgumentException;
use Psr\Log\LogLevel;

class FileLogger extends LoggerAbstract {
    /** Rechte der Logdatei im Rückfall: nur der eigene Nutzer. */
    private const FALLBACK_PERMISSIONS = 0600;

    private const FALLBACK_PREFIX = 'php-error-toolkit-';

    private const BOM = "\xEF\xBB\xBF";

    /** Einmaliger Rückfallname dieses Prozesses (nur wenn der eigene Ordner nicht nutzbar ist). */
    private static ?string $uniqueFallbackFile = null;

    private static bool $fallbackReported = false;

    protected string $logFile;
    protected bool $isLoggingError = false;
    protected int $maxFileSize; // in Bytes
    protected bool $rotateLogs; // ob ein Archiv erstellt werden soll
    protected int $filePermissions; // Berechtigungen für neue Logdateien
    protected bool $writeBom; // ob UTF-8 BOM geschrieben werden soll
    protected ?int $maxArchiveFiles; // Obergrenze aufbewahrter Archive (null = unbegrenzt)
    private bool $rotationErrorReported = false;

    public function __construct(?string $logFile = null, string $logLevel = LogLevel::DEBUG, bool $failSafe = true, int $maxFileSize = 5242880, bool $rotateLogs = true, bool $enableDeduplication = true, int $filePermissions = 0660, bool $writeBom = true, ?int $maxArchiveFiles = 10) {
        parent::__construct($logLevel, $enableDeduplication);

        // Rückfall-Logdatei, falls keine angegeben oder ihr Verzeichnis nicht beschreibbar ist
        if (is_null($logFile) || ($failSafe && (!is_dir(dirname($logFile)) || !is_writable(dirname($logFile))))) {
            $requested = $logFile;
            $logFile = self::fallbackLogFile();
            $filePermissions = self::FALLBACK_PERMISSIONS;
            self::reportFallback($requested, $logFile);
        }

        $this->logFile = $logFile;
        $this->setMaxFileSize($maxFileSize);
        $this->rotateLogs = $rotateLogs;
        $this->filePermissions = $filePermissions;
        $this->writeBom = $writeBom;
        $this->setMaxArchiveFiles($maxArchiveFiles);

        $logDir = dirname($logFile);

        // Sicherstellen, dass das Verzeichnis existiert
        if (!is_dir($logDir) && !mkdir($logDir, 0775, true) && !is_dir($logDir)) {
            $this->fallbackToConsole("Logverzeichnis konnte nicht erstellt werden: $logDir");
            throw new FileNotWrittenException("Logverzeichnis konnte nicht erstellt werden: $logDir");
        }

        // Sicherstellen, dass die Datei existiert
        if (!file_exists($logFile) && !$this->createLogFile()) {
            $this->handleWriteError("Fehler beim Erstellen der Logdatei");
        }
    }

    /**
     * Rückfall-Logdatei im Temp-Verzeichnis: `php-error-toolkit-<uid>/default.log` in einem
     * Ordner, den nur der eigene Nutzer betreten kann (0700). Ein fester Name direkt im
     * gemeinsamen Temp-Verzeichnis ließe sich von jedem lokalen Nutzer vorab anlegen - als
     * Verweis auf eine fremde Datei oder als eigene Datei zum Mitlesen (CWE-59, CWE-377).
     * Ist der Ordnername fremd belegt, steht ein einmaliger Name ein (exklusiv, 0600).
     */
    private static function fallbackLogFile(): string {
        $directory = self::privateFallbackDirectory();
        if ($directory !== null) {
            return $directory . DIRECTORY_SEPARATOR . 'default.log';
        }

        if (self::$uniqueFallbackFile === null || !is_file(self::$uniqueFallbackFile)) {
            $file = @tempnam(sys_get_temp_dir(), self::FALLBACK_PREFIX);
            if ($file === false) {
                throw new FileNotWrittenException('Rückfall-Logdatei konnte nicht erstellt werden');
            }
            self::$uniqueFallbackFile = $file;
        }

        return self::$uniqueFallbackFile;
    }

    /**
     * Legt den eigenen Rückfall-Ordner an oder prüft den vorhandenen; null, wenn er nicht
     * sicher uns gehört. lstat() liefert Art, Eigentümer und Rechte in einem Zug und folgt
     * keinem Verweis.
     */
    private static function privateFallbackDirectory(): ?string {
        $uid = self::effectiveUserId();
        if ($uid === null) {
            return null;
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::FALLBACK_PREFIX . $uid;
        @mkdir($directory, 0700);
        clearstatcache(true, $directory);

        $stat = @lstat($directory);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== $uid) {
            return null;
        }

        // Windows kennt keine Gruppen-/Weltrechte in diesem Sinn (dort immer 0777)
        if (!OsHelper::isWindows() && ($stat['mode'] & 0077) !== 0) {
            return null;
        }

        return is_writable($directory) ? $directory : null;
    }

    /**
     * Nutzer, dem neu angelegte Dateien dieses Prozesses gehören. Ohne posix-Erweiterung
     * verrät ihn eine Wegwerfdatei; null, wenn auch die nicht anzulegen ist.
     */
    private static function effectiveUserId(): ?int {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $probe = @tmpfile();
        if ($probe === false) {
            return null;
        }
        $stat = fstat($probe);
        fclose($probe);

        return $stat === false ? null : $stat['uid'];
    }

    /**
     * Meldet einmal je Prozess im PHP-Fehlerprotokoll, dass nicht in die gewünschte Datei
     * protokolliert wird. Auf der Kommandozeile nur, wenn error_log auf eine Datei zeigt:
     * Eine Zeile auf STDERR würde sonst die Ausgabe jedes Skripts stören.
     */
    private static function reportFallback(?string $requested, string $logFile): void {
        if ($requested === null || self::$fallbackReported) {
            return;
        }
        if (PHP_SAPI === 'cli' && (string) ini_get('error_log') === '') {
            return;
        }

        self::$fallbackReported = true;
        error_log("php-error-toolkit: Logverzeichnis von '$requested' fehlt oder ist nicht beschreibbar, Protokoll geht nach '$logFile'");
    }

    /**
     * Legt die Logdatei mit den konfigurierten Rechten an, ohne sie zu kürzen: Hat ein
     * anderer Prozess sie inzwischen angelegt und beschrieben, bleiben seine Zeilen stehen
     * (das BOM kommt nur in eine leere Datei).
     */
    private function createLogFile(): bool {
        $handle = $this->openLogFile('c');
        if ($handle === false) {
            return false;
        }

        @flock($handle, LOCK_EX);
        $stat = fstat($handle);
        if ($this->writeBom && $stat !== false && $stat['size'] === 0) {
            @fwrite($handle, self::BOM);
        }
        fclose($handle);
        @chmod($this->logFile, $this->filePermissions);

        return true;
    }

    /**
     * Öffnet die Logdatei. Entsteht sie dabei - ein anderer Prozess kann sie jederzeit
     * wegrotieren -, dann gleich mit den eingestellten Rechten statt mit denen der umask.
     * Unter ZTS bleibt es bei der umask: Sie gilt für alle Threads des Prozesses.
     *
     * @return resource|false
     */
    private function openLogFile(string $mode) {
        if (PHP_ZTS) {
            return @fopen($this->logFile, $mode);
        }

        $umask = umask(~$this->filePermissions & 0777);
        try {
            return @fopen($this->logFile, $mode);
        } finally {
            umask($umask);
        }
    }

    /** Hängt unter exklusivem Lock an (prozesssicher); false auch, wenn nicht alles Platz fand. */
    private function appendToLogFile(string $text): bool {
        $handle = $this->openLogFile('a');
        if ($handle === false) {
            return false;
        }

        try {
            return @flock($handle, LOCK_EX) && @fwrite($handle, $text) === strlen($text);
        } finally {
            fclose($handle);
        }
    }

    protected function writeLog(string $logEntry, string $level): void {
        $logEntry .= PHP_EOL;

        // Log-Eintrag in UTF-8 umwandeln (nur wenn nötig)
        if (!mb_check_encoding($logEntry, 'UTF-8')) {
            // Aus einzelnen Bytes 80-9F werden dabei erst Steuerzeichen
            $logEntry = self::removeUnicodeControls(mb_convert_encoding($logEntry, 'UTF-8', 'ISO-8859-1'));
        }

        // Prüfen auf maximale Dateigröße (mit clearstatcache für aktuelle Werte)
        clearstatcache(true, $this->logFile);
        $size = @filesize($this->logFile);
        if ($size === false) {
            // Von einem anderen Prozess oder logrotate weggenommen: mit BOM und unseren
            // Rechten neu anlegen
            $this->createLogFile();
        } elseif ($size >= $this->maxFileSize) {
            $this->rotateLogFile();
        }

        if (!$this->appendToLogFile($logEntry)) {
            $this->handleWriteError("Fehler beim Schreiben in die Logdatei");
        }
    }

    public function getMaxFileSize(): int {
        return $this->maxFileSize;
    }

    /**
     * Größe in Bytes, ab der rotiert wird. 0 oder weniger hieße: bei jedem Eintrag.
     */
    public function setMaxFileSize(int $bytes): void {
        if ($bytes < 1) {
            throw new InvalidArgumentException('maxFileSize muss mindestens 1 sein.');
        }
        $this->maxFileSize = $bytes;
    }

    public function getFilePermissions(): int {
        return $this->filePermissions;
    }

    public function setFilePermissions(int $permissions): void {
        $this->filePermissions = $permissions;
    }

    private function rotateLogFile(): void {
        // Lock-Datei verwenden um Race Conditions bei paralleler Rotation zu verhindern
        $lockFile = $this->logFile . '.lock';
        $lockHandle = @fopen($lockFile, 'c');

        if ($lockHandle === false) {
            // Fallback: Rotation ohne Lock versuchen
            $this->doRotate();
            return;
        }

        try {
            // Nicht-blockierendes Lock: Wenn ein anderer Prozess bereits rotiert, überspringen
            if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
                // Ein anderer Prozess rotiert gerade - einfach weitermachen
                return;
            }

            // Erneut prüfen nach Lock-Erwerb (Double-Check-Pattern)
            clearstatcache(true, $this->logFile);
            if (!file_exists($this->logFile) || filesize($this->logFile) < $this->maxFileSize) {
                // Ein anderer Prozess hat bereits rotiert
                return;
            }

            $this->doRotate();
        } finally {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }

    private function doRotate(): void {
        if ($this->rotateLogs) {
            $archiveFile = $this->uniqueArchiveName();
            if (!@rename($this->logFile, $archiveFile)) {
                // Datei wurde möglicherweise bereits durch einen anderen Prozess rotiert
                if (file_exists($this->logFile)) {
                    $this->reportRotationError("Fehler beim Rotieren der Logdatei");
                }
                return;
            }

            $this->purgeOldArchives();
        } else {
            if (@file_put_contents($this->logFile, $this->writeBom ? self::BOM : '') === false) {
                $this->reportRotationError("Fehler beim Leeren der Logdatei");
            }
        }

        // Neue Logdatei mit korrekten Berechtigungen erstellen
        if (!file_exists($this->logFile)) {
            $this->createLogFile();
        }
    }

    /**
     * Misslungene Rotation: einmal melden und in die bestehende Datei weiterschreiben. Eine
     * zu große Logdatei ist kein Grund, den Aufrufer jedes log()-Aufrufs scheitern zu lassen.
     */
    private function reportRotationError(string $errorMessage): void {
        if ($this->rotationErrorReported) {
            return;
        }

        $this->rotationErrorReported = true;
        $this->fallbackToConsole($errorMessage . ': ' . (error_get_last()['message'] ?? 'Unbekannter Fehler'));
    }

    /**
     * Erzeugt einen eindeutigen Archivnamen. Der Zeitstempel ist nur sekundengenau;
     * bei mehreren Rotationen innerhalb derselben Sekunde (kleine maxFileSize oder
     * hohes Log-Volumen) würde ein reiner Zeitstempel-Name das vorherige Archiv
     * überschreiben und dessen Inhalt verlieren. Ein Zähler-Suffix macht den Namen
     * eindeutig. Läuft innerhalb des Rotations-Locks, daher kollisionsfrei.
     *
     * Gezählt wird ab dem höchsten vorhandenen Zähler: Ein gerade gelöschter, wieder
     * vergebener Name sortierte das neueste Archiv vor die älteren.
     */
    private function uniqueArchiveName(): string {
        $stamp = date('Ymd_His');
        $counter = 0;
        foreach ($this->archives() as $archive) {
            if ($archive['stamp'] === $stamp) {
                $counter = $archive['counter'] + 1;
            }
        }

        $base = $this->logFile . '.' . $stamp;
        do {
            $candidate = $counter === 0 ? $base : $base . '_' . $counter;
            $counter++;
        } while (file_exists($candidate));

        return $candidate;
    }

    /**
     * Vorhandene Archive dieser Logdatei, älteste zuerst.
     *
     * @return list<array{file: string, stamp: string, counter: int}>
     */
    private function archives(): array {
        $directory = dirname($this->logFile);
        $pattern = '/^' . preg_quote(basename($this->logFile), '/') . '\.(\d{8}_\d{6})(?:_(\d+))?$/D';

        // Kein glob(): Klammern im Pfad wären dort ein Muster
        $archives = [];
        foreach (@scandir($directory) ?: [] as $name) {
            if (preg_match($pattern, $name, $match) === 1) {
                $archives[] = ['file' => $directory . DIRECTORY_SEPARATOR . $name, 'stamp' => $match[1], 'counter' => (int) ($match[2] ?? 0)];
            }
        }
        usort($archives, static fn (array $a, array $b): int => [$a['stamp'], $a['counter']] <=> [$b['stamp'], $b['counter']]);

        return $archives;
    }

    public function getMaxArchiveFiles(): ?int {
        return $this->maxArchiveFiles;
    }

    /**
     * Obergrenze der aufbewahrten Rotations-Archive (null = unbegrenzt).
     */
    public function setMaxArchiveFiles(?int $maxArchiveFiles): void {
        if ($maxArchiveFiles !== null && $maxArchiveFiles < 1) {
            throw new InvalidArgumentException('maxArchiveFiles muss mindestens 1 sein (oder null für unbegrenzt).');
        }
        $this->maxArchiveFiles = $maxArchiveFiles;
    }

    /**
     * Entfernt die ältesten Rotations-Archive über dem konfigurierten Limit,
     * damit die Rotation den Datenträger nicht unbegrenzt füllt.
     */
    private function purgeOldArchives(): void {
        if ($this->maxArchiveFiles === null) {
            return;
        }

        $archives = $this->archives();
        foreach (array_slice($archives, 0, max(0, count($archives) - $this->maxArchiveFiles)) as $oldArchive) {
            @unlink($oldArchive['file']);
        }
    }

    private function handleWriteError(string $errorMessage): void {
        $error = error_get_last();
        $message = $error['message'] ?? 'Unbekannter Fehler';
        $finalMessage = "$errorMessage: $message";

        if (!$this->isLoggingError) {
            $this->isLoggingError = true;
            $this->fallbackToConsole($finalMessage);
            $this->isLoggingError = false;
        }

        throw new FileNotWrittenException($finalMessage);
    }

    private function fallbackToConsole(string $message): void {
        $consoleLogger = ConsoleLoggerFactory::getLogger();
        $consoleLogger->error($message);
    }

    public function getLogFile(): string {
        return $this->logFile;
    }
}
