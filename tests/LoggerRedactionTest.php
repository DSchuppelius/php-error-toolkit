<?php
/*
 * Created on   : Wed Jul 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LoggerRedactionTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ERRORToolkit\Logger\ConsoleLogger;
use ERRORToolkit\Traits\ErrorLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

class LoggerRedactionTest extends TestCase {
    /** @return resource */
    private static function createStream() {
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Konnte keinen Memory-Stream öffnen.');
        }
        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function readStream($stream): string {
        rewind($stream);
        return stream_get_contents($stream) ?: '';
    }

    /**
     * @param resource $stream
     */
    private function logger($stream): ConsoleLogger {
        return new ConsoleLogger(LogLevel::DEBUG, enableDeduplication: false, stream: $stream);
    }

    public function test_sensitive_context_keys_are_redacted(): void {
        $stream = self::createStream();
        $this->logger($stream)->log(LogLevel::ERROR, 'request failed', [
            'access_token' => 'eyJsecret',
            'client_secret' => 'topsecret',
            'password' => 'hunter2',
            'harmless' => 'keep-me',
        ]);
        $output = self::readStream($stream);

        $this->assertStringNotContainsString('eyJsecret', $output);
        $this->assertStringNotContainsString('topsecret', $output);
        $this->assertStringNotContainsString('hunter2', $output);
        $this->assertStringContainsString('[redacted]', $output);
        $this->assertStringContainsString('keep-me', $output);
    }

    public function test_nested_response_headers_are_redacted(): void {
        $stream = self::createStream();
        $this->logger($stream)->log(LogLevel::WARNING, 'api error', [
            'status_code' => 401,
            'response_headers' => [
                'Set-Cookie' => ['SESSIONID=abc123; HttpOnly'],
                'Authorization' => ['Bearer eyJleak'],
                'Content-Type' => ['application/json'],
            ],
        ]);
        $output = self::readStream($stream);

        $this->assertStringNotContainsString('abc123', $output);
        $this->assertStringNotContainsString('eyJleak', $output);
        $this->assertStringContainsString('application', $output); // non-sensitive header kept (slash is json-escaped)
    }

    public function test_redaction_is_case_insensitive(): void {
        $stream = self::createStream();
        $this->logger($stream)->log(LogLevel::INFO, 'x', ['Authorization' => 'Bearer nope', 'API_KEY' => 'k-123']);
        $output = self::readStream($stream);

        $this->assertStringNotContainsString('nope', $output);
        $this->assertStringNotContainsString('k-123', $output);
    }

    public function test_crlf_in_message_cannot_forge_a_second_log_line(): void {
        $stream = self::createStream();
        $forged = "admin\n[2026-01-01 00:00:00] emergency [x]: root shell opened";
        $this->logger($stream)->log(LogLevel::ERROR, 'Login failed for {user}', ['user' => $forged]);
        $output = self::readStream($stream);

        // The CR/LF is stripped, so no independent forged line survives.
        $this->assertStringNotContainsString("\n[2026-01-01 00:00:00] emergency", $output);
        $this->assertStringContainsString('root shell opened', $output); // text kept, newline removed
        // Exactly one log line (trailing newline from writeLog aside).
        $this->assertSame(1, substr_count(rtrim($output, "\n"), "\n") + 1);
    }

    public function test_ansi_escape_in_message_is_neutralized(): void {
        $stream = self::createStream();
        $this->logger($stream)->log(LogLevel::ERROR, "danger \033[31mRED\033[0m", []);
        $output = self::readStream($stream);

        // The ESC (0x1B) byte injected via the message must be gone.
        $this->assertStringNotContainsString("\x1b[31m", $output);
        $this->assertStringContainsString('RED', $output);
    }

    /** @return iterable<string, array{string}> */
    public static function secretKeys(): iterable {
        $keys = [
            // Listennamen in anderer Schreibweise
            'apiKey', 'API-Key', 'X_API_KEY', 'accessToken', 'Access-Token', 'privateKey', 'clientSecret', 'Set_Cookie', 'AUTHORIZATION',
            // Zusammensetzungen
            'db_password', 'smtpPassword', 'DB_PASSWORD', 'dbpassword', 'user-passwd', 'new_password', 'password_confirmation', 'password2',
            'mfaSecretKey', 'webhook_secret', 'secrets', 'credentials', 'smtp_credentials', 'http_authorization', 'db.password',
            'csrfToken', 'session_token', 'refresh_tokens', 'encryption_key', 'APP_KEY', 'x-goog-api-key', 'db_pass', 'smtpPass',
            's_pw', 'pwd', 'MYSQL_PWD', 'session_cookie', 'jwt', 'datenbank_passwort', 'Kennwort',
        ];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('secretKeys')]
    public function test_compound_and_differently_written_keys_are_redacted(string $key): void {
        $stream = self::createStream();
        $this->logger($stream)->error('x', ['outer' => [$key => 'geheimer-wert']]);

        $this->assertStringNotContainsString('geheimer-wert', self::readStream($stream));
    }

    /** @return iterable<string, array{string}> */
    public static function harmlessKeys(): iterable {
        $keys = [
            'key', 'keys', 'sort_key', 'cacheKey', 'primary_key', 'public_key', 'keyword', 'pass', 'ocr_pass', 'passed', 'bypass', 'tokens', 'max_tokens',
            'token_count', 'token_type', 'password_length', 'passwordFile', 'expires_in', 'author', 'authorized', 'auth_method', 'secretary', 'Sekretariat',
            'monkey', 'compass', 'company', 'path', 'file', 'line', 'trace', 'cookie_count',
        ];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('harmlessKeys')]
    public function test_ordinary_keys_stay_readable(string $key): void {
        $stream = self::createStream();
        $this->logger($stream)->error('x', [$key => 'lesbarer-wert']);

        $this->assertStringContainsString('lesbarer-wert', self::readStream($stream));
    }

    public function test_flags_about_secrets_stay_readable(): void {
        $stream = self::createStream();
        $this->logger($stream)->error('x', ['password_required' => true, 'hasApiKey' => false]);

        $this->assertStringContainsString('{"password_required":true,"hasApiKey":false}', self::readStream($stream));
    }

    public function test_trait_does_not_interpolate_secrets_into_the_message(): void {
        $stream = self::createStream();
        $consumer = new class {
            use ErrorLog;
        };
        $consumer::setLogger($this->logger($stream));

        $consumer::logError('Anmeldung als {user} mit {db_password} an {options}', [
            'user' => 'alice',
            'db_password' => 'geheimer-wert',
            'options' => ['apiKey' => 'zweiter-wert', 'host' => 'db1'],
        ]);
        $output = self::readStream($stream);

        $this->assertStringNotContainsString('geheimer-wert', $output);
        $this->assertStringNotContainsString('zweiter-wert', $output);
        $this->assertStringContainsString('Anmeldung als alice mit [redacted] an ', $output);
        $this->assertStringContainsString('"host":"db1"', $output);
    }

    public function test_invalid_utf8_does_not_drop_the_whole_context(): void {
        $stream = self::createStream();
        $this->logger($stream)->error('Parse failed: {rows}', ['file' => "M\xFCller.csv", 'line' => 5, 'rows' => ["\xFC", 'zwei']]);
        $output = self::readStream($stream);

        $this->assertStringContainsString('"line":5', $output);
        $this->assertStringContainsString('ller.csv', $output);
        $this->assertStringContainsString('Parse failed: ["\ufffd","zwei"]', $output);
    }
}
