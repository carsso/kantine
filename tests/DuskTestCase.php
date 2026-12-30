<?php

namespace Tests;

use App\Models\User;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Support\Collection;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase as BaseTestCase;
use PHPUnit\Framework\Attributes\BeforeClass;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Drives a real browser against the built assets (ASSET_URL= npm run build).
 *
 * The suite starts its own web and Reverb servers on its own SQLite file, through environment
 * variables only: the .env file and the development database are never touched.
 */
abstract class DuskTestCase extends BaseTestCase
{
    use CreatesApplication;

    private static ?Process $server = null;

    private static ?Process $reverb = null;

    private static string $serverUrl;

    private static string $chromeDriverUrl;

    /** @var array<int, string> */
    private array $consoleErrors = [];

    #[BeforeClass]
    public static function startServerAndDriver(): void
    {
        self::startServer();

        $driver = getenv('CHROMEWEBDRIVER') ? getenv('CHROMEWEBDRIVER').'/chromedriver' : (new ExecutableFinder)->find('chromedriver');
        if (! $driver) {
            throw new RuntimeException('chromedriver not found: install it, or set CHROMEWEBDRIVER to its directory.');
        }
        $port = self::freePort();
        self::$chromeDriverUrl = 'http://127.0.0.1:'.$port;
        static::useChromedriver($driver);
        static::startChromeDriver(['--port='.$port]);
        self::waitForPort($port);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Browser::$waitSeconds = 10;

        // A cached configuration ignores the environment and would point to the real database
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== self::databasePath()) {
            throw new RuntimeException('The browser tests only run on their own database, try "php artisan config:clear".');
        }
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    /**
     * Reading the console empties it, so keep its errors for assertPostConditions().
     *
     * @param  Collection<int, Browser>  $browsers
     */
    protected function storeConsoleLogsFor($browsers): void
    {
        foreach ($browsers as $browser) {
            foreach ($browser->driver->manage()->getLog('browser') as $log) {
                $isOurs = $log['source'] === 'javascript' || str_starts_with($log['message'], self::$serverUrl);
                if ($log['level'] === 'SEVERE' && $isOurs) {
                    $this->consoleErrors[] = $log['message'];
                }
            }
        }
    }

    /**
     * A page that throws in the console fails its test, even when it looks fine.
     */
    protected function assertPostConditions(): void
    {
        $this->assertSame([], $this->consoleErrors, 'The browser console has errors');
    }

    protected function tearDown(): void
    {
        // No cookie nor local storage is shared between tests
        static::closeAll();

        parent::tearDown();
    }

    protected function baseUrl(): string
    {
        return self::$serverUrl;
    }

    protected function driver(): RemoteWebDriver
    {
        $options = (new ChromeOptions)->addArguments(array_filter([
            '--window-size=1920,1080',
            '--disable-search-engine-choice-screen',
            '--disable-smooth-scrolling',
            '--lang=fr',
            '--no-sandbox',
            // Nothing but the test server is reachable
            '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1',
            $this->hasHeadlessDisabled() ? null : '--headless=new',
        ]));

        return RemoteWebDriver::create(
            self::$chromeDriverUrl,
            DesiredCapabilities::chrome()
                ->setCapability(ChromeOptions::CAPABILITY, $options)
                ->setCapability('goog:loggingPrefs', ['browser' => 'ALL'])
        );
    }

    /**
     * Log in through the form, as a user would.
     */
    protected function signIn(Browser $browser, User $user): Browser
    {
        return $browser->visit('/login')
            ->type('email', $user->email)
            ->type('password', 'password')
            ->press('Connexion')
            ->waitUntilMissing('#password');
    }

    private static function startServer(): void
    {
        if (self::$server?->isRunning()) {
            return;
        }

        $root = dirname(__DIR__);
        $manifest = json_decode((string) @file_get_contents($root.'/public/build/manifest.json'), true);
        $css = (string) @file_get_contents($root.'/public/build/'.($manifest['resources/scss/app.scss']['file'] ?? ''));
        // An ASSET_URL is baked into the build and would send the browser to another host
        if (! str_contains($css, 'url(/build/')) {
            throw new RuntimeException('The browser tests need assets built without ASSET_URL, run "ASSET_URL= npm run build".');
        }

        $port = self::freePort();
        self::$serverUrl = 'http://127.0.0.1:'.$port;
        $reverbPort = (string) self::freePort();
        touch(self::databasePath());

        $environment = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_URL' => self::$serverUrl,
            'ASSET_URL' => '',
            'BCRYPT_ROUNDS' => '4',
            'BROADCAST_CONNECTION' => 'reverb',
            'CACHE_DRIVER' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => self::databasePath(),
            'DISCORD_NOTIFICATIONS_ENABLED' => 'false',
            'IP_ALLOW_LIST' => '',
            'LOG_CHANNEL' => 'stderr',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'REVERB_APP_ID' => 'browser-tests',
            'REVERB_APP_KEY' => 'browser-tests',
            'REVERB_APP_SECRET' => 'browser-tests',
            'REVERB_HOST' => '127.0.0.1',
            'REVERB_PORT' => $reverbPort,
            'REVERB_SCALING_ENABLED' => 'false',
            'REVERB_SCHEME' => 'http',
            'REVERB_SERVER_HOST' => '127.0.0.1',
            'REVERB_SERVER_PORT' => $reverbPort,
            'SESSION_DOMAIN' => '',
            'SESSION_DRIVER' => 'cookie',
            'SESSION_SECURE_COOKIE' => 'false',
            'SLACK_NOTIFICATIONS_ENABLED' => 'false',
            'VITE_REVERB_APP_KEY' => 'browser-tests',
            'VITE_REVERB_HOST' => '127.0.0.1',
            'VITE_REVERB_PORT' => $reverbPort,
            'VITE_REVERB_SCHEME' => 'http',
        ];
        foreach ($environment as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        self::$server = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, $root.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
            $root.'/public',
            $environment + ['PHP_CLI_SERVER_WORKERS' => '4'],
            timeout: null,
        );
        self::$server->disableOutput()->start();
        self::$reverb = new Process([PHP_BINARY, 'artisan', 'reverb:start'], $root, $environment, timeout: null);
        self::$reverb->disableOutput()->start();
        self::waitForPort($port);
        self::waitForPort((int) $reverbPort);
    }

    private static function databasePath(): string
    {
        return dirname(__DIR__).'/tests/Browser/database.sqlite';
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private static function waitForPort(int $port): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if ($socket = @fsockopen('127.0.0.1', $port)) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException('Nothing answers on port '.$port);
    }
}
