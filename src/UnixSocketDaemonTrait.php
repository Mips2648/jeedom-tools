<?php

namespace Mips\JeedomTools;

use jeedom;
use log;

/**
 * Daemon reached through a Unix socket protected by file permissions.
 *
 * Also provides, through BaseDaemonTrait, launchDaemon(), isDaemonRunning(), stopDaemon() and
 * handleDaemonCallback(): the daemon is started with a one-time token and no secret on its command line.
 */
trait UnixSocketDaemonTrait {
    use BaseDaemonTrait;

    /** Path of the Unix socket on which the daemon listens. */
    private static function getDaemonSocketPath(): string {
        return jeedom::getTmpFolder(__CLASS__) . '/daemon.sock';
    }

    protected static function getDaemonTransportArgs(): array {
        return ['--socket' => self::getDaemonSocketPath()];
    }

    /**
     * Sends a message to the daemon through the Unix socket and does not wait for an answer.
     *
     * @return bool true if the message has been sent, false if the daemon is unreachable
     */
    public static function sendToDaemon(array $payload, int $timeout = 5): bool {
        return self::exchangeWithDaemon($payload, false, $timeout) !== null;
    }

    /**
     * Sends a message to the daemon through the Unix socket and waits for its answer.
     *
     * @return array|null the decoded answer, or null if the daemon is unreachable or did not answer properly
     */
    public static function requestDaemon(array $payload, int $timeout = 5): ?array {
        $raw = self::exchangeWithDaemon($payload, true, $timeout);
        if ($raw === null || $raw === '') {
            return null;
        }
        $answer = json_decode($raw, true);
        return is_array($answer) ? $answer : null;
    }

    /**
     * One JSON message per connection.
     *
     * @return string|null the raw answer ('' when not waiting for one), null if the daemon is unreachable
     */
    private static function exchangeWithDaemon(array $payload, bool $waitResponse, int $timeout): ?string {
        $fp = @stream_socket_client('unix://' . self::getDaemonSocketPath(), $errno, $errstr, $timeout);
        if ($fp === false) {
            log::add(__CLASS__, 'error', __('Démon injoignable :', __FILE__) . " {$errstr} ({$errno})");
            return null;
        }
        stream_set_timeout($fp, $timeout);
        $payload['apikey'] = jeedom::getApiKey(__CLASS__);
        fwrite($fp, json_encode($payload));
        stream_socket_shutdown($fp, STREAM_SHUT_WR); // end of message, reading stays possible

        $raw = $waitResponse ? (string) stream_get_contents($fp) : '';
        fclose($fp);
        return $raw;
    }
}
