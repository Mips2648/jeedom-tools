<?php

namespace {
    require_once __DIR__ . '/stubs/translate.php';

    if (!class_exists('jeedom')) {
        /** Minimal stub of the Jeedom core class used by BaseDaemonTrait. */
        class jeedom {
            /** @var array<string, string> plugin id => API key */
            public static $apiKeys = [];

            /** @var string tmp folder of the plugin */
            public static $tmpFolder = '';

            public static function apiAccess($apikey = '', $plugin = 'core') {
                return isset(self::$apiKeys[$plugin]) && $apikey === self::$apiKeys[$plugin];
            }

            public static function getTmpFolder($plugin = '') {
                return self::$tmpFolder;
            }
        }
    }
    if (!class_exists('log')) {
        class log {
            public static $messages = [];

            public static function add($plugin, $level, $message, $logicalId = '') {
                self::$messages[] = "{$level}:{$message}";
            }
        }
    }
    if (!class_exists('network')) {
        class network {
            public static $calls = [];

            public static function getNetworkAccess($mode = 'auto', $protocol = '') {
                self::$calls[] = [$mode, $protocol];
                return 'http://127.0.0.1:80';
            }
        }
    }
    if (!class_exists('system')) {
        class system {
            public static function getCmdSudo() {
                return '';
            }
        }
    }
}

namespace Mips\Tests {

    use Mips\JeedomTools\BaseDaemonTrait;
    use PHPUnit\Framework\TestCase;

    class myplugin {
        use BaseDaemonTrait;

        protected static function getDaemonTransportArgs(): array {
            return [];
        }

        protected static function daemonStopTimeout(): int {
            return 1;
        }

        /** Gives access to the private method that builds the callback URL. */
        public static function callbackUrl(string $callback): string {
            return self::getDaemonCallbackUrl($callback);
        }
    }

    class BaseDaemonTraitTest extends TestCase {

        private array $server;
        private array $get;
        private array $post;

        protected function setUp(): void {
            $this->server = $_SERVER;
            $this->get = $_GET;
            $this->post = $_POST;
            unset($_SERVER['HTTP_X_API_KEY']);
            $_GET = [];
            $_POST = [];
            \jeedom::$apiKeys = [myplugin::class => 'good-key'];
            \jeedom::$tmpFolder = sys_get_temp_dir() . '/jeedom-tools-test-' . getmypid();
            @mkdir(\jeedom::$tmpFolder);
            @unlink(\jeedom::$tmpFolder . '/daemon.pid');
            \log::$messages = [];
        }

        protected function tearDown(): void {
            $_SERVER = $this->server;
            $_GET = $this->get;
            $_POST = $this->post;
            @unlink(\jeedom::$tmpFolder . '/daemon.pid');
            @rmdir(\jeedom::$tmpFolder);
        }

        // launchDaemon(): callback URL

        public function testCallbackPathIsTurnedIntoLocalUrl() {
            \network::$calls = [];
            $this->assertSame('http://127.0.0.1:80/plugins/Mips\\Tests\\myplugin/core/php/jeeMyPlugin.php', myplugin::callbackUrl('core/php/jeeMyPlugin.php'));
            $this->assertSame([['internal', 'proto:127.0.0.1:port:comp']], \network::$calls);
        }

        public function testLeadingSlashOfCallbackPathIsIgnored() {
            $this->assertSame('http://127.0.0.1:80/plugins/Mips\\Tests\\myplugin/core/php/jeeMyPlugin.php', myplugin::callbackUrl('/core/php/jeeMyPlugin.php'));
        }

        public function testFullCallbackUrlIsKept() {
            \network::$calls = [];
            $url = 'http://127.0.0.1:80/plugins/myplugin/core/php/jeeMyPlugin.php';
            $this->assertSame($url, myplugin::callbackUrl($url));
            $this->assertSame('HTTPS://example.com/cb.php', myplugin::callbackUrl('HTTPS://example.com/cb.php'));
            $this->assertSame([], \network::$calls);
        }

