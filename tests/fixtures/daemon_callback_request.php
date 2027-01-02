<?php

/*
 * Runs a callback method of BaseDaemonTrait in its own process, since it may exit.
 * Usage: php daemon_callback_request.php <base64 of the json scenario>  (base64: escapeshellarg() mangles quotes on Windows)
 *
 * Scenario keys (all optional):
 *   method      method to call (default: handleDaemonCallback)
 *   header      value of the X-API-Key header
 *   apikey      apikey url parameter
 *   test        test url parameter
 *   body        raw body of the request
 *   remote      REMOTE_ADDR (default: 127.0.0.1)
 *   coreAllows  whether the core accepts the caller in 'localhost' mode, e.g. IP whitelist on Docker (default: false)
 *   tokenValid  whether the bootstrap token is known and not expired (default: false)
 *   startedAgo  seconds since the start-up test was received, as seen by waitStarted (default: none received)
 *   launchedAgo seconds since the daemon was launched, for waitStarted (default: 0)
 *
 * Prints what the callback sends ("RETURNED:<json>" if the method returns data, "CONTINUED" if it returns nothing),
 * then "|<http status>|<last log>", then "|cache set: <key suffix>" if a value was put in the cache.
 */

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../stubs/translate.php';

$scenario = json_decode(base64_decode($argv[1] ?? ''), true) ?: [];

class jeedom {
    public static function apiAccess($apikey = '', $plugin = 'core') {
        return $apikey === 'good-key';
    }

    public static function getApiKey($plugin = 'core') {
        return 'good-key';
    }

    public static function apiModeResult($mode = 'enable') {
        return $mode === 'localhost' && ($GLOBALS['scenario']['coreAllows'] ?? false);
    }
}

class log {
    public static $last = '';

    public static function add($plugin, $level, $message) {
        self::$last = "{$level}:{$message}";
    }
}

class cacheEntry {
    private $key;

    public function __construct($key) {
        $this->key = $key;
    }

    public function getValue($default = null) {
        if (substr($this->key, -strlen('::daemon::started')) === '::daemon::started') {
            return isset($GLOBALS['scenario']['startedAgo']) ? time() - $GLOBALS['scenario']['startedAgo'] : $default;
        }
        return $GLOBALS['scenario']['tokenValid'] ?? false ? time() + 5 : $default;
    }

    public function remove() {
    }
}

class cache {
    public static $set = '';

    public static function byKey($key) {
        return new cacheEntry($key);
    }

    public static function set($key, $value, $lifetime = 0) {
        self::$set = substr($key, strlen('myplugin'));
    }
}

class myplugin {
    use Mips\JeedomTools\BaseDaemonTrait;

    protected static function getDaemonTransportArgs(): array {
        return [];
    }

    // replaces the trait method: php://input cannot be set from the command line
    private static function readDaemonRequestBody(): string {
        return $GLOBALS['scenario']['body'] ?? '';
    }

    protected static function daemonStartTimeout(): int {
        return 1;
    }

    /** Gives access to the private waiting loop of launchDaemon(), which cannot run here (exec). */
    public static function waitStarted(): string {
        return self::waitForDaemonStarted(time() - ($GLOBALS['scenario']['launchedAgo'] ?? 0)) ? 'started' : 'not started';
    }
}

$_SERVER['REMOTE_ADDR'] = $scenario['remote'] ?? '127.0.0.1';
if (isset($scenario['header'])) {
    $_SERVER['HTTP_X_API_KEY'] = $scenario['header'];
}
if (isset($scenario['apikey'])) {
    $_GET['apikey'] = $scenario['apikey'];
}
if (isset($scenario['test'])) {
    $_GET['test'] = $scenario['test'];
}

register_shutdown_function(function () {
    echo '|' . var_export(http_response_code(), true) . '|' . log::$last . (cache::$set !== '' ? '|cache set: ' . cache::$set : '');
});

$method = $scenario['method'] ?? 'handleDaemonCallback';
$result = myplugin::$method();
echo $result === null ? 'CONTINUED' : (is_string($result) ? $result : 'RETURNED:' . json_encode($result));
