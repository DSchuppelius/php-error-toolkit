<?php
/*
 * Created on   : Fri Oct 25 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ErrorLog.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ERRORToolkit\Traits;

use BadMethodCallException;
use Closure;
use ERRORToolkit\Contracts\Abstracts\LoggerAbstract;
use ERRORToolkit\Helper\ExceptionTrace;
use ERRORToolkit\{LogFilter, LoggerRegistry};
use Psr\Log\{InvalidArgumentException, LogLevel, LoggerInterface};
use Throwable;

/**
 * ErrorLog Trait - Provides convenient logging methods via magic methods.
 *
 * Logging methods (return void):
 * @method void logDebug(string $message, array<string, mixed> $context = [])
 * @method void logInfo(string $message, array<string, mixed> $context = [])
 * @method void logNotice(string $message, array<string, mixed> $context = [])
 * @method void logWarning(string $message, array<string, mixed> $context = [])
 * @method void logError(string $message, array<string, mixed> $context = [])
 * @method void logCritical(string $message, array<string, mixed> $context = [])
 * @method void logAlert(string $message, array<string, mixed> $context = [])
 * @method void logEmergency(string $message, array<string, mixed> $context = [])
 * @method void logDebugHex(string $message, array<string, mixed> $context = [])
 * @method void logInfoHex(string $message, array<string, mixed> $context = [])
 * @method void logNoticeHex(string $message, array<string, mixed> $context = [])
 * @method void logWarningHex(string $message, array<string, mixed> $context = [])
 * @method void logErrorHex(string $message, array<string, mixed> $context = [])
 * @method void logCriticalHex(string $message, array<string, mixed> $context = [])
 * @method void logAlertHex(string $message, array<string, mixed> $context = [])
 * @method void logEmergencyHex(string $message, array<string, mixed> $context = [])
 *
 * Static logging methods (return void):
 * @method static void logDebug(string $message, array<string, mixed> $context = [])
 * @method static void logInfo(string $message, array<string, mixed> $context = [])
 * @method static void logNotice(string $message, array<string, mixed> $context = [])
 * @method static void logWarning(string $message, array<string, mixed> $context = [])
 * @method static void logError(string $message, array<string, mixed> $context = [])
 * @method static void logCritical(string $message, array<string, mixed> $context = [])
 * @method static void logAlert(string $message, array<string, mixed> $context = [])
 * @method static void logEmergency(string $message, array<string, mixed> $context = [])
 * @method static void logDebugHex(string $message, array<string, mixed> $context = [])
 * @method static void logInfoHex(string $message, array<string, mixed> $context = [])
 * @method static void logNoticeHex(string $message, array<string, mixed> $context = [])
 * @method static void logWarningHex(string $message, array<string, mixed> $context = [])
 * @method static void logErrorHex(string $message, array<string, mixed> $context = [])
 * @method static void logCriticalHex(string $message, array<string, mixed> $context = [])
 * @method static void logAlertHex(string $message, array<string, mixed> $context = [])
 * @method static void logEmergencyHex(string $message, array<string, mixed> $context = [])
 *
 * Log and throw methods (log message and throw exception, never returns):
 * @method static never logErrorAndThrow(string $exceptionClass, string $message, array<string, mixed> $context = [], ?Throwable $previous = null, int $code = 0)
 * @method static never logCriticalAndThrow(string $exceptionClass, string $message, array<string, mixed> $context = [], ?Throwable $previous = null, int $code = 0)
 * @method static never logAlertAndThrow(string $exceptionClass, string $message, array<string, mixed> $context = [], ?Throwable $previous = null, int $code = 0)
 * @method static never logEmergencyAndThrow(string $exceptionClass, string $message, array<string, mixed> $context = [], ?Throwable $previous = null, int $code = 0)
 *
 * Conditional logging methods (log if condition is true):
 * @method void logDebugIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logInfoIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logNoticeIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logWarningIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logErrorIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logCriticalIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logAlertIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logEmergencyIf(bool $condition, string $message, array<string, mixed> $context = [])
 *
 * Static conditional logging methods (log if condition is true):
 * @method static void logDebugIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logInfoIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logNoticeIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logWarningIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logErrorIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logCriticalIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logAlertIf(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logEmergencyIf(bool $condition, string $message, array<string, mixed> $context = [])
 *
 * Conditional logging methods (log if condition is false):
 * @method void logDebugUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logInfoUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logNoticeUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logWarningUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logErrorUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logCriticalUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logAlertUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method void logEmergencyUnless(bool $condition, string $message, array<string, mixed> $context = [])
 *
 * Static conditional logging methods (log if condition is false):
 * @method static void logDebugUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logInfoUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logNoticeUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logWarningUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logErrorUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logCriticalUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logAlertUnless(bool $condition, string $message, array<string, mixed> $context = [])
 * @method static void logEmergencyUnless(bool $condition, string $message, array<string, mixed> $context = [])
 *
 * Log and return methods (log message and return value):
 * @method mixed logDebugAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logInfoAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logNoticeAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logWarningAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logErrorAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logCriticalAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logAlertAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method mixed logEmergencyAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 *
 * Static log and return methods:
 * @method static mixed logDebugAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logInfoAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logNoticeAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logWarningAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logErrorAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logCriticalAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logAlertAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 * @method static mixed logEmergencyAndReturn(mixed $value, string $message, array<string, mixed> $context = [])
 *
 * Log with timer methods (execute callback and log duration):
 * @method mixed logDebugWithTimer(Closure $callback, string $description)
 * @method mixed logInfoWithTimer(Closure $callback, string $description)
 * @method mixed logNoticeWithTimer(Closure $callback, string $description)
 * @method mixed logWarningWithTimer(Closure $callback, string $description)
 * @method mixed logErrorWithTimer(Closure $callback, string $description)
 * @method mixed logCriticalWithTimer(Closure $callback, string $description)
 * @method mixed logAlertWithTimer(Closure $callback, string $description)
 * @method mixed logEmergencyWithTimer(Closure $callback, string $description)
 *
 * Static log with timer methods:
 * @method static mixed logDebugWithTimer(Closure $callback, string $description)
 * @method static mixed logInfoWithTimer(Closure $callback, string $description)
 * @method static mixed logNoticeWithTimer(Closure $callback, string $description)
 * @method static mixed logWarningWithTimer(Closure $callback, string $description)
 * @method static mixed logErrorWithTimer(Closure $callback, string $description)
 * @method static mixed logCriticalWithTimer(Closure $callback, string $description)
 * @method static mixed logAlertWithTimer(Closure $callback, string $description)
 * @method static mixed logEmergencyWithTimer(Closure $callback, string $description)
 */