        // isDaemonRunning() and stopDaemon()

        private function pidFile(): string {
            return \jeedom::$tmpFolder . '/daemon.pid';
        }

        private function requirePosix(): void {
            if (!function_exists('posix_getsid') || DIRECTORY_SEPARATOR === '\\') {
                $this->markTestSkipped('needs the posix extension and a Unix system');
            }
        }

        /** Starts a detached process (not a child of this one, so that it does not stay a zombie) and returns its pid. */
        private function startProcess(string $shellCommand): int {
            return (int) trim((string) shell_exec($shellCommand . ' > /dev/null 2>&1 & echo $!'));
        }

        /**
         * Whether the process still runs. A process that has ended can stay a zombie, still known to posix_getsid(),
         * when the PID 1 of the container does not reap orphans (as in the CI): it counts as ended.
         */
        private function isRunning(int $pid): bool {
            if (@posix_getsid($pid) === false) {
                return false;
            }
            $stat = (string) @file_get_contents("/proc/{$pid}/stat");
            $end = strrpos($stat, ')');
            return $end === false || substr($stat, $end + 2, 1) !== 'Z';
        }

        public function testNotRunningWithoutPidFile() {
            $this->assertFalse(myplugin::isDaemonRunning());
        }

        public function testRunningWithLivePid() {
            $this->requirePosix();
            file_put_contents($this->pidFile(), getmypid());
            $this->assertTrue(myplugin::isDaemonRunning());
            $this->assertFileExists($this->pidFile());
        }

        public function testStalePidFileIsRemoved() {
            $this->requirePosix();
            $pid = $this->startProcess('true');
            usleep(200000); // let it end
            file_put_contents($this->pidFile(), $pid);
            $this->assertFalse(myplugin::isDaemonRunning());
            $this->assertFileDoesNotExist($this->pidFile());
        }

        public function testStopWithoutPidFileDoesNothing() {
            myplugin::stopDaemon();
            $this->assertSame([], \log::$messages);
        }

        public function testStopEndsDaemonWithSigterm() {
            $this->requirePosix();
            $pid = $this->startProcess('sleep 30');
            file_put_contents($this->pidFile(), $pid);

            myplugin::stopDaemon();

            $this->assertFalse($this->isRunning($pid));
            $this->assertFileDoesNotExist($this->pidFile());
            $this->assertSame(['info:Arrêt du démon'], \log::$messages);
        }

        public function testStopKillsDaemonIgnoringSigterm() {
            $this->requirePosix();
            $pid = $this->startProcess("sh -c 'trap \"\" TERM; sleep 30'");
            usleep(200000); // let the trap be set
            file_put_contents($this->pidFile(), $pid);

            myplugin::stopDaemon();
            usleep(200000);

            $this->assertFalse($this->isRunning($pid));
            $this->assertFileDoesNotExist($this->pidFile());
            $this->assertSame(['info:Arrêt du démon', "warning:Le démon ne s'est pas arrêté, arrêt forcé"], \log::$messages);
        }

        public function testApiKeyFromHeader() {
            $_SERVER['HTTP_X_API_KEY'] = 'header-key';
            $this->assertSame('header-key', myplugin::getDaemonRequestApiKey());
        }

        public function testApiKeyFromUrl() {
            $_GET['apikey'] = 'url-key';
            $this->assertSame('url-key', myplugin::getDaemonRequestApiKey());
        }

        public function testApiKeyFromPostParameter() {
            $_POST['apikey'] = 'post-key';
            $this->assertSame('post-key', myplugin::getDaemonRequestApiKey());
        }

        public function testHeaderTakesPrecedenceOverUrl() {
            $_SERVER['HTTP_X_API_KEY'] = 'header-key';
            $_GET['apikey'] = 'url-key';
            $this->assertSame('header-key', myplugin::getDaemonRequestApiKey());
        }

