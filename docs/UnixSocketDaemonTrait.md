# `UnixSocketDaemonTrait`

`Mips\Helpers\UnixSocketDaemonTrait` lets a plugin talk to its daemon through a **Unix socket** instead of a TCP port, and start it without secrets on its command line.

It improves on the [TCP approach](TcpSocketDaemonTrait.md):

- **No open local port**: any local user can connect to a TCP port on `127.0.0.1`. A Unix socket is a file, protected by its permissions (and by the API key). It also removes the port conflicts between plugins.
- **No secret in `ps`**: through [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md), included in this trait, the daemon is started with a one-time token and exchanges it for its configuration. This part is **not** optional here: the daemon must support the bootstrap.

> Use either `UnixSocketDaemonTrait` or `TcpSocketDaemonTrait` in a class, not both: they both define `sendToDaemon()`.

## Methods

| Method | Visibility | Description |
| --- | --- | --- |
| `sendToDaemon(array $payload, int $timeout = 5): bool` | public static | Sends a message through the Unix socket, without waiting for an answer. |
| `requestDaemon(array $payload, int $timeout = 5): ?array` | public static | Sends a message and waits for the answer of the daemon. |
| `getDaemonSocketPath(): string` | public static | Path of the Unix socket: `<plugin tmp folder>/daemon.sock`. |

Brought by [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md): `launchDaemon()`, `handleDaemonBootstrapRequest()`, `createDaemonBootstrapToken()` and the optional hook `getDaemonBootstrapData()`. With `launchDaemon()`, the transport argument given to the daemon is `--socket <getDaemonSocketPath()>`.

### `sendToDaemon()` and `requestDaemon()`

Both connect to the Unix socket, add the plugin API key to `$payload` as `apikey`, send the JSON message and close the sending side of the connection (one message per connection). `$timeout` is in seconds.

- `sendToDaemon()` does not wait for an answer: it returns `true` once the message is sent, and `false` (with an error in the log) if the daemon cannot be reached.
- `requestDaemon()` waits for the answer and returns it decoded, or `null` if the daemon cannot be reached or did not answer properly. A daemon built on `jeedom-daemon-py` answers `{"status": "ok", "result": ...}` or `{"status": "error", "error": "..."}`.

Unlike `TcpSocketDaemonTrait`, they do not call `deamon_info()` and do not throw when the daemon is down.

## Example

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\Helpers\UnixSocketDaemonTrait;

class pluginTemplate extends eqLogic {
    use UnixSocketDaemonTrait;

    protected static function getDaemonBootstrapData(): array {
        return [
            'username' => trim(config::byKey('username', __CLASS__)),
            'password' => trim(config::byKey('password', __CLASS__)),
        ];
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
        self::sendToDaemon(['action' => 'refresh']);
        $answer = self::requestDaemon(['action' => 'status']);
    }
}
```

The callback file must answer the bootstrap, see [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md#setup).

## Daemon side

In addition to the bootstrap exchange described in [`DaemonBootstrapTrait`](DaemonBootstrapTrait.md#daemon-side), the daemon must:

- listen on the Unix socket given by `--socket`, created with restrictive permissions (owner and group only: `0660`);
- read one JSON message per connection until the end of the stream, check its `apikey`, then handle the message; the answer, if any, is written back on the same connection.

This is what `jeedom-daemon-py` v3 handles for you.