trait ErrorLog {
    protected static ?LoggerInterface $logger = null;

    /** Ob diese Klasse einen gescheiterten Logger schon gemeldet hat (einmal je Prozess). */
    private static bool $loggerFailureReported = false;

    /**
     * PSR-LogLevel für magische Methoden
     *
     * @var array<string, string>
     */
    private static array $logLevelMap = [
        'Debug' => LogLevel::DEBUG,
        'Info' => LogLevel::INFO,
        'Notice' => LogLevel::NOTICE,
        'Warning' => LogLevel::WARNING,
        'Error' => LogLevel::ERROR,
        'Critical' => LogLevel::CRITICAL,
        'Alert' => LogLevel::ALERT,
        'Emergency' => LogLevel::EMERGENCY,
    ];

    /**
     * Übernimmt den Logger, den ein Objekt im Konstruktor bekommt. Er gilt für dessen Klasse,
     * für andere nur, solange nichts eingerichtet ist: Sonst lenkte ein einzelner Client die
     * Protokolle aller Klassen um und verdrängte den Resolver des Frameworks. Prozessweit
     * setzt ihn setLogger().
     */
    private function initializeLogger(?LoggerInterface $logger): void {
        if (!is_null($logger)) {
            LoggerRegistry::offerLogger($logger);
            self::holdClassLogger($logger);
        }
    }

