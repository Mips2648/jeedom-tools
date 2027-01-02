<?php

namespace Mips\JeedomTools;

use cache;
use jeedom;
use log;
use message;
use network;
use system;

/**
 * Base of the daemon traits (TcpSocketDaemonTrait, UnixSocketDaemonTrait): everything that does not
 * depend on the transport. The plugin does not use it directly; it comes with either daemon trait.
 *
 *  - Life cycle, for deamon_start(), deamon_info() and deamon_stop():
 *    launchDaemon() starts the daemon without secrets on its command line and waits until it has started,
 *    isDaemonRunning() tells whether it runs, stopDaemon() stops it.
 *  - Callback, for the PHP file that the daemon calls:
 *    handleDaemonCallback() answers the bootstrap and the start-up test, checks the API key
 *    and returns the data sent by the daemon.
 *  - Bootstrap: the daemon is started with a one-time token, which it exchanges for its configuration
 *    (apikey, user, password...) with the callback.
 *
 * The using trait provides the transport specific arguments (getDaemonTransportArgs) and its own sendToDaemon().
 *
 * The plugin class can override (optional): getDaemonBootstrapData(), daemonBootstrapTtl(),
 * daemonStartTimeout(), daemonStopTimeout().
 */
trait BaseDaemonTrait {

    // ---------------------------------------------------------------------------------------------
    // To provide (transport trait) or to override (plugin class)
    // ---------------------------------------------------------------------------------------------

    /**
     * Arguments specific to the transport, e.g. ['--socket' => '/path/daemon.sock']
     * or ['--socketport' => 12345]. Must not contain secrets.
     */
    abstract protected static function getDaemonTransportArgs(): array;

    /**
     * Extra configuration (user, password...) handed to the daemon through the bootstrap.
     * Returns nothing by default: override it in the plugin class if the daemon needs secrets.
     * The 'apikey' key is always added by the trait.
     */
    protected static function getDaemonBootstrapData(): array {
        return [];
    }

    /** Validity of the bootstrap token, in seconds. Override it in the plugin class if needed. */
    protected static function daemonBootstrapTtl(): int {
        return 5;
    }

    /**
     * How long, in seconds, launchDaemon() waits for the start-up test of the daemon.
     * Override it in the plugin class if the daemon needs more time to start.
     */
    protected static function daemonStartTimeout(): int {
        return 10;
    }

    /**
     * How long, in seconds, stopDaemon() lets the daemon stop by itself (and run its on_stop)
     * before killing it. Override it in the plugin class if the daemon needs more time to stop.
     */
    protected static function daemonStopTimeout(): int {
        return 5;
    }

    // ---------------------------------------------------------------------------------------------
    // Life cycle: deamon_start(), deamon_info(), deamon_stop()
    // ---------------------------------------------------------------------------------------------