        public function testEmptyHeaderFallsBackToUrl() {
            $_SERVER['HTTP_X_API_KEY'] = '';
            $_GET['apikey'] = 'url-key';
            $this->assertSame('url-key', myplugin::getDaemonRequestApiKey());
        }

        public function testNoApiKey() {
            $this->assertSame('', myplugin::getDaemonRequestApiKey());
        }

        public function testNonStringParameterIsIgnored() {
            $_GET['apikey'] = ['array-key'];
            $this->assertSame('', myplugin::getDaemonRequestApiKey());
        }

        public function testAuthorizedWithHeader() {
            $_SERVER['HTTP_X_API_KEY'] = 'good-key';
            $this->assertTrue(myplugin::isDaemonRequestAuthorized());
        }

        public function testAuthorizedWithUrl() {
            $_GET['apikey'] = 'good-key';
            $this->assertTrue(myplugin::isDaemonRequestAuthorized());
        }

        public function testRefusedWithWrongKey() {
            $_SERVER['HTTP_X_API_KEY'] = 'wrong-key';
            $this->assertFalse(myplugin::isDaemonRequestAuthorized());
        }

        public function testRefusedWithoutKey() {
            $this->assertFalse(myplugin::isDaemonRequestAuthorized());
        }

        public function testWrongHeaderIsNotRescuedByGoodUrl() {
            $_SERVER['HTTP_X_API_KEY'] = 'wrong-key';
            $_GET['apikey'] = 'good-key';
            $this->assertFalse(myplugin::isDaemonRequestAuthorized());
        }

        /** The callback methods may exit: run them in a separate process, see fixtures/daemon_callback_request.php. */
        private function runCallback(array $scenario): string {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/daemon_callback_request.php')
                . ' ' . escapeshellarg(base64_encode(json_encode($scenario)));
            exec($cmd, $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));
            return implode("\n", $output);
        }

        private const UNAUTHORIZED = 'Unauthorized|401|warning:Requête du démon refusée : clé API absente ou invalide';

        // denyUnauthorizedDaemonRequest()

        public function testDenyLetsAuthorizedHeaderRequestThrough() {
            $this->assertSame('CONTINUED|false|', $this->runCallback(['method' => 'denyUnauthorizedDaemonRequest', 'header' => 'good-key']));
        }

        public function testDenyLetsAuthorizedUrlRequestThrough() {
            $this->assertSame('CONTINUED|false|', $this->runCallback(['method' => 'denyUnauthorizedDaemonRequest', 'apikey' => 'good-key']));
        }

        public function testDenyStopsWithoutKey() {
            $this->assertSame(self::UNAUTHORIZED, $this->runCallback(['method' => 'denyUnauthorizedDaemonRequest']));
        }

        public function testDenyStopsWithWrongKey() {
            $this->assertSame(self::UNAUTHORIZED, $this->runCallback(['method' => 'denyUnauthorizedDaemonRequest', 'header' => 'wrong-key']));
        }

        // handleDaemonTestRequest()

        public function testTestRequestIsAnswered() {
            $this->assertSame('OK|false|debug:Test from daemon|cache set: ::daemon::started', $this->runCallback(['method' => 'handleDaemonTestRequest', 'test' => '1']));
        }

        public function testNonTestRequestContinues() {
            $this->assertSame('CONTINUED|false|', $this->runCallback(['method' => 'handleDaemonTestRequest']));
        }

        public function testEmptyTestParameterContinues() {
            $this->assertSame('CONTINUED|false|', $this->runCallback(['method' => 'handleDaemonTestRequest', 'test' => '']));
        }

        // launchDaemon(): waiting for the start-up test (the launch itself runs exec, not testable here)

        public function testWaitSucceedsWhenTestReceivedAfterLaunch() {
            $this->assertSame('started|false|', $this->runCallback(['method' => 'waitStarted', 'launchedAgo' => 2, 'startedAgo' => 1]));
        }

