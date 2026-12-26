<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LoggerAbstract.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ERRORToolkit\Contracts\Abstracts;

use ERRORToolkit\Helper\ExceptionTrace;
use ERRORToolkit\LogFilter;
use Psr\Log\{InvalidArgumentException, LogLevel, LoggerInterface};
use Stringable;
use Throwable;

abstract class LoggerAbstract implements LoggerInterface {
    public const CONTEXT_KEY_MESSAGE_HEX = '_hexMessage';

    /**
     * Kontext-Schlüssel, deren Werte vor dem Schreiben einer Log-Zeile maskiert
     * werden; verglichen ohne Groß/Klein und ohne Trennzeichen (api_key, API-Key,
     * apiKey). Zusammensetzungen (db_password, mfaSecretKey) erkennt
     * {@see self::isSensitiveKey()}. Defense-in-depth: greift für jeden Logger dieses
     * Pakets und jede Kontext-Quelle, damit Secrets (Tokens, Authorization/Set-Cookie-Header,
     * Passwörter) nicht in die Log-Datei serialisiert werden. Was der ErrorLog-Trait und der
     * ErrorHandler an fremde Logger geben, läuft vorher durch {@see self::sanitizeFor()}.
     */
    protected const SENSITIVE_CONTEXT_KEYS = [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'www-authenticate',
        'x-api-key', 'api-key', 'x-auth-token',
        'access_token', 'refresh_token', 'id_token',
        'client_secret', 'client_assertion', 'assertion', 'private_key',
        'password', 'passwd', 'secret', 'token', 'api_key', 'api_token', 'apikey',
        'auth_token', 'signature', 'code_verifier',
    ];

    protected const REDACTED_PLACEHOLDER = '[redacted]';

    /** Wörter, die einen Schlüssel an jeder Stelle als geheim ausweisen ("Sekretariat" u. ä. nicht). */
    private const SENSITIVE_WORD_PATTERN = '/passwor[dt]|passwd|passphrase|kennwort|secret(?!ar)|credential|authorization/';

    /**
     * Endungen, die nur zusammen mit ihrem Vorwort oder als letztes Wort geheim sind. Bloße
     * "key", "pass" und "tokens" bleiben lesbar: Sortier-, Cache- und Konfigurationsschlüssel,
     * Durchläufe und Zählwerte.
     */
    private const SENSITIVE_SUFFIX_PATTERN = '/(?:^|_)(?:'
        . '\w*token|(?:access|refresh|auth|api|bearer|session)_?tokens'
        . '|(?:api|private|access|encryption|encrypt|crypto|signing|sign|master|auth|hmac|webhook|app)_?keys?'
        . '|(?:db|database|mysql|smtp|imap|pop3|mail|ftp|sftp|ssh|http|proxy|user|login|auth|admin|root|owner)_?pass'
        . '|pwd|pw|cookies?|jwt|otp|basic_auth'
        . ')$/';

    /** Letztes Wort, das eine Eigenschaft statt des Geheimnisses benennt (password_length, token_type). */
    private const HARMLESS_SUFFIX_PATTERN = '/_(?:length|count|type|url|uri|endpoint|file|expires|expiry|expires_(?:at|in)|changed_at|status|strength)$/';

    /** @var array<class-string, array<string, true>> Listennamen ohne Trennzeichen, je Loggerklasse */
    private static array $compactSensitiveKeys = [];

    protected int $logLevel;

    /**
     * Caller-Detection (debug_backtrace je Eintrag) — abschaltbar für heiße Pfade.
     */
    protected bool $callerDetectionEnabled = true;

    /**
     * Deduplizierung: Verhindert doppelte aufeinanderfolgende Log-Einträge.
     */
    protected bool $deduplicationEnabled = true;
    protected ?string $lastLogKey = null;
    protected int $duplicateCount = 0;
    protected ?string $lastLevel = null;
    protected ?string $lastMessage = null;
    /** @var array<string, mixed> */
    protected array $lastContext = [];
    protected ?string $lastCaller = null;

