<?php

namespace Mips\Helpers;

use InvalidArgumentException;
use jeedom;
use log;
use RuntimeException;

/**
 * Daemon reached through a TCP port on 127.0.0.1.
 *
 * Also provides launchDaemon() and handleDaemonBootstrapRequest() (see DaemonBootstrapTrait)
 * to start the daemon without secrets on its command line. Using them is optional.
 */
trait TcpSocketDaemonTrait {
	use DaemonBootstrapTrait;

	/** TCP port (1 to 65535) on which the daemon listens, to implement in the plugin class. */
	abstract protected static function getSocketPort(): int;

	abstract public static function deamon_info(): array;

	private static function getValidatedSocketPort(): int {
		$port = self::getSocketPort();
		if ($port < 1 || $port > 65535) {
			throw new InvalidArgumentException("Please implement static function getSocketPort and return a valid port number");
		}
		return $port;
	}

	protected static function getDaemonTransportArgs(): array {
		return ['--socketport' => self::getValidatedSocketPort()];
	}

	public static function sendToDaemon(array $params): void {
		$deamon_info = self::deamon_info();
		if ($deamon_info['state'] != 'ok') {
			throw new RuntimeException("Le démon n'est pas démarré");
		}
		$port = self::getValidatedSocketPort();

		log::add(__CLASS__, 'debug', 'params to send to daemon:' . json_encode($params));
		$params['apikey'] = jeedom::getApiKey(__CLASS__);
		$payLoad = json_encode($params);
		$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		socket_connect($socket, '127.0.0.1', $port);
		socket_write($socket, $payLoad, strlen($payLoad));
		socket_close($socket);
	}
}