    /** Merkt den Logger dieser Klasse; LoggerRegistry::resetLogger() nimmt ihn mit zurück. */
    private static function holdClassLogger(LoggerInterface $logger): void {
        if (self::$logger === $logger) {
            return; // Entities geben denselben Logger je Objekt weiter
        }

        self::$logger = $logger;
        LoggerRegistry::registerClassLogger(self::class, static function (): void {
            self::$logger = null;
        });
    }

    /**
     * Ermittelt den Projektnamen anhand des Namespaces der aufrufenden Klasse.
     */
    private static function detectProjectName(): string {
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        foreach ($backtrace as $trace) {
            if (isset($trace['class']) && !str_starts_with($trace['class'], 'ERRORToolkit')) {
                $namespaceParts = explode('\\', $trace['class']);
                return $namespaceParts[0]; // Erster Teil des Namespaces als Projektnamen
            }
        }

        return 'UnknownProject'; // Fallback, falls nichts gefunden wird
    }

    /**
     * Gibt den aktuell gesetzten Logger zurück (oder null)
     */
    public static function getLogger(): ?LoggerInterface {
        return self::$logger ?? LoggerRegistry::getLogger();
    }

    /**
     * Prüft, ob ein Logger gesetzt ist
     */
    public static function hasLogger(): bool {
        return self::$logger !== null || LoggerRegistry::hasLogger();
    }

    /**
     * Setzt einen PSR-3 kompatiblen Logger (global für statische Nutzung). Ohne Argument
     * gibt die Klasse ihren Logger auf und folgt wieder der Registry.
     */
    public static function setLogger(?LoggerInterface $logger = null): void {
        if (is_null($logger)) {
            self::$logger = null;
        } else {
            self::holdClassLogger($logger);
            LoggerRegistry::setLogger($logger);
        }
    }

    /**
     * Allgemeine Logging-Funktion für Instanz- und statische Nutzung
     *
     * Der Registry-Logger wird bewusst NICHT in self::$logger persistiert:
     * die Registry cached selbst, und ein hier eingefrorener Logger würde
     * einen späteren Registry-Wechsel (z. B. neue Framework-App-Instanz im
     * selben Prozess: PHPUnit, Octane, Queue-Worker) überleben und gegen den
     * toten Container loggen. Nur ein explizit via setLogger() oder im
     * Konstruktor gesetzter Logger bleibt in self::$logger bestehen.
     *
     * @param array<string, mixed> $context
     */
    private static function logInternal(string $level, string $message, array $context = []): void {
        $logger = self::$logger ?? LoggerRegistry::getLogger();

        // Die eigenen Logger maskieren und setzen ein; vorab eingesetzt, geschähe es zweimal
        $text = $message;
        if (!$logger instanceof LoggerAbstract && $context !== [] && str_contains($message, '{')) {
            // Erst maskieren, dann einsetzen: In der fertigen Nachricht findet kein Logger mehr
            // heraus, welcher Teil unter einem geheimen Schlüssel stand
            $redacted = LoggerAbstract::redactContext($context);
            $text = LoggerAbstract::escapePlaceholders(LoggerAbstract::interpolate($message, $redacted), $redacted);
        }

        if ($logger !== null) {
            try {
                $logger->log($level, ...LoggerAbstract::sanitizeFor($logger, $text, $context));

                return;
            } catch (InvalidArgumentException $e) {
                throw $e; // unbekannte Stufe: ein Fehler des Aufrufers, kein Ausfall des Loggers
            } catch (Throwable $e) {
                // Ein Logger, der selbst scheitert (Datenträger voll), darf weder die Arbeit
                // des Aufrufers abbrechen noch die Exception ersetzen, die er werfen will
                if (!self::$loggerFailureReported) {
                    self::$loggerFailureReported = true;
                    self::logFallback(LogLevel::ERROR, sprintf('Logger gescheitert: %s: %s', get_class($e), $e->getMessage()));
                }
            }
        }

        self::logFallback($level, LoggerAbstract::interpolate($message, LoggerAbstract::redactContext($context)));
    }