    public function __construct(string $logLevel = LogLevel::DEBUG, bool $enableDeduplication = true) {
        $this->setLogLevel($logLevel);
        $this->deduplicationEnabled = $enableDeduplication;
    }

    /**
     * Destructor: Gibt ausstehende Log-Einträge aus.
     */
    public function __destruct() {
        $this->flushDuplicates();
    }

    /**
     * Aktiviert oder deaktiviert die Deduplizierung von Log-Einträgen.
     *
     * @param bool $enabled True um Deduplizierung zu aktivieren
     */
    public function setDeduplication(bool $enabled): void {
        if (!$enabled && $this->deduplicationEnabled) {
            // Vor dem Deaktivieren ausstehende Duplikate ausgeben
            $this->flushDuplicates();
        }
        $this->deduplicationEnabled = $enabled;
    }

    /**
     * Prüft, ob Deduplizierung aktiviert ist.
     */
    public function isDeduplicationEnabled(): bool {
        return $this->deduplicationEnabled;
    }

    /**
     * Aktiviert oder deaktiviert die Caller-Detection (Backtrace je Eintrag).
     * Für heiße Log-Pfade abschaltbar; der Eintrag zeigt dann "-" als Quelle.
     */
    public function setCallerDetection(bool $enabled): void {
        $this->callerDetectionEnabled = $enabled;
    }

    public function isCallerDetectionEnabled(): bool {
        return $this->callerDetectionEnabled;
    }

    /**
     * Gibt ausstehende Log-Einträge aus.
     * Sollte am Ende einer Log-Session aufgerufen werden.
     */
    public function flushDuplicates(): void {
        if ($this->duplicateCount > 0) {
            $this->writeDuplicateSummary();
        }
        $this->resetDeduplicationState();
    }

    /**
     * Setzt den Deduplizierungs-Status zurück.
     */
    protected function resetDeduplicationState(): void {
        $this->lastLogKey = null;
        $this->duplicateCount = 0;
        $this->lastLevel = null;
        $this->lastMessage = null;
        $this->lastContext = [];
        $this->lastCaller = null;
    }

    /**
     * Schreibt die Wiederholungs-Zusammenfassung für den letzten Eintrag.
     *
     * Das erste Auftreten wurde bereits geschrieben (Write-Through);
     * "(xN)" zählt daher nur die unterdrückten Wiederholungen.
     */
    protected function writeDuplicateSummary(): void {
        if ($this->lastLevel === null || $this->lastMessage === null) {
            return;
        }

        $message = $this->lastMessage . " (x{$this->duplicateCount})";
        $logEntry = $this->generateLogEntry($this->lastLevel, $message, $this->lastContext, $this->lastCaller);
        $this->writeLog($logEntry, $this->lastLevel);
    }

    /**
     * Erzeugt einen eindeutigen Schlüssel für einen Log-Eintrag zur Deduplizierung.
     *
     * @param array<string, mixed> $context
     */
    protected function createLogKey(string $level, string|Stringable $message, array $context): string {
        $contextKey = '';
        if (!empty($context)) {
            $contextKey = self::encodeContext($context, JSON_UNESCAPED_UNICODE);
        }
        return $level . '|' . (string) $message . '|' . $contextKey;
    }

    public function setLogLevel(string $logLevel): void {
        $this->logLevel = self::convertLogLevel($logLevel);
    }

    private static function convertLogLevel(string $logLevel): int {
        static $levels = [
            LogLevel::EMERGENCY => 0,
            LogLevel::ALERT => 1,
            LogLevel::CRITICAL => 2,
            LogLevel::ERROR => 3,
            LogLevel::WARNING => 4,
            LogLevel::NOTICE => 5,
            LogLevel::INFO => 6,
            LogLevel::DEBUG => 7,
        ];

        return $levels[$logLevel] ?? throw new InvalidArgumentException("Ungültiges LogLevel: {$logLevel}");
    }

