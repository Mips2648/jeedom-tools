<?php

namespace {
    if (!class_exists('jeedom')) {
        /** Minimal stub of the Jeedom core class used by DaemonBootstrapTrait. */
        class jeedom {
            /** @var array<string, string> plugin id => API key */
            public static $apiKeys = [];

            public static function apiAccess($apikey = '', $plugin = 'core') {
                return isset(self::$apiKeys[$plugin]) && $apikey === self::$apiKeys[$plugin];
            }
        }
    }
}

namespace Mips\Tests {

    use Mips\JeedomTools\DaemonBootstrapTrait;
    use PHPUnit\Framework\TestCase;

    class myplugin {
        use DaemonBootstrapTrait;

        protected static function getDaemonTransportArgs(): array {
            return [];
        }
    }

    class DaemonBootstrapTraitTest extends TestCase {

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
        }

        protected function tearDown(): void {
            $_SERVER = $this->server;
            $_GET = $this->get;
            $_POST = $this->post;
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

        /** denyUnauthorizedDaemonRequest() may exit: run it in a separate process. */
        private function runDeny(string $headerKey, string $urlKey): string {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/deny_unauthorized_daemon_request.php')
                . ' ' . escapeshellarg($headerKey) . ' ' . escapeshellarg($urlKey);
            exec($cmd, $output, $code);
            $this->assertSame(0, $code, implode("\n", $output));
            return implode("\n", $output);
        }

        public function testDenyLetsAuthorizedHeaderRequestThrough() {
            $this->assertSame('CONTINUED|false|', $this->runDeny('good-key', ''));
        }

        public function testDenyLetsAuthorizedUrlRequestThrough() {
            $this->assertSame('CONTINUED|false|', $this->runDeny('', 'good-key'));
        }

        public function testDenyStopsWithoutKey() {
            $this->assertSame('Unauthorized|401|warning:Daemon request refused: missing or invalid API key', $this->runDeny('', ''));
        }

        public function testDenyStopsWithWrongKey() {
            $this->assertSame('Unauthorized|401|warning:Daemon request refused: missing or invalid API key', $this->runDeny('wrong-key', ''));
        }
    }
}