    /**
     * Fallback-Logging, wenn kein Logger registriert ist.
     *
     * Nur NOTICE und schwerer: Debug-/Info-Diagnostik ergibt ohne konfigurierten
     * Logger keinen Sinn — sie flutete jeden nackten CLI-Aufruf (php -r,
     * Composer-Skripte) mit seitenweisem ClassLoader-/ConfigLoader-Echo auf
     * STDERR und verdeckte echte Meldungen. Wer die Diagnostik will,
     * registriert einen Logger mit DEBUG-Level (LoggerRegistry::setLogger()).
     *
     * Enthält wie die echten Logger den Caller, damit die Quelle des Eintrags
     * sichtbar bleibt. Im CLI wird direkt eine atomare Zeile nach STDERR
     * geschrieben; syslog nur noch ohne LOG_PERROR, denn dessen ungepuffertes
     * stderr-Echo verschränkt sich mit stdout (z. B. PHPUnit in CI) und
     * zerschreibt Log-Zeilen.
     *
     * Ein gesetzter {@see LogFilter} gilt auch hier; Zeilen, die er selbst auslöst,
     * fallen wie bei den Loggern weg.
     */
    private static function logFallback(string $level, string $message): void {
        if (self::getSyslogLevel($level) > LOG_NOTICE) {
            return; // Info/Debug ohne registrierten Logger unterdrücken
        }
        if (LogFilter::isRunning()) {
            return;
        }
        [$message] = LoggerAbstract::sanitizeFor(null, LogFilter::apply($message));

        $caller = LoggerAbstract::getExternalCaller();
        $callerString = $caller['class'] !== null ? "{$caller['class']}::{$caller['function']}()" : $caller['function'];

        if ($caller['file'] !== 'unknown') {
            $callerString .= " in {$caller['file']}:{$caller['line']}";
        }

        $logString = sprintf('[%s] [%s] [%s]: %s', date('Y-m-d H:i:s'), ucfirst($level), $callerString, $message);

        if (ini_get('error_log')) {
            error_log($logString);
        } elseif (PHP_SAPI === 'cli' && defined('STDERR')) {
            fwrite(STDERR, $logString . PHP_EOL);
        } elseif (function_exists('syslog')) {
            openlog(self::detectProjectName(), LOG_PID, defined('LOG_LOCAL0') ? LOG_LOCAL0 : LOG_USER);
            syslog(self::getSyslogLevel($level), $logString);
            closelog();
        } else {
            self::writeFallbackFile($logString);
        }
    }