    /**
     * Liste der internen Trait/Logger-Methoden, die im Backtrace übersprungen werden sollen.
     * Diese Liste wird sowohl von LoggerAbstract als auch vom ErrorLog Trait verwendet.
     */
    protected const INTERNAL_METHODS = [
        // ErrorLog Trait Methoden
        'logInternal',
        'logFallback',
        'handleMagicCall',
        'handleConditionalLog',
        'handleLogAndReturn',
        'handleLogWithTimer',
        'handleStandardLog',
        'doLogAndThrow',
        'logErrorAndThrow',
        'logCriticalAndThrow',
        'logAlertAndThrow',
        'logEmergencyAndThrow',
        'logException',
        '__call',
        '__callStatic',
        'getExternalCaller',
        'createDebugContext',
        // Logger Methoden
        'log',
        'emergency',
        'alert',
        'critical',
        'error',
        'warning',
        'notice',
        'info',
        'debug',
        'generateLogEntry',
        'getCallerFunction',
        'resolveCaller',
        'writeLog',
    ];

    /**
     * Ermittelt den ersten externen Caller außerhalb des ERRORToolkit.
     * Überspringt alle internen Trait/Logger-Methoden im Backtrace.
     * Funktioniert auch bei Script-Aufrufen ohne Klassen-Kontext.
     *
     * Bei Backtraces gilt:
     * - file/line zeigt WO die Funktion aufgerufen wurde
     * - function/class zeigt WELCHE Funktion aufgerufen wurde
     *
     * @param int $additionalSkip Zusätzliche Frames, die übersprungen werden sollen
     * @return array{file: string, line: int, function: string, class: string|null}
     */
    public static function getExternalCaller(int $additionalSkip = 0): array {
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);

        $defaultCaller = [
            'file' => 'unknown',
            'line' => 0,
            'function' => '{script}',
            'class' => null,
        ];

        // Finde den ERSTEN externen Frame (nicht den letzten internen!)
        // Der erste Frame der NICHT intern ist UND NICHT zum ERRORToolkit gehört,
        // ist der echte Caller der logInfo() etc. aufgerufen hat.

        foreach ($backtrace as $index => $frame) {
            $function = $frame['function'];
            $class = $frame['class'] ?? null;

            // Überspringe interne Methoden
            if (in_array($function, self::INTERNAL_METHODS, true)) {
                continue;
            }

            // Überspringe ERRORToolkit Namespace
            if ($class !== null && str_starts_with($class, 'ERRORToolkit')) {
                continue;
            }

            // Wende additionalSkip an
            if ($additionalSkip > 0) {
                $additionalSkip--;
                continue;
            }

            // Das ist der erste externe Caller!
            // file/line kommen vom VORHERIGEN Frame (wo der Aufruf stattfand)
            $prevFrame = $backtrace[$index - 1] ?? null;

            return [
                'file' => $prevFrame['file'] ?? $frame['file'] ?? $defaultCaller['file'],
                'line' => $prevFrame['line'] ?? $frame['line'] ?? 0,
                'function' => $function,
                'class' => $class,
            ];
        }