    /**
     * Starts the daemon: only non-sensitive arguments and the token go on the command line,
     * then waits until the daemon has started, i.e. until its start-up test reaches the callback
     * (see handleDaemonTestRequest()), at most daemonStartTimeout() seconds.
     *
     * The start-up test is sent by the daemon once it has its configuration, after the bootstrap:
     * it proves that the bootstrap succeeded, that the API key is right and that the callback answers.
     * Waiting for the pid file instead would not: the daemon writes it before the bootstrap.
     *
     * Works for a daemon written in any language, as long as it implements the bootstrap exchange.
     *
     * @param string $interpreter command that runs the script, inserted as is, so it can hold options
     *                            (e.g. system::getCmdPython3(__CLASS__) when the venv is managed by the Jeedom core,
     *                            self::PYTHON_PATH for a venv managed by the plugin, 'node', 'python3 -u')
     * @param string $script      path of the daemon script, escaped with escapeshellarg()
     * @param string $callback    path of the callback file in the plugin folder, e.g. 'core/php/jeeMyPlugin.php':
     *                            the URL is built on 127.0.0.1 (on Docker, on the internal address of Jeedom).
     *                            A full URL (http:// or https://) is used as is.
     * @param float  $cycle       how often, in seconds, the daemon sends its pending data to the callback (--cycle)
     * @param array  $extraArgs   additional NON sensitive arguments, e.g. ['--maxchangespercycle' => 1000];
     *                            ['--apikeytransport' => 'url'] makes jeedomdaemon v3 send the API key in the url
     *                            as before, which is not recommended (it ends up in the web server access logs)
     * @return bool true once the daemon has started; false if it did not within daemonStartTimeout(),
     *              after logging an error (and a message 'unableStartDeamon' in the message center)
     */
    public static function launchDaemon(string $interpreter, string $script, string $callback, float $cycle = 0.5, array $extraArgs = []): bool {
        $args = array_merge(
            ['--loglevel' => log::convertLogLevel(log::getLogLevel(__CLASS__))],
            static::getDaemonTransportArgs(),
            [
                '--callback' => self::getDaemonCallbackUrl($callback),
                '--cycle'    => var_export($cycle, true), // not (string): on PHP 7.4 it follows the locale (0,5)
                '--token'    => self::createDaemonBootstrapToken(),
                '--pid'      => self::getDaemonPidFile(),
            ],
            $extraArgs
        );

        $cmd = $interpreter . ' ' . escapeshellarg($script);
        foreach ($args as $name => $value) {
            $cmd .= ' ' . $name . ' ' . escapeshellarg((string) $value);
        }

        log::add(__CLASS__, 'info', __('Lancement du démon', __FILE__));
        cache::byKey(self::daemonStartedCacheKey())->remove();
        $launchedAt = time();
        exec($cmd . ' >> ' . escapeshellarg(log::getPathToLog(__CLASS__ . '_daemon')) . ' 2>&1 &');

        if (!self::waitForDaemonStarted($launchedAt)) {
            log::add(__CLASS__, 'error', __('Impossible de lancer le démon, consultez le log', __FILE__) . ' ' . __CLASS__ . '_daemon', 'unableStartDeamon');
            return false;
        }
        message::removeAll(__CLASS__, 'unableStartDeamon');
        log::add(__CLASS__, 'info', __('Démon démarré', __FILE__));
        return true;
    }

    /**
     * URL of the plugin callback, on 127.0.0.1: the daemon runs on the same machine, and the bootstrap
     * only accepts local calls. On Docker, the core uses the internal address of Jeedom instead.
     * A full URL is returned as is.
     */
    private static function getDaemonCallbackUrl(string $callback): string {
        if (preg_match('#^https?://#i', $callback)) {
            return $callback;
        }
        return network::getNetworkAccess('internal', 'proto:127.0.0.1:port:comp') . '/plugins/' . __CLASS__ . '/' . ltrim($callback, '/');
    }

    /** Waits, at most daemonStartTimeout() seconds, for a start-up test received since $since. */
    private static function waitForDaemonStarted(int $since): bool {
        $deadline = microtime(true) + static::daemonStartTimeout();
        do {
            if ((int) cache::byKey(self::daemonStartedCacheKey())->getValue(0) >= $since) {
                return true;
            }
            usleep(250000);
        } while (microtime(true) < $deadline);
        return (int) cache::byKey(self::daemonStartedCacheKey())->getValue(0) >= $since;
    }

    /**
     * Whether the daemon process is running, according to its pid file: for the 'state' of deamon_info().
     * A pid file left by a daemon that is no longer running is removed.
     */
    public static function isDaemonRunning(): bool {
        $pid = self::readDaemonPid();
        if (self::isProcessAlive($pid)) {
            return true;
        }
        self::removeDaemonPidFile();
        return false;
    }

    /**
     * Stops the daemon, for deamon_stop(): sends SIGTERM, so that the daemon stops by itself
     * (jeedomdaemon then calls on_stop), waits at most daemonStopTimeout() seconds, then kills it
     * with SIGKILL if it is still running, and removes the pid file. Does nothing if there is no pid file.
     */
    public static function stopDaemon(): void {
        $pid = self::readDaemonPid();
        if ($pid <= 0) {
            self::removeDaemonPidFile();
            return;
        }
        log::add(__CLASS__, 'info', __('Arrêt du démon', __FILE__));
        self::signalProcess($pid, 15); // SIGTERM: the daemon stops by itself and can run on_stop

        $deadline = microtime(true) + static::daemonStopTimeout();
        while (self::isProcessAlive($pid) && microtime(true) < $deadline) {
            usleep(100000);
        }
        if (self::isProcessAlive($pid)) {
            log::add(__CLASS__, 'warning', __("Le démon ne s'est pas arrêté, arrêt forcé", __FILE__));
            self::signalProcess($pid, 9); // SIGKILL
        }
        self::removeDaemonPidFile();
    }

