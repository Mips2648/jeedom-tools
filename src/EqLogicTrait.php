<?php

namespace Mips\JeedomTools;

/** @mixin \eqLogic */
trait EqLogicTrait {
	private static function getCommandsFileContent(string $filePath) {
		if (!file_exists($filePath)) {
			throw new \RuntimeException(__('Fichier de configuration non trouvé :', __FILE__) . ' ' . $filePath);
		}
		$content = file_get_contents($filePath);
		if (!is_json($content)) {
			throw new \RuntimeException(__('Fichier de configuration incorrect :', __FILE__) . ' ' . $filePath);
		}
		$content = \translate::exec($content, realpath($filePath));
		return json_decode($content, true);
	}

	public function createCommandsFromConfigFile(string $filePath, string $commandsKey) {
		$commands = self::getCommandsFileContent($filePath);
		$this->createCommandsFromConfig($commands[$commandsKey]);
	}

	public function createCommandsFromConfig(array $commands) {
		$link_cmds = array();
		foreach ($commands as $cmdDef) {
			$cmd = $this->getCmd(null, $cmdDef["logicalId"]);
			if (!is_object($cmd)) {
				\log::add(__CLASS__, 'debug', 'create:' . $cmdDef["logicalId"] . '/' . $cmdDef["name"]);
				$cmd = new \cmd();
				$cmd->setLogicalId($cmdDef["logicalId"]);
				$cmd->setEqLogic_id($this->getId());
				$cmd->setName($cmdDef["name"]);
				if (isset($cmdDef["isHistorized"])) {
					$cmd->setIsHistorized($cmdDef["isHistorized"]);
				}
				if (isset($cmdDef["isVisible"])) {
					$cmd->setIsVisible($cmdDef["isVisible"]);
				}
				if (isset($cmdDef['template'])) {
					foreach ($cmdDef['template'] as $key => $value) {
						$cmd->setTemplate($key, $value);
					}
				}
			}
			$cmd->setType($cmdDef["type"]);
			$cmd->setSubType($cmdDef["subtype"]);
			if (isset($cmdDef["generic_type"])) {
				$cmd->setGeneric_type($cmdDef["generic_type"]);
			}
			if (isset($cmdDef["order"])) {
				$cmd->setOrder($cmdDef["order"]);
			}
			if (isset($cmdDef['display'])) {
				foreach ($cmdDef['display'] as $key => $value) {
					$cmd->setDisplay($key, $value);
				}
			}
			// "unite" is the legacy key, kept for existing configuration files
			$unit = $cmdDef["unit"] ?? $cmdDef["unite"] ?? null;
			if ($unit !== null) {
				$cmd->setUnite($unit);
			}

			if (isset($cmdDef['configuration'])) {
				foreach ($cmdDef['configuration'] as $key => $value) {
					$cmd->setConfiguration($key, $value);
				}
			}

			if (isset($cmdDef['value'])) {
				$link_cmds[$cmdDef["logicalId"]] = $cmdDef['value'];
			}

			$cmd->save();

			if (isset($cmdDef['initialValue'])) {
				$cmdValue = $cmd->execCmd();
				if ($cmdValue == '') {
					$this->checkAndUpdateCmd($cmdDef["logicalId"], $cmdDef['initialValue']);
				}
			}
		}

		foreach ($link_cmds as $cmd_logicalId => $link_logicalId) {
			$cmd = $this->getCmd(null, $cmd_logicalId);
			$linkCmd = $this->getCmd(null, $link_logicalId);

			if (is_object($cmd) && is_object($linkCmd)) {
				$cmd->setValue($linkCmd->getId());
				$cmd->save();
			}
		}
	}

	/**
	 * @deprecated Use utils::executeAsync(__CLASS__, ...) instead
	 */
	private static function executeAsync(string $_method, $_option = null, $_date = 'now') {
		\log::add(__CLASS__, 'warning', __('La méthode executeAsync de EqLogicTrait est obsolète, utilisez utils::executeAsync(__CLASS__, ...) à la place', __FILE__));

		\utils::executeAsync(__CLASS__, $_method, $_option, $_date);
	}

	public function getCmdInfoValue(string $logicalId, $default = ''): ?string {
		$cmd = $this->getCmd(null, $logicalId);
		if (!is_object($cmd)) return $default;
		return $cmd->execCmd();
	}

	public static function getConfigForCommunity() {
		$plugin = \plugin::byId(__CLASS__);

		$return = "<br>*Remplacez ce texte par une capture d'écran de la page santé Jeedom*<br><br>";
		if ($plugin->getHasDependency()) {
			if (file_exists(\log::getPathToLog($plugin->getId() . '_update'))) {
				$return .= "Log des dépendances:<br>```<br><br>collez ici le contenu du log {$plugin->getId()}_update<br><br>```<br>";
			} elseif (file_exists(\log::getPathToLog($plugin->getId() . '_packages'))) {
				$return .= "Log des dépendances:<br>```<br><br>collez ici le contenu du log {$plugin->getId()}_packages<br><br>```<br>";
			}
		}
		if ($plugin->getHasOwnDeamon()) {
			$return .= "Log du démon:<br>```<br><br>collez ici le contenu du log {$plugin->getId()}_daemon<br><br>```<br>";
		}
		$return .= "Log du plugin:<br>```<br><br>collez ici le contenu du log {$plugin->getId()}<br><br>```<br>";

		return $return;
	}

	protected static function logDebug(string $message, string $logicalId = '') {
		\log::add(__CLASS__, 'debug', $message, $logicalId);
	}

	protected static function logInfo(string $message, string $logicalId = '') {
		\log::add(__CLASS__, 'info', $message, $logicalId);
	}

	protected static function logWarning(string $message, string $logicalId = '') {
		\log::add(__CLASS__, 'warning', $message, $logicalId);
	}

	protected static function logError(string $message, string $logicalId = '') {
		\log::add(__CLASS__, 'error', $message, $logicalId);
	}
}