        // Fallback: Script-Aufruf
        return $defaultCaller;
    }

    /**
     * Formatiert die Caller-Information als String für Log-Einträge.
     *
     * @param bool $includeFileInfo Ob Datei und Zeilennummer inkludiert werden sollen
     * @return string Formatierter Caller-String
     */
    private static function getCallerFunction(bool $includeFileInfo = false): string {
        $caller = self::getExternalCaller();

        if ($caller['class'] !== null) {
            $result = "{$caller['class']}::{$caller['function']}()";
        } else {
            $result = $caller['function'];
        }

        if ($includeFileInfo && $caller['file'] !== 'unknown') {
            $result .= " in {$caller['file']}:{$caller['line']}";
        }

        return $result;
    }

    protected function shouldLog(string $level): bool {
        return self::convertLogLevel($level) <= $this->logLevel;
    }

    /**
     * Ermittelt den Caller-String für einen Log-Eintrag
     * ('-' bei deaktivierter Caller-Detection).
     */
    protected function resolveCaller(): string {
        return $this->callerDetectionEnabled ? self::getCallerFunction($this->logLevel === 7) : '-';
    }

    public function log($level, string|Stringable $message, array $context = []): void {
        if (!is_string($level)) {
            throw new InvalidArgumentException('Log level must be one of the PSR-3 LogLevel strings.');
        }

        if (!$this->shouldLog($level)) {
            return;
        }

        // Vor der Deduplizierung: Auch der gemerkte Eintrag ("(xN)") trägt nur gefilterten Text
        if (LogFilter::isActive()) {
            if (LogFilter::isRunning()) {
                return; // Zeile aus dem Filter selbst, sonst liefe er endlos
            }
            [$message, $context] = $this->applyLogFilter((string) $message, $context);
        }

        // Deduplizierung (Write-Through): Das erste Auftreten wird sofort
        // geschrieben, nur unmittelbare Wiederholungen werden unterdrückt und
        // beim nächsten anderen Eintrag bzw. Flush als "(xN)" zusammengefasst.
        // So entsteht keine Ausgabe-Latenz (tail -f, Queue-Worker).
        $caller = null;
        $currentKey = null;

        if ($this->deduplicationEnabled) {
            $currentKey = $this->createLogKey($level, $message, $context);

            if ($this->lastLogKey === $currentKey) {
                // Wiederholung - nur Zähler erhöhen, nicht loggen
                $this->duplicateCount++;
                return;
            }

            // Anderer Eintrag: ggf. Wiederholungs-Zusammenfassung ausgeben
            $this->flushDuplicates();

            $caller = $this->resolveCaller();
        }

        $logEntry = $this->generateLogEntry($level, $message, $context, $caller);
        $this->writeLog($logEntry, $level);

        if ($currentKey !== null) {
            // Erst nach dem Schreiben merken: Ein gescheiterter Eintrag darf den nächsten
            // gleichen nicht unterdrücken. Der Caller wird mit festgehalten, damit die
            // (xN)-Summary die Quelle des ersten Auftretens zeigt und nicht den Auslöser
            // des späteren Flush
            $this->lastLogKey = $currentKey;
            $this->lastLevel = $level;
            $this->lastMessage = (string) $message;
            $this->lastContext = $context;
            $this->lastCaller = $caller;
            $this->duplicateCount = 0;
        }
    }

    /**
     * Wendet den {@see LogFilter} auf die fertige Nachricht (Platzhalter eingesetzt) und
     * auf den Kontext an. Geheimnisse werden vorher maskiert: Ihr Schlüssel ist danach
     * womöglich nicht mehr wiederzuerkennen.
     *
     * @param array<string, mixed> $context
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function applyLogFilter(string $message, array $context): array {
        [$context, $includeMessageHex] = $this->extractInternalContextFlags($context);
        $context = static::redactSensitiveContext($context);
        $message = LogFilter::apply(self::interpolate($message, $context));

        /** @var array<string, mixed> $context */
        $context = LogFilter::applyToContext($context);
        $message = self::escapePlaceholders($message, $context);
        if ($includeMessageHex) {
            $context[self::CONTEXT_KEY_MESSAGE_HEX] = true;
        }

        return [$message, $context];
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function generateLogEntry(string $level, string|Stringable $message, array $context = [], ?string $caller = null): string {
        [$context, $includeMessageHex] = $this->extractInternalContextFlags($context);
        $context = static::redactSensitiveContext($context);

        $timestamp = date('Y-m-d H:i:s');
        $caller ??= $this->resolveCaller();
        $messageString = self::sanitizeControlCharacters(self::interpolate((string) $message, $context));
        $contextString = empty($context) ? '' : ' ' . self::encodeContext($context);

        if (!$includeMessageHex) {
            return "[{$timestamp}] {$level} [{$caller}]: {$messageString}{$contextString}";
        }

        $prefix = "[{$timestamp}] {$level} [{$caller}]";
        $messageLine = "{$prefix}: {$messageString}{$contextString}";
        [$charLine, $alignedHexLine] = self::toAlignedHexLines($messageString);

        return $messageLine . "\n"
            . "{$prefix} [str]: {$charLine}" . "\n"
            . "{$prefix} [hex]: {$alignedHexLine}";
    }

    /**
     * Trennt interne Context-Flags vom auszugebenden Kontext.
     *
     * @param array<string, mixed> $context
     * @return array{0: array<string, mixed>, 1: bool}
     */
    protected function extractInternalContextFlags(array $context): array {
        $includeMessageHex = (bool) ($context[self::CONTEXT_KEY_MESSAGE_HEX] ?? false);
        unset($context[self::CONTEXT_KEY_MESSAGE_HEX]);

        return [$context, $includeMessageHex];
    }

    /**
     * Redigiert rekursiv Werte, deren Schlüssel als sensibel gilt
     * ({@see self::isSensitiveKey()}). Greift auch in verschachtelte Arrays (z. B.
     * den response_headers-Teilbaum), sodass Authorization/Set-Cookie/Token-Werte
     * nicht in die Log-Zeile serialisiert werden.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    protected static function redactSensitiveContext(array $context): array {
        foreach ($context as $key => $value) {
            if (is_string($key) && static::isSensitiveKey($key)) {
                // Ein Schalter (password_required, hasApiKey) verrät nichts und hilft bei der Diagnose
                $context[$key] = is_bool($value) ? $value : static::REDACTED_PLACEHOLDER;
            } elseif (is_array($value)) {
                $context[$key] = static::redactSensitiveContext($value);
            }
        }

        return $context;
    }

    /**
     * Kontext mit maskierten Geheimnissen, für Aufrufer außerhalb der Logger
     * (der ErrorLog-Trait setzt damit Platzhalter in die Nachricht ein).
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public static function redactContext(array $context): array {
        return static::redactSensitiveContext($context);
    }

    /**
     * Nachricht und Kontext so, wie $logger sie bekommen darf. Die Logger dieses Pakets schwärzen
     * und bereinigen selbst und erhalten beides unverändert. Für jeden anderen (Laravel, Monolog;
     * null = Rückfall ohne Logger) geschieht es hier. Arrays bleiben Arrays, Objekte bleiben
     * dieselben Objekte: Eine Exception formatiert das Framework.
     *
     * @param array<array-key, mixed> $context
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    public static function sanitizeFor(?LoggerInterface $logger, string $message, array $context = []): array {
        if ($logger instanceof self) {
            return [$message, $context];
        }

        return [self::sanitizeControlCharacters($message), self::sanitizeContextTexts(static::redactSensitiveContext($context))];
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private static function sanitizeContextTexts(array $context): array {
        $sanitized = [];
        foreach ($context as $key => $value) {
            $sanitized[is_string($key) ? self::sanitizeContextText($key) : $key] = match (true) {
                is_string($value) => self::sanitizeContextText($value),
                is_array($value) => self::sanitizeContextTexts($value),
                default => $value,
            };
        }

        return $sanitized;
    }

    /**
     * Laravels Formatter macht aus dem "\n" im Kontext-JSON wieder einen echten Umbruch, ein Wert
     * könnte so eine Protokollzeile vortäuschen. Umbrüche stehen deshalb als \n im Text. Vor den
     * Zeilen einer Aufrufspur ("#3 …") bleiben sie: Damit beginnt kein Protokolleintrag.
     */
    private static function sanitizeContextText(string $text): string {
        $text = preg_replace(['/(?>\r\n|\r|\n)(?!#\d+ )/', '/\xC2\x85|\xE2\x80[\xA8\xA9]/'], '\\\\n', $text) ?? $text;

        return self::removeUnicodeControls(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text) ?? $text);
    }

    /**
     * Ob ein Kontext-Schlüssel ein Geheimnis benennt: Listenname (auch als
     * camelCase oder mit anderen Trennzeichen) oder gängige Zusammensetzung.
     */
    protected static function isSensitiveKey(string $key): bool {
        // camelCase und Trennzeichen auf Kleinschreibung mit "_" bringen
        $words = preg_replace(['/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '/[^A-Za-z0-9\x80-\xFF]+/'], '_', $key) ?? $key;
        $words = trim(strtolower($words), '_');

        self::$compactSensitiveKeys[static::class] ??= array_fill_keys(
            array_map(static fn (string $name): string => str_replace(['-', '_'], '', strtolower($name)), static::SENSITIVE_CONTEXT_KEYS),
            true
        );
        if (isset(self::$compactSensitiveKeys[static::class][str_replace('_', '', $words)])) {
            return true;
        }

        if (preg_match(self::HARMLESS_SUFFIX_PATTERN, $words) === 1) {
            return false;
        }

        return preg_match(self::SENSITIVE_WORD_PATTERN, $words) === 1
            || preg_match(self::SENSITIVE_SUFFIX_PATTERN, $words) === 1;
    }

    /**
     * Kontext als JSON. Ein nicht darstellbarer Wert (ungültiges UTF-8, Ressource,
     * Rekursion) wird ersetzt, statt den ganzen Kontext zu verlieren.
     *
     * @param array<array-key, mixed> $context
     */
    private static function encodeContext(array $context, int $flags = 0): string {
        $encoded = json_encode($context, $flags | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded !== false ? $encoded : '[context not serializable: ' . json_last_error_msg() . ']';
    }

    /**
     * Entfernt CR/LF, C0/DEL-Steuerzeichen (außer Tab), C1-Steuerzeichen und die
     * Unicode-Zeilentrenner aus dem interpolierten Nachrichtentext, um
     * Log-Injection/Log-Forging und ANSI-Escape-Manipulation des Operator-Terminals
     * zu verhindern. Die strukturellen Zeilenumbrüche des Loggers (Hex-Modus) werden
     * erst danach ergänzt und bleiben erhalten.
     */
    protected static function sanitizeControlCharacters(string $text): string {
        return self::removeUnicodeControls(preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/', '', $text) ?? $text);
    }

    /**
     * Entfernt U+0080-U+009F (darin NEL als Umbruch und CSI als Beginn einer Steuerfolge),
     * U+2028 und U+2029. Byteweise statt mit /u, das an ungültigem UTF-8 ganz scheitert: Die
     * übrigen gültigen Folgen werden übersprungen, einzelne Bytes 80-9F (dieselben Zeichen in
     * ISO-8859-1) fallen weg.
     */
    protected static function removeUnicodeControls(string $text): string {
        $pattern = '/\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]'
            . '|(?:[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3})(*SKIP)(*FAIL)'
            . '|[\x80-\x9F]/';

        return preg_replace($pattern, '', $text) ?? $text;
    }

    /**
     * Interpoliert PSR-3 Platzhalter ({key}) in der Nachricht mit Kontext-Werten.
     * Kontext-Schlüssel mit "_"-Präfix (interne Flags) werden ignoriert;
     * ohne Platzhalter ist der Aufruf ein No-op.
     *
     * @param array<array-key, mixed> $context
     */
    public static function interpolate(string $message, array $context): string {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }

        return strtr($message, self::placeholderValues($context));
    }

    /**
     * Fertiger Text für einen Logger, der noch einmal Platzhalter einsetzt (Monolog mit
     * PsrLogMessageProcessor, Laravel mit replace_placeholders). Ein "{key}", das aus einem
     * Wert oder dem Text einer Exception stammt, würde dort durch den gleichnamigen
     * Kontextwert ersetzt; als "{ key }" bleibt es stehen.
     *
     * @param array<array-key, mixed> $context
     */
    public static function escapePlaceholders(string $message, array $context): string {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }

        $escape = [];
        foreach (array_keys(self::placeholderValues($context)) as $placeholder) {
            $escape[$placeholder] = '{ ' . substr($placeholder, 1, -1) . ' }';
        }

        return strtr($message, $escape);
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<string, string> "{key}" => Text
     */
    private static function placeholderValues(array $context): array {
        $replace = [];
        foreach ($context as $key => $val) {
            if (is_string($key) && !str_starts_with($key, '_')) {
                if ($val instanceof Throwable) {
                    $replace['{' . $key . '}'] = ExceptionTrace::describe($val); // (string) $val nennt Argumentwerte
                } elseif (is_null($val) || is_scalar($val) || (is_object($val) && method_exists($val, '__toString'))) {
                    $replace['{' . $key . '}'] = (string) $val;
                } elseif (is_array($val)) {
                    $replace['{' . $key . '}'] = self::encodeContext($val);
                } elseif (is_object($val)) {
                    $replace['{' . $key . '}'] = get_class($val);
                }
            }
        }

        return $replace;
    }

    /**
     * Konvertiert einen String in eine lesbare Byte-Hexdarstellung.
     */
    protected static function toHexString(string $value): string {
        if ($value == '') {
            return '';
        }

        $hex = strtoupper(bin2hex($value));
        return trim(chunk_split($hex, 2, ' '));
    }

    /**
     * Erzeugt zwei ausgerichtete Zeilen:
     * - Zeile 1: Zeichen mit Leerzeichen aufgefüllt (colWidth = hexWidth)
     * - Zeile 2: Hex-Bytes, spaltengenau darunter
     *
     * Jedes Unicode-Zeichen bekommt eine Spalte so breit wie seine Hex-Darstellung,
     * damit Zeichen und Code exakt übereinander stehen.
     *
     * @return array{0: string, 1: string}
     */
    protected static function toAlignedHexLines(string $value): array {
        if ($value === '') {
            return ['', ''];
        }

        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return [$value, ''];
        }

        $charCells = [];
        $hexCells = [];

        foreach ($chars as $char) {
            $hexBytes = strtoupper(bin2hex($char));
            $hexFormatted = trim(chunk_split($hexBytes, 2, ' ')); // z.B. "41" oder "C3 A4"

            $hexWidth = strlen($hexFormatted);           // immer ASCII
            $charDisplayWidth = mb_strlen($char, 'UTF-8');       // visuelle Breite (1 für normale Zeichen)
            $colWidth = max($charDisplayWidth, $hexWidth);

            // Zeichen visuell auffüllen (multi-byte-sicher: Leerzeichen manuell anhängen)
            $charCells[] = $char . str_repeat(' ', $colWidth - $charDisplayWidth);
            // Hex auffüllen (alles ASCII, str_pad reicht)
            $hexCells[] = str_pad($hexFormatted, $colWidth);
        }

        return [
            implode(' ', $charCells),
            implode(' ', $hexCells),
        ];
    }

    abstract protected function writeLog(string $logEntry, string $level): void;

    public function emergency(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::EMERGENCY, $message, $context);
    }
    public function alert(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::ALERT, $message, $context);
    }
    public function critical(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::CRITICAL, $message, $context);
    }
    public function error(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::ERROR, $message, $context);
    }
    public function warning(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::WARNING, $message, $context);
    }
    public function notice(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::NOTICE, $message, $context);
    }
    public function info(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::INFO, $message, $context);
    }
    public function debug(string|Stringable $message, array $context = []): void {
        $this->log(LogLevel::DEBUG, $message, $context);
    }
}