        public function testWaitFailsWithoutTest() {
            $this->assertSame('not started|false|', $this->runCallback(['method' => 'waitStarted']));
        }

        public function testWaitIgnoresTestOfPreviousLaunch() {
            $this->assertSame('not started|false|', $this->runCallback(['method' => 'waitStarted', 'launchedAgo' => 5, 'startedAgo' => 30]));
        }

        // handleDaemonCallback()

        public function testCallbackReturnsData() {
            $this->assertSame('RETURNED:{"temp":21.5,"on":true}|false|', $this->runCallback(['header' => 'good-key', 'body' => '{"temp": 21.5, "on": true}']));
        }

        public function testCallbackReturnsDataWithUrlKey() {
            $this->assertSame('RETURNED:{"temp":21.5}|false|', $this->runCallback(['apikey' => 'good-key', 'body' => '{"temp": 21.5}']));
        }

        public function testCallbackAnswersTest() {
            $this->assertSame('OK|false|debug:Test from daemon|cache set: ::daemon::started', $this->runCallback(['header' => 'good-key', 'test' => '1']));
        }

        public function testCallbackChecksKeyBeforeTest() {
            $this->assertSame(self::UNAUTHORIZED, $this->runCallback(['test' => '1']));
        }

        public function testCallbackRefusesDataWithoutKey() {
            $this->assertSame(self::UNAUTHORIZED, $this->runCallback(['body' => '{"temp": 21.5}']));
        }

        public function testCallbackRefusesInvalidBody() {
            $this->assertSame("Bad Request|400|warning:Requête du démon refusée : le contenu n'est pas un JSON valide", $this->runCallback(['header' => 'good-key', 'body' => 'not json']));
        }

        public function testCallbackRefusesEmptyBody() {
            $this->assertSame("Bad Request|400|warning:Requête du démon refusée : le contenu n'est pas un JSON valide", $this->runCallback(['header' => 'good-key']));
        }

        public function testCallbackAnswersBootstrapBeforeKeyCheck() {
            // no API key: the bootstrap must be answered, not refused with 401
            $this->assertSame('{"apikey":"good-key"}|false|', $this->runCallback(['body' => '{"bootstrap_token": "abc"}', 'tokenValid' => true]));
        }

        public function testCallbackRefusesInvalidBootstrapToken() {
            $this->assertSame('{"error":"invalid token"}|403|warning:Bootstrap du démon refusé : jeton inconnu, déjà utilisé ou expiré', $this->runCallback(['body' => '{"bootstrap_token": "abc"}']));
        }

        public function testCallbackAnswersBootstrapAllowedByTheCore() {
            // on Docker the daemon calls with the address of the host or of the gateway: the core checks its IP whitelist
            $this->assertSame('{"apikey":"good-key"}|false|', $this->runCallback(['body' => '{"bootstrap_token": "abc"}', 'remote' => '192.168.1.10', 'coreAllows' => true, 'tokenValid' => true]));
        }

        public function testCallbackChecksTokenOfBootstrapAllowedByTheCore() {
            $this->assertSame('{"error":"invalid token"}|403|warning:Bootstrap du démon refusé : jeton inconnu, déjà utilisé ou expiré', $this->runCallback(['body' => '{"bootstrap_token": "abc"}', 'remote' => '192.168.1.10', 'coreAllows' => true]));
        }

        public function testCallbackAnswersIpv6LocalBootstrap() {
            $this->assertSame('{"apikey":"good-key"}|false|', $this->runCallback(['body' => '{"bootstrap_token": "abc"}', 'remote' => '::1', 'tokenValid' => true]));
        }

        public function testCallbackRefusesNonLocalBootstrap() {
            $this->assertSame('{"error":"forbidden"}|403|warning:Bootstrap du démon refusé : appel non local (192.168.1.10)', $this->runCallback(['body' => '{"bootstrap_token": "abc"}', 'remote' => '192.168.1.10', 'tokenValid' => true]));
        }
    }
}
