<?php
/*
 * Created on   : Fri Jul 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ErrorToolkitServiceProviderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Laravel;

use ERRORToolkit\Laravel\ErrorToolkitServiceProvider;
use ERRORToolkit\LoggerRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Psr\Log\{LoggerInterface, NullLogger};

class ErrorToolkitServiceProviderTest extends TestCase {
    private NullLogger $defaultLogger;
    private NullLogger $channelLogger;

    protected function setUp(): void {
        LoggerRegistry::resetLogger();
        $this->defaultLogger = new NullLogger;
        $this->channelLogger = new NullLogger;
    }

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
        Container::setInstance(null); // drop the global container set by makeApp()
    }

    private function makeApp(?string $channel): Application {
        $config = new class($channel) {
            /** @var array<string, mixed> */
            private array $values;

            public function __construct(?string $channel) {
                $this->values = ['error-toolkit.channel' => $channel];
            }

            public function get(string $key, mixed $default = null): mixed {
                return $this->values[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void {
                $this->values[$key] = $value;
            }
        };

        $logManager = new class($this->defaultLogger, $this->channelLogger) implements LoggerInterface {
            use \Psr\Log\LoggerTrait;

            public function __construct(private LoggerInterface $default, private LoggerInterface $channelLogger) {}

            public function channel(string $name): LoggerInterface {
                return $this->channelLogger;
            }

            public function log($level, \Stringable|string $message, array $context = []): void {
                $this->default->log($level, $message, $context);
            }
        };

        $app = $this->createMock(Application::class);
        $app->method('make')->willReturnCallback(fn (string $abstract) => match ($abstract) {
            'config' => $config,
            'log' => $logManager,
            default => null,
        });
        $app->method('bound')->willReturnCallback(fn (string $abstract) => in_array($abstract, ['config', 'log'], true));
        $app->method('basePath')->willReturnCallback(fn ($path = '') => '/tmp/app/' . $path);

        // The resolver resolves against the CURRENT global container
        // (Container::getInstance()), exactly as Laravel wires it — so the test
        // registers this app as that global instance.
        Container::setInstance($app);

        return $app;
    }

    private function bootProvider(?string $channel): LoggerInterface {
        $provider = new ErrorToolkitServiceProvider($this->makeApp($channel));
        $provider->register();
        $provider->boot();

        $resolved = LoggerRegistry::getLogger();
        $this->assertNotNull($resolved, 'Provider must register a working lazy resolver');

        return $resolved;
    }

    public function test_boot_binds_default_log_manager_to_registry(): void {
        $resolved = $this->bootProvider(null);

        // Without a configured channel the log manager itself is used.
        $resolved->info('ping');
        $this->assertFalse(LoggerRegistry::getLogger() === $this->channelLogger);
    }

    public function test_boot_respects_configured_channel(): void {
        $resolved = $this->bootProvider('toolkit');

        $this->assertSame($this->channelLogger, $resolved);
    }

    public function test_boot_on_new_app_instance_discards_stale_cached_logger(): void {
        $first = new ErrorToolkitServiceProvider($this->makeApp(null));
        $first->register();
        $first->boot();
        $staleLogger = LoggerRegistry::getLogger(); // statically cached for app #1

        // A second app instance in the same PHP process (next feature test,
        // Octane worker) boots the provider again — the logger cached for the
        // dead first app must not survive.
        $second = new ErrorToolkitServiceProvider($this->makeApp(null));
        $second->register();
        $second->boot();

        $fresh = LoggerRegistry::getLogger();
        $this->assertNotNull($fresh);
        $this->assertNotSame($staleLogger, $fresh, 'boot() must invalidate the logger cached for a previous app instance');
    }

    /** Paket-Provider booten vor denen der Anwendung: Was deren register() setzt, gilt weiter. */
    public function test_boot_keeps_a_logger_set_while_the_app_registers_its_providers(): void {
        $provider = new ErrorToolkitServiceProvider($this->makeApp(null));
        $provider->register();
        $explicit = new NullLogger;
        LoggerRegistry::setLogger($explicit);
        $provider->boot();

        $this->assertSame($explicit, LoggerRegistry::getLogger());
    }

    /** Ein Logger der vorigen App hängt an deren Container; die neue beginnt ohne ihn. */
    public function test_a_new_app_instance_drops_the_logger_set_for_the_previous_one(): void {
        $firstApp = $this->makeApp(null);
        $first = new ErrorToolkitServiceProvider($firstApp);
        $first->register();
        $first->boot();
        $stale = new NullLogger;
        LoggerRegistry::setLogger($stale);

        // Dieselbe App noch einmal ist keine neue
        $again = new ErrorToolkitServiceProvider($firstApp);
        $again->register();
        $again->boot();
        $this->assertSame($stale, LoggerRegistry::getLogger());

        $second = new ErrorToolkitServiceProvider($this->makeApp(null));
        $second->register();
        $this->assertNotNull(LoggerRegistry::getLogger(), 'Schon beim Registrieren wird über den aktuellen Container aufgelöst');
        $this->assertNotSame($stale, LoggerRegistry::getLogger());
        $second->boot();
        $this->assertNotSame($stale, LoggerRegistry::getLogger());
    }

    public function test_explicitly_set_logger_wins_over_bridge(): void {
        $explicit = new NullLogger;

        $provider = new ErrorToolkitServiceProvider($this->makeApp(null));
        $provider->register();
        $provider->boot();

        LoggerRegistry::setLogger($explicit);

        $this->assertSame($explicit, LoggerRegistry::getLogger());
    }
}
