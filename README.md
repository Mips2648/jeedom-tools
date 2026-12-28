# jeedom-tools

Tools and helper traits for Jeedom plugin development.

[![Tests PHP (7.4 & 8.2)](https://github.com/Mips2648/jeedom-tools/actions/workflows/ci.yml/badge.svg)](https://github.com/Mips2648/jeedom-tools/actions/workflows/ci.yml)
[![Sponsor Mips2648](https://img.shields.io/badge/Sponsor-Mips2648-ea4aaa?logo=githubsponsors)](https://github.com/sponsors/Mips2648)

## Installation

The simplest and cleanest way is to use Composer (PHP 7.4 or later):

```bash
composer require mips/jeedom-tools
```

Then load the autoloader in your plugin class file, import the traits you need and `use` them in the class. Example:

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\JeedomTools\EqLogicTrait;

class pluginTemplate extends eqLogic {
    use EqLogicTrait;
}
```

Using Composer makes it easy to upgrade the library (`composer u`).

Alternatively you can copy the sources into your plugin, add the `require` statements yourself and make sure to import and use the traits.

## Available traits

All traits live in the `Mips\JeedomTools` namespace. They are independent of each other: add only the ones your plugin needs.

| Trait | Use it for | Documentation |
| --- | --- | --- |
| `EqLogicTrait` | Creating commands from a JSON file, reading command values, logging shortcuts, community support text | [docs/EqLogicTrait.md](docs/EqLogicTrait.md) |
| `PythonRequirementsTrait` | Checking that the Python packages of `requirements.txt` are installed, in the right version | [docs/PythonRequirementsTrait.md](docs/PythonRequirementsTrait.md) |
| `UnixSocketDaemonTrait` | Daemons reached through a **Unix socket** | [docs/UnixSocketDaemonTrait.md](docs/UnixSocketDaemonTrait.md) |
| `TcpSocketDaemonTrait` | Daemons reached through a **TCP port** on `127.0.0.1` | [docs/TcpSocketDaemonTrait.md](docs/TcpSocketDaemonTrait.md) |
| `BaseDaemonTrait` | Everything common to both daemon traits, which include it: starting the daemon **without any secret on its command line** and waiting until it has started, checking and stopping it, handling its requests to the callback | [docs/BaseDaemonTrait.md](docs/BaseDaemonTrait.md) |

### Choosing a daemon trait

`UnixSocketDaemonTrait` and `TcpSocketDaemonTrait` are two alternatives for the same job; **use only one of them in a given class**, as both provide `sendToDaemon()`. Both include [`BaseDaemonTrait`](docs/BaseDaemonTrait.md), so the start-up without secrets, the life cycle helpers and the callback handling are available with either of them.

| | `TcpSocketDaemonTrait` | `UnixSocketDaemonTrait` |
| --- | --- | --- |
| Transport | TCP, `127.0.0.1:<port>` | Unix socket in the plugin tmp folder |
| Who can reach the daemon | Any local user (the API key is the only barrier) | Users allowed by the socket file permissions, plus the API key |
| Port to manage | Yes (`getSocketPort()`) | No |
| Secrets at start-up | Your choice: command-line arguments as before, or the one-time token with `launchDaemon()` | One-time token with `launchDaemon()` |
| Requires a matching daemon | Only if you use `launchDaemon()` (`jeedomdaemon` v3) | Yes: Unix socket and bootstrap exchange (`jeedomdaemon` v3) |

The daemon itself can be written in any language (Python, Node.js...), as long as it implements the exchange described in [`BaseDaemonTrait`](docs/BaseDaemonTrait.md#daemon-side). For Python, the library [`jeedomdaemon`](https://github.com/Mips2648/jeedom-daemon-py) **version 3** implements both transports and the bootstrap exchange; each trait's documentation shows how to use it.

> **Started with `--token` (which is what `launchDaemon()` does), `jeedomdaemon` v3 sends the API key in the `X-API-Key` HTTP header** of its requests to the plugin callback, no longer in the url (`?apikey=...`). Started with `--apikey` (deprecated), it still sends it in the url as before. `init('apikey')` does not read headers, and the usual check of Jeedom callbacks answers HTTP 200 when it refuses a request, so the daemon does not notice and its data is silently dropped. Replace that check by `handleDaemonCallback()`, provided by both daemon traits: it reads the header, falls back to the url for daemons started with `--apikey` or older daemons, answers HTTP 401 to an invalid request, and also handles the bootstrap and the start-up test of the daemon. See [`BaseDaemonTrait`](docs/BaseDaemonTrait.md#handledaemoncallback).

Plugins without a daemon do not need any of them.

## Migration from v2 to v3

Version 3 extracts optional functionality from `MipsEqLogicTrait` into dedicated, namespaced traits.

| v2 | v3 |
| --- | --- |
| `MipsEqLogicTrait` (commands, logging, community helper) | `Mips\JeedomTools\EqLogicTrait` |
| daemon methods inside `MipsEqLogicTrait` | `Mips\JeedomTools\TcpSocketDaemonTrait` (same behaviour, except that `sendToDaemon()` now returns a `bool`) or the new `Mips\JeedomTools\UnixSocketDaemonTrait` |
| Python requirement helpers inside `MipsEqLogicTrait` | `Mips\JeedomTools\PythonRequirementsTrait` |

### Before: v2

```PHP
class pluginTemplate extends eqLogic {
    use MipsEqLogicTrait;
}
```

### After: v3

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\JeedomTools\EqLogicTrait;
use Mips\JeedomTools\PythonRequirementsTrait;
use Mips\JeedomTools\TcpSocketDaemonTrait;

class pluginTemplate extends eqLogic {
    use EqLogicTrait;
    use TcpSocketDaemonTrait;
    use PythonRequirementsTrait;

    protected static function getSocketPort(): int {
        return 12345;
    }

    public static function dependancy_info(): array {
        $return = array();
        $return['log'] = log::getPathToLog(__CLASS__ . '_update');
        $return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependance';
        $return['state'] = 'ok';
        if (file_exists(jeedom::getTmpFolder(__CLASS__) . '/dependance')) {
            $return['state'] = 'in_progress';
        } elseif (!file_exists(self::PYTHON_PATH)) {
            $return['state'] = 'nok';
        } elseif (!self::pythonRequirementsInstalled(self::PYTHON_PATH, __DIR__ . '/../../resources/requirements.txt')) {
            $return['state'] = 'nok';
        }
        return $return;
    }
}
```

### Migration checklist

1. Update the package and regenerate the autoloader: `composer require "mips/jeedom-tools:^3.1"`.
2. For each trait you use, add the matching `use Mips\JeedomTools\...;` import at the top of the file and replace `use MipsEqLogicTrait;` by `use EqLogicTrait;` inside the class.
3. If your plugin has a daemon, add `TcpSocketDaemonTrait` to keep the v2 behaviour; its `getSocketPort()` is now abstract, so make sure your implementation declares the `: int` return type (`protected static function getSocketPort(): int`). To stop passing secrets on the command line, start the daemon with `launchDaemon()` (available with `TcpSocketDaemonTrait` too), or move to `UnixSocketDaemonTrait`; see [`BaseDaemonTrait`](docs/BaseDaemonTrait.md) for the changes needed in the daemon and in the callback file.
   - `sendToDaemon()` no longer throws a `RuntimeException` when the daemon is not running: it now returns `false` (and `true` on success). If you relied on the exception, test the returned value instead; see [`TcpSocketDaemonTrait`](docs/TcpSocketDaemonTrait.md).
   - In the callback file, replace the API key check (`if (!jeedom::apiAccess(init('apikey'), '<plugin>')) { echo ...; die(); }`), the start-up test (`if (init('test') != '') { echo 'OK'; die(); }`) and the decoding of the data by `$data = <plugin>::handleDaemonCallback();`. It is **required** if the daemon is started with `launchDaemon()` (`jeedomdaemon` v3 then sends the API key in the `X-API-Key` header), and recommended in every case: it also works with a daemon started with `--apikey`, and answers HTTP 401 instead of 200 to an invalid request.
   - If you start the daemon with `launchDaemon()`, it waits until the daemon has started and returns `true` or `false`: remove the waiting loop on `deamon_info()` and the `unableStartDeamon` message from `deamon_start()`, and return the result of `launchDaemon()`. See [`BaseDaemonTrait`](docs/BaseDaemonTrait.md#launchdaemon).
   - In `deamon_info()` and `deamon_stop()`, replace the code that reads the pid file and kills the process by `self::isDaemonRunning()` (for `state`) and `self::stopDaemon()`: the plugin no longer needs to know the path of the pid file. See [`BaseDaemonTrait`](docs/BaseDaemonTrait.md#isdaemonrunning-and-stopdaemon).
4. If your plugin checks Python requirements, add `PythonRequirementsTrait`.

Plugins that have no daemon and do not manage Python requirements only need steps 1 and 2.