    /** Pid file of the daemon: given to the daemon by launchDaemon(), which writes it at start-up and removes it when it stops. */
    private static function getDaemonPidFile(): string {
        return jeedom::getTmpFolder(__CLASS__) . '/daemon.pid';
    }

    /** Pid written by the daemon, or 0 if there is no pid file. */
    private static function readDaemonPid(): int {
        $pidFile = self::getDaemonPidFile();
        return file_exists($pidFile) ? (int) trim((string) file_get_contents($pidFile)) : 0;
    }

    private static function removeDaemonPidFile(): void {
        $pidFile = self::getDaemonPidFile();
        if (file_exists($pidFile) && !@unlink($pidFile)) {
            exec(system::getCmdSudo() . 'rm -f ' . escapeshellarg($pidFile));
        }
    }

    /**
     * Whether the process exists and is not a zombie. A zombie, a process that has ended but that its parent
     * has not reaped yet, still answers posix_getsid(); it happens in containers whose PID 1 does not reap orphans.
     */
    private static function isProcessAlive(int $pid): bool {
        if ($pid <= 0 || @posix_getsid($pid) === false) {
            return false;
        }
        $stat = @file_get_contents("/proc/{$pid}/stat");
        $end = $stat === false ? false : strrpos($stat, ')');
        if ($end === false) {
            return true; // no /proc: rely on posix_getsid()
        }
        // format: "<pid> (<command>) <state> ...", the command may contain spaces or parentheses
        return substr($stat, $end + 2, 1) !== 'Z';
    }

