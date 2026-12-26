<?php

namespace Mips\Helpers;

use cache;
use jeedom;
use log;

/**
 * Shared part of the daemon traits (TcpSocketDaemonTrait, UnixSocketDaemonTrait):
 * start the daemon with a one-time bootstrap token instead of secrets on the command line.
 *
 *  - launchDaemon() starts the daemon with non-sensitive arguments and a one-time token.
 *  - The daemon exchanges the token for its configuration (apikey, user, password...)
 *    with the plugin callback, which answers through handleDaemonBootstrapRequest().
 *
 * The using trait only has to provide the transport specific arguments
 * (getDaemonTransportArgs) and its own sendToDaemon().
 *
 * The plugin class can define (optional):
 *
 *   protected static function getDaemonBootstrapData(): array {
 *       return ['username' => ..., 'password' => ...];
 *   }
 */
trait DaemonBootstrapTrait {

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

    /** The token itself is never stored: the cache key is derived from its hash. */
    private static function daemonBootstrapCacheKey(string $token): string {
        return __CLASS__ . '::daemon::bootstrap::' . hash('sha256', $token);
    }

    /**
     * Creates a one-time bootstrap token.
     * Only its expiration date is kept in the cache, under the hash of the token.
     */
    public static function createDaemonBootstrapToken(): string {
        $ttl = static::daemonBootstrapTtl();
        $token = bin2hex(random_bytes(32));
        cache::set(self::daemonBootstrapCacheKey($token), time() + $ttl, $ttl + 10);
        return $token;
    }

    /**
     * To call at the very top of the plugin callback, BEFORE the apikey check.
     * If the request is a bootstrap request it answers and stops the script,
     * otherwise it does nothing and the callback continues normally.
     */
    public static function handleDaemonBootstrapRequest(): void {
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body) || !isset($body['bootstrap_token']) || !is_string($body['bootstrap_token'])) {
            return;
        }
        self::answerDaemonBootstrap($body['bootstrap_token']);
    }

    private static function answerDaemonBootstrap(string $token): void {
        header('Content-Type: application/json');

        // The daemon always calls locally. Adapt if the daemon runs in another container.
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
            log::add(__CLASS__, 'warning', "Daemon bootstrap refused: non local call ({$remote})");
            http_response_code(403);
            echo json_encode(['error' => 'forbidden']);
            exit;
        }

        // One-time use: the token is consumed before anything else is checked
        $entry = cache::byKey(self::daemonBootstrapCacheKey($token));
        $expires = (int) $entry->getValue(0);
        $entry->remove();

        if ($expires < time()) {
            log::add(__CLASS__, 'warning', 'Daemon bootstrap refused: unknown, already used or expired token');
            http_response_code(403);
            echo json_encode(['error' => 'invalid token']);
            exit;
        }

        $data = static::getDaemonBootstrapData();
        $data['apikey'] = jeedom::getApiKey(__CLASS__);
        echo json_encode($data);
        exit;
    }

    /**
     * Starts the daemon: only non-sensitive arguments and the token go on the command line.
     *
     * @param string $python    python command (e.g. self::PYTHON_PATH)
     * @param string $script    path of the daemon script
     * @param string $callback  full URL of the plugin callback
     * @param array  $extraArgs additional NON sensitive arguments, e.g. ['--cycle' => 0.5]
     */
    public static function launchDaemon(string $python, string $script, string $callback, array $extraArgs = []): void {
        $args = array_merge(
            ['--loglevel' => log::convertLogLevel(log::getLogLevel(__CLASS__))],
            static::getDaemonTransportArgs(),
            [
                '--callback' => $callback,
                '--token'    => self::createDaemonBootstrapToken(),
                '--pid'      => jeedom::getTmpFolder(__CLASS__) . '/daemon.pid',
            ],
            $extraArgs
        );

        $cmd = $python . ' ' . escapeshellarg($script);
        foreach ($args as $name => $value) {
            $cmd .= ' ' . $name . ' ' . escapeshellarg((string) $value);
        }

        log::add(__CLASS__, 'info', 'Lancement démon');
        exec($cmd . ' >> ' . escapeshellarg(log::getPathToLog(__CLASS__ . '_daemon')) . ' 2>&1 &');
    }
}