    /**
     * Schreibt eine Fallback-Log-Zeile in eine per-App eindeutige, restriktiv
     * angelegte Temp-Datei.
     *
     * Statt eines festen, world-lesbaren Namens (/tmp/php-error-toolkit.log)
     * wird ein schwer vorhersagbarer, projektspezifischer Name verwendet, die
     * Datei mit 0600 angelegt (kein umask-Fenster) und ein bestehender Symlink
     * nicht befolgt — schützt vor Cross-App-Kollision und Symlink-Angriffen
     * (CWE-59/CWE-377) auf Multi-User-Hosts.
     */
    private static function writeFallbackFile(string $logString): void {
        $name = 'php-error-toolkit-' . hash('sha256', self::detectProjectName() . '|' . __DIR__) . '.log';
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;

        if (is_link($path)) {
            return; // einem untergeschobenen Symlink nicht folgen
        }

        if (!file_exists($path) && @touch($path)) {
            @chmod($path, 0600);
        }

        @file_put_contents($path, $logString . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * Wandelt PSR-LogLevel in syslog-Level um
     */
    private static function getSyslogLevel(string $level): int {
        return match ($level) {
            LogLevel::EMERGENCY => LOG_EMERG,
            LogLevel::ALERT => LOG_ALERT,
            LogLevel::CRITICAL => LOG_CRIT,
            LogLevel::ERROR => LOG_ERR,
            LogLevel::WARNING => LOG_WARNING,
            LogLevel::NOTICE => LOG_NOTICE,
            LogLevel::INFO => LOG_INFO,
            LogLevel::DEBUG => LOG_DEBUG,
            default => LOG_INFO,
        };
    }

    // ========================================================================
    // Erweiterte Logging-Funktionen
    // ========================================================================

    /**
     * Loggt eine Throwable/Exception mit vollständigem Stack-Trace
     *
     * @param Throwable $exception Die zu loggende Exception
     * @param string $level Das Log-Level (Standard: ERROR)
     * @param array<string, mixed> $context Zusätzlicher Kontext
     */
    public static function logException(Throwable $exception, string $level = LogLevel::ERROR, array $context = []): void {
        $context = array_merge($context, self::extractExceptionContext($exception));

        $message = sprintf(
            "%s: %s in %s:%d",
            get_class($exception),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        );

        // Der Text der Exception ist keine Vorlage: "{file}" darin bleibt stehen
        self::logInternal($level, LoggerAbstract::escapePlaceholders($message, $context), $context);
    }

    /**
     * Extrahiert Kontext-Informationen aus einer Exception
     *
     * @return array<string, mixed>
     */
    private static function extractExceptionContext(Throwable $exception): array {
        $context = [
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => ExceptionTrace::toString($exception),
        ];

        if ($exception->getPrevious() !== null) {
            $context['previous'] = self::extractExceptionContext($exception->getPrevious());
        }

        return $context;
    }

    /**
     * Erstellt einen Kontext mit automatisch erfassten Debug-Informationen.
     * Ermittelt automatisch den ersten externen Caller außerhalb des Traits.
     *
     * @param array<string, mixed> $additionalContext Zusätzlicher Kontext
     * @return array<string, mixed> Der erweiterte Kontext
     */
    public static function createDebugContext(array $additionalContext = []): array {
        $caller = LoggerAbstract::getExternalCaller();

        return array_merge([
            '_debug' => [
                'memory_usage' => memory_get_usage(true),
                'memory_peak' => memory_get_peak_usage(true),
                'timestamp' => microtime(true),
                'file' => $caller['file'],
                'line' => $caller['line'],
                'function' => $caller['function'],
                'class' => $caller['class'],
            ],
        ], $additionalContext);
    }

    /**
     * Interpoliert PSR-3 Platzhalter in der Nachricht mit Kontext-Werten
     *
     * @param string $message Die Nachricht mit {placeholder} Platzhaltern
     * @param array<string, mixed> $context Der Kontext mit Ersetzungswerten
     * @return string Die interpolierte Nachricht
     */
    public static function interpolateMessage(string $message, array $context): string {
        return LoggerAbstract::interpolate($message, $context);
    }

    /**
     * Suffix-Map für Magic-Method-Typen
     *
     * @var array<string, array{length: int, type: string}>
     */
    private static array $methodSuffixMap = [
        'If' => ['length' => 2, 'type' => 'if'],
        'Unless' => ['length' => 6, 'type' => 'unless'],
        'AndReturn' => ['length' => 9, 'type' => 'andReturn'],
        'WithTimer' => ['length' => 9, 'type' => 'withTimer'],
    ];

    /**
     * Parst den Methodennamen und gibt das Log-Level sowie den Methodentyp zurück.
     * Unterstützt: log{Level}, log{Level}If, log{Level}Unless, log{Level}AndReturn, log{Level}WithTimer
     *
     * @return array{level: string, type: string}|null Das PSR-3 Log-Level und der Typ oder null
     */
    private static function parseMethodName(string $name): ?array {
        if (!str_starts_with($name, 'log')) {
            return null;
        }

        $suffix = substr($name, 3); // Entferne 'log' Präfix

        // Hex-Ausgabe: log{Level}Hex
        if (str_ends_with($suffix, 'Hex')) {
            $levelName = substr($suffix, 0, -3);
            $level = self::$logLevelMap[$levelName] ?? null;
            return $level !== null ? ['level' => $level, 'type' => 'hex'] : null;
        }

        // Prüfe bekannte Suffixe
        foreach (self::$methodSuffixMap as $methodSuffix => $config) {
            if (str_ends_with($suffix, $methodSuffix)) {
                $levelName = substr($suffix, 0, -$config['length']);
                $level = self::$logLevelMap[$levelName] ?? null;
                return $level !== null ? ['level' => $level, 'type' => $config['type']] : null;
            }
        }

        // Standard log{Level}
        $level = self::$logLevelMap[$suffix] ?? null;
        return $level !== null ? ['level' => $level, 'type' => 'standard'] : null;
    }

    /**
     * Magische Methode für Instanzmethoden (nicht-statisch)
     *
     * Unterstützt: log{Level}, log{Level}If, log{Level}Unless, log{Level}AndReturn, log{Level}WithTimer
     *
     * @param list<mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed {
        return self::handleMagicCall($name, $arguments);
    }

    /**
     * Magische Methode für statische Methoden
     *
     * Unterstützt: log{Level}, log{Level}If, log{Level}Unless, log{Level}AndReturn, log{Level}WithTimer
     *
     * @param list<mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): mixed {
        return self::handleMagicCall($name, $arguments);
    }

    /**
     * Gemeinsame Implementierung für __call und __callStatic
     *
     * @param list<mixed> $arguments
     */
    private static function handleMagicCall(string $name, array $arguments): mixed {
        $parsed = self::parseMethodName($name);

        if ($parsed === null) {
            throw new BadMethodCallException("Methode $name existiert nicht in " . __TRAIT__);
        }

        $level = $parsed['level'];

        return match ($parsed['type']) {
            'if' => self::handleConditionalLog(true, $level, $arguments),
            'unless' => self::handleConditionalLog(false, $level, $arguments),
            'andReturn' => self::handleLogAndReturn($level, $arguments),
            'withTimer' => self::handleLogWithTimer($level, $arguments),
            'hex' => self::handleHexLog($level, $arguments),
            default => self::handleStandardLog($level, $arguments),
        };
    }

    /**
     * Verarbeitet log{Level}Hex() Aufrufe.
     *
     * @param list<mixed> $arguments
     */
    private static function handleHexLog(string $level, array $arguments): null {
        $message = (string) ($arguments[0] ?? '');
        $context = $arguments[1] ?? [];

        if (!is_array($context)) {
            $context = [];
        }

        $context[LoggerAbstract::CONTEXT_KEY_MESSAGE_HEX] = true;
        self::logInternal($level, $message, $context);

        return null;
    }

    /**
     * Verarbeitet bedingte Log-Aufrufe (If/Unless)
     *
     * @param list<mixed> $arguments
     */
    private static function handleConditionalLog(bool $logWhenTrue, string $level, array $arguments): null {
        $condition = $arguments[0] ?? false;
        $shouldLog = $logWhenTrue ? $condition : !$condition;

        if ($shouldLog) {
            self::logInternal($level, (string) ($arguments[1] ?? ''), self::normalizeContextArgument($arguments[2] ?? []));
        }

        return null;
    }

    /**
     * Verarbeitet Log-and-Return Aufrufe
     *
     * @param list<mixed> $arguments
     */
    private static function handleLogAndReturn(string $level, array $arguments): mixed {
        $value = $arguments[0] ?? null;
        self::logInternal($level, (string) ($arguments[1] ?? ''), self::normalizeContextArgument($arguments[2] ?? []));
        return $value;
    }

    /**
     * Verarbeitet Log-with-Timer Aufrufe
     *
     * @param list<mixed> $arguments
     */
    private static function handleLogWithTimer(string $level, array $arguments): mixed {
        $callback = $arguments[0] ?? null;
        $description = $arguments[1] ?? '';

        if (!$callback instanceof Closure) {
            throw new BadMethodCallException("Erstes Argument muss eine Closure sein");
        }

        $startTime = hrtime(true);

        try {
            $result = $callback();
            $duration = (hrtime(true) - $startTime) / 1_000_000;

            self::logInternal($level, sprintf("%s (completed in %.2f ms)", $description, $duration));

            return $result;
        } catch (Throwable $e) {
            $duration = (hrtime(true) - $startTime) / 1_000_000;

            $message = sprintf("%s (failed after %.2f ms: %s)", $description, $duration, $e->getMessage());
            $context = self::extractExceptionContext($e);
            self::logInternal(LogLevel::ERROR, LoggerAbstract::escapePlaceholders($message, $context), $context);

            throw $e;
        }
    }

    /**
     * Verarbeitet Standard-Log Aufrufe
     *
     * @param list<mixed> $arguments
     */
    private static function handleStandardLog(string $level, array $arguments): null {
        self::logInternal($level, (string) ($arguments[0] ?? ''), self::normalizeContextArgument($arguments[1] ?? []));
        return null;
    }

    /**
     * Normalisiert ein Magic-Call-Argument zu einem Kontext-Array.
     *
     * @return array<string, mixed>
     */
    private static function normalizeContextArgument(mixed $context): array {
        return is_array($context) ? $context : [];
    }

    // ========================================================================
    // Log-and-Throw Methoden - Echte statische Methoden für IDE-Unterstützung
    // ========================================================================

    /**
     * Gemeinsame Implementierung für alle logAndThrow-Methoden
     *
     * @template T of Throwable
     * @param string $level PSR-3 Log-Level
     * @param class-string<T> $exceptionClass
     * @param array<string, mixed> $context
     * @throws T
     */
    private static function doLogAndThrow(string $level, string $exceptionClass, string $message, array $context = [], ?Throwable $previous = null, int $code = 0): never {
        self::logInternal($level, $message, $context);
        throw new $exceptionClass($message, $code, $previous);
    }

    /**
     * Loggt eine Error-Nachricht und wirft eine Exception.
     *
     * @template T of Throwable
     * @param class-string<T> $exceptionClass
     * @param array<string, mixed> $context
     * @throws T
     */
    public static function logErrorAndThrow(string $exceptionClass, string $message, array $context = [], ?Throwable $previous = null, int $code = 0): never {
        self::doLogAndThrow(LogLevel::ERROR, $exceptionClass, $message, $context, $previous, $code);
    }

    /**
     * Loggt eine Critical-Nachricht und wirft eine Exception.
     *
     * @template T of Throwable
     * @param class-string<T> $exceptionClass
     * @param array<string, mixed> $context
     * @throws T
     */
    public static function logCriticalAndThrow(string $exceptionClass, string $message, array $context = [], ?Throwable $previous = null, int $code = 0): never {
        self::doLogAndThrow(LogLevel::CRITICAL, $exceptionClass, $message, $context, $previous, $code);
    }

    /**
     * Loggt eine Alert-Nachricht und wirft eine Exception.
     *
     * @template T of Throwable
     * @param class-string<T> $exceptionClass
     * @param array<string, mixed> $context
     * @throws T
     */
    public static function logAlertAndThrow(string $exceptionClass, string $message, array $context = [], ?Throwable $previous = null, int $code = 0): never {
        self::doLogAndThrow(LogLevel::ALERT, $exceptionClass, $message, $context, $previous, $code);
    }

    /**
     * Loggt eine Emergency-Nachricht und wirft eine Exception.
     *
     * @template T of Throwable
     * @param class-string<T> $exceptionClass
     * @param array<string, mixed> $context
     * @throws T
     */
    public static function logEmergencyAndThrow(string $exceptionClass, string $message, array $context = [], ?Throwable $previous = null, int $code = 0): never {
        self::doLogAndThrow(LogLevel::EMERGENCY, $exceptionClass, $message, $context, $previous, $code);
    }
}
