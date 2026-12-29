<?php

namespace Mips\JeedomTools;

use InvalidArgumentException;
use jeedom;
use log;

/**
 * Daemon reached through a TCP port on 127.0.0.1.
 *
 * Also provides, through BaseDaemonTrait, launchDaemon() to start the daemon without secrets on its
 * command line, isDaemonRunning(), stopDaemon() and handleDaemonCallback(). Using them is optional.
 */
trait TcpSocketDaemonTrait {
	use BaseDaemonTrait;

	/** TCP port (1 to 65535) on which the daemon listens, to implement in the plugin class. */
	abstract protected static function getSocketPort(): int;

	private static function getValidatedSocketPort(): int {
		$port = self::getSocketPort();
		if ($port < 1 || $port > 65535) {
			throw new InvalidArgumentException(__('Veuillez implémenter la méthode statique getSocketPort() et renvoyer un numéro de port valide', __FILE__));
		}
		return $port;
	}

	protected static function getDaemonTransportArgs(): array {
		return ['--socketport' => self::getValidatedSocketPort()];
	}

	/**
	 * Sends a message to the daemon through the TCP port and does not wait for an answer.
	 *
	 * @return bool true if the message has been sent, false if the daemon is unreachable (e.g. not running)
	 * @throws InvalidArgumentException if getSocketPort() does not return a valid port
	 */
	public static function sendToDaemon(array $params, int $timeout = 5): bool {
		$port = self::getValidatedSocketPort();

		log::add(__CLASS__, 'debug', 'params to send to daemon:' . json_encode($params));
		$params['apikey'] = jeedom::getApiKey(__CLASS__);
		$payLoad = json_encode($params);

		$fp = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, $timeout);
		if ($fp === false) {
			log::add(__CLASS__, 'error', __('Démon injoignable :', __FILE__) . " {$errstr} ({$errno})");
			return false;
		}
		stream_set_timeout($fp, $timeout);
		$written = @fwrite($fp, $payLoad);
		fclose($fp);

		if ($written !== strlen($payLoad)) {
			log::add(__CLASS__, 'error', __("Échec de l'envoi du message au démon", __FILE__));
			return false;
		}
		return true;
	}
}
