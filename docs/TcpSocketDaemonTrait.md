# `TcpSocketDaemonTrait`

`Mips\Helpers\TcpSocketDaemonTrait` lets a plugin send messages to its daemon over a TCP socket on `127.0.0.1`, and optionally start it without secrets on its command line.

It is the simple option: the daemon listens on a local port and the plugin writes a JSON payload to it. If you would rather not expose a TCP port, see [`UnixSocketDaemonTrait`](UnixSocketDaemonTrait.md).

> Use either `TcpSocketDaemonTrait` or `UnixSocketDaemonTrait` in a class, not both: they both define `sendToDaemon()`.

## What the plugin must provide

| Member | Required | Description |
| --- | --- | --- |
| `public static function deamon_info(): array` | yes (abstract in the trait) | The usual Jeedom daemon status method. `sendToDaemon()` reads its `state` key. |
| `protected static function getSocketPort(): int` | yes (abstract in the trait) | Must return the TCP port the daemon listens on (1 to 65535). The `: int` return type is required: on PHP 8, an implementation without it is a fatal error. |

## Methods

### `sendToDaemon($params)`

Sends an associative array to the daemon.

1. Calls `deamon_info()` and throws a `RuntimeException` if `state` is not `ok`.
2. Calls `getSocketPort()` and throws an `InvalidArgumentException` if the port is outside 1-65535.
3. Writes the parameters to the debug log.
4. Adds the Jeedom API key of the plugin as `apikey`.
5. Opens a TCP connection to `127.0.0.1:<port>`, writes the JSON-encoded payload and closes the connection.

The call is fire-and-forget: the daemon's response, if any, is not read, and nothing is returned. On the daemon side, the payload is a JSON object that contains your parameters plus `apikey`, which the daemon must check.

### `getSocketPort()`

Abstract protected static method, to implement in the plugin class. A value outside 1-65535 is rejected with an `InvalidArgumentException` when the daemon is started with `launchDaemon()` or when `sendToDaemon()` is called.

### Starting the daemon without secrets on the command line

The trait includes [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md), which brings `launchDaemon()`, `handleDaemonBootstrapRequest()` and `getDaemonBootstrapData()`. Using them is **optional**: if you keep building the command line yourself in `deamon_start()`, nothing changes. With `launchDaemon()`, the transport argument given to the daemon is `--socketport <getSocketPort()>`, and the API key, user, password... reach the daemon through the one-time token exchange documented in [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md).

## Example

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\Helpers\TcpSocketDaemonTrait;

class pluginTemplate extends eqLogic {
    use TcpSocketDaemonTrait;

    protected static function getSocketPort(): int {
        return 12345;
    }

    // optional, for launchDaemon(): secrets handed to the daemon through the bootstrap
    protected static function getDaemonBootstrapData(): array {
        return [
            'username' => trim(config::byKey('username', __CLASS__)),
            'password' => trim(config::byKey('password', __CLASS__)),
        ];
    }

    public static function deamon_info(): array {
        // usual daemon status logic: pid file, daemon state, configuration check...
    }

    public static function deamon_start() {
        self::deamon_stop();
        $path = realpath(__DIR__ . '/../../resources');
        self::launchDaemon(
            self::PYTHON_PATH,
            "{$path}/mydaemond.py",
            network::getNetworkAccess('internal', 'proto:127.0.0.1:port:comp') . '/plugins/pluginTemplate/core/php/jeeCallback.php'
        );
    }

    public function refresh() {
        self::sendToDaemon(['action' => 'refresh', 'id' => $this->getLogicalId()]);
    }
}
```

## Good to know

- Any local user can connect to a TCP port on `127.0.0.1`; the API key is the only barrier. [`UnixSocketDaemonTrait`](UnixSocketDaemonTrait.md) replaces the port by a Unix socket protected by file permissions.
- Without `launchDaemon()`, the secrets given to the daemon as start-up arguments are visible to every local user running `ps`.