    /**
     * Sends a signal to a process, with sudo if the process belongs to another user.
     * system::kill() of the core is not used: for a pid, it never sends SIGKILL once SIGTERM was delivered,
     * even if the process ignores it.
     */
    private static function signalProcess(int $pid, int $signal): void {
        if (!@posix_kill($pid, $signal)) {
            exec(system::getCmdSudo() . 'kill -' . $signal . ' ' . $pid . ' > /dev/null 2>&1');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Callback: the PHP file that the daemon calls
    // ---------------------------------------------------------------------------------------------

    /**
     * Handles every request of the daemon to the plugin callback, in the right order:
     *  1. bootstrap request: answered, then the script stops (see handleDaemonBootstrapRequest());
     *  2. missing or invalid API key: HTTP 401, then the script stops (see denyUnauthorizedDaemonRequest());
     *  3. start-up test: answered 'OK', then the script stops (see handleDaemonTestRequest()).
     * Otherwise returns the data sent by the daemon, decoded; answers HTTP 400 and stops the script
     * if the body of the request is not a JSON object or array.
     *
     * @return array the data sent by the daemon
     */
    public static function handleDaemonCallback(): array {
        self::handleDaemonBootstrapRequest();
        self::denyUnauthorizedDaemonRequest();
        self::handleDaemonTestRequest();

        $data = json_decode(self::readDaemonRequestBody(), true);
        if (!is_array($data)) {
            log::add(__CLASS__, 'warning', __("Requête du démon refusée : le contenu n'est pas un JSON valide", __FILE__));
            http_response_code(400);
            echo 'Bad Request';
            exit;
        }
        return $data;
    }

    /**
     * To call at the very top of the plugin callback, BEFORE the apikey check.
     * If the request is a bootstrap request it answers and stops the script,
     * otherwise it does nothing and the callback continues normally.
     */
    public static function handleDaemonBootstrapRequest(): void {
        $body = json_decode(self::readDaemonRequestBody(), true);
        if (!is_array($body) || !isset($body['bootstrap_token']) || !is_string($body['bootstrap_token'])) {
            return;
        }
        self::answerDaemonBootstrap($body['bootstrap_token']);
    }

    /**
     * To call at the top of the plugin callback, right after handleDaemonBootstrapRequest().
     * Does nothing if the daemon request carries the right API key (see isDaemonRequestAuthorized());
     * otherwise logs it, answers HTTP 401 and stops the script.
     *
     * The 401 matters: the daemon only looks at the HTTP status, so a refusal answered with
     * HTTP 200 would let it start and silently lose the data it sends.
     */
    public static function denyUnauthorizedDaemonRequest(): void {
        if (self::isDaemonRequestAuthorized()) {
            return;
        }
        log::add(__CLASS__, 'warning', __('Requête du démon refusée : clé API absente ou invalide', __FILE__));
        http_response_code(401);
        echo 'Unauthorized';
        exit;
    }

    /**
     * To call right after denyUnauthorizedDaemonRequest(), never before: answers the start-up test
     * of the daemon (GET <callback>?test=1) with 'OK' and stops the script; otherwise does nothing.
     * Also records that the daemon has started, which launchDaemon() waits for.
     */
    public static function handleDaemonTestRequest(): void {
        if (!isset($_GET['test']) || $_GET['test'] === '') {
            return;
        }
        log::add(__CLASS__, 'debug', 'Test from daemon');
        cache::set(self::daemonStartedCacheKey(), time(), 60);
        echo 'OK';
        exit;
    }

    /**
     * Checks the API key of a daemon request to the plugin callback, wherever the daemon put it
     * (see getDaemonRequestApiKey()). To use instead of jeedom::apiAccess(init('apikey'), ...).
     */
    public static function isDaemonRequestAuthorized(): bool {
        $apikey = self::getDaemonRequestApiKey();
        return $apikey !== '' && jeedom::apiAccess($apikey, __CLASS__);
    }

    /**
     * API key sent by the daemon with a request to the plugin callback (start-up test or data).
     *
     * jeedomdaemon v3 started with --token (as launchDaemon() does) sends it in the X-API-Key header.
     * Started with --apikey or --apikeytransport url, or older daemons, send it as the apikey parameter
     * of the request, which is read as a fallback.
     * Note: init('apikey') does not read headers.
     *
     * @return string the API key, or '' if the request does not carry one
     */
    public static function getDaemonRequestApiKey(): string {
        $header = $_SERVER['HTTP_X_API_KEY'] ?? '';
        if (is_string($header) && $header !== '') {
            return $header;
        }
        foreach ([$_GET, $_POST] as $params) {
            if (isset($params['apikey']) && is_string($params['apikey']) && $params['apikey'] !== '') {
                return $params['apikey'];
            }
        }
        return '';
    }

    /** Raw body of the current request. */
    private static function readDaemonRequestBody(): string {
        return (string) file_get_contents('php://input');
    }

    // ---------------------------------------------------------------------------------------------
    // Bootstrap: one-time token exchanged by the daemon for its configuration
    // ---------------------------------------------------------------------------------------------

    /**
     * Creates a one-time bootstrap token (used by launchDaemon()).
     * Only its expiration date is kept in the cache, under the hash of the token.
     */
    public static function createDaemonBootstrapToken(): string {
        $ttl = static::daemonBootstrapTtl();
        $token = bin2hex(random_bytes(32));
        cache::set(self::daemonBootstrapCacheKey($token), time() + $ttl, $ttl + 10);
        return $token;
    }

    private static function answerDaemonBootstrap(string $token): void {
        header('Content-Type: application/json');

        // Local calls only. On Docker, network::getNetworkAccess() replaces 127.0.0.1 by the internal address of Jeedom and the
        // source address depends on the network mode: the 'localhost' mode of the core then checks its IP whitelist instead.
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!in_array($remote, ['127.0.0.1', '::1'], true) && !jeedom::apiModeResult('localhost')) {
            log::add(__CLASS__, 'warning', __('Bootstrap du démon refusé : appel non local', __FILE__) . " ({$remote})");
            http_response_code(403);
            echo json_encode(['error' => 'forbidden']);
            exit;
        }

        // One-time use: the token is consumed before anything else is checked
        $entry = cache::byKey(self::daemonBootstrapCacheKey($token));
        $expires = (int) $entry->getValue(0);
        $entry->remove();

        if ($expires < time()) {
            log::add(__CLASS__, 'warning', __('Bootstrap du démon refusé : jeton inconnu, déjà utilisé ou expiré', __FILE__));
            http_response_code(403);
            echo json_encode(['error' => 'invalid token']);
            exit;
        }

        $data = static::getDaemonBootstrapData();
        $data['apikey'] = jeedom::getApiKey(__CLASS__);
        echo json_encode($data);
        exit;
    }

    /** The token itself is never stored: the cache key is derived from its hash. */
    private static function daemonBootstrapCacheKey(string $token): string {
        return __CLASS__ . '::daemon::bootstrap::' . hash('sha256', $token);
    }

    /** Cache key of the time at which the start-up test of the daemon was received. */
    private static function daemonStartedCacheKey(): string {
        return __CLASS__ . '::daemon::started';
    }
}
