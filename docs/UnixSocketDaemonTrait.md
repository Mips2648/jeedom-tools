# `UnixSocketDaemonTrait`

`Mips\JeedomTools\UnixSocketDaemonTrait` lets a plugin talk to its daemon through a **Unix socket** instead of a TCP port, and start it without secrets on its command line.

It improves on the [TCP approach](TcpSocketDaemonTrait.md):

- **No open local port**: any local user can connect to a TCP port on `127.0.0.1`. A Unix socket is a file, protected by its permissions (and by the API key). It also removes the port conflicts between plugins.
- **No secret in `ps`**: through [`BaseDaemonTrait`](BaseDaemonTrait.md), included in this trait, the daemon is started with a one-time token and exchanges it for its configuration. This part is **not** optional here: the daemon must support the bootstrap.

> Use either `UnixSocketDaemonTrait` or `TcpSocketDaemonTrait` in a class, not both: they both define `sendToDaemon()`.

## Methods

| Method | Visibility | Description |
| --- | --- | --- |
| `sendToDaemon(array $payload, int $timeout = 5): bool` | public static | Sends a message through the Unix socket, without waiting for an answer. |
| `requestDaemon(array $payload, int $timeout = 5): ?array` | public static | Sends a message and waits for the answer of the daemon. |

Brought by [`BaseDaemonTrait`](BaseDaemonTrait.md): `launchDaemon()`, `isDaemonRunning()`, `stopDaemon()`, `handleDaemonCallback()` and the optional hook `getDaemonBootstrapData()`. With `launchDaemon()`, the transport argument given to the daemon is `--socket <plugin tmp folder>/daemon.sock`.

### `sendToDaemon()` and `requestDaemon()`

Both connect to the Unix socket, add the plugin API key to `$payload` as `apikey`, send the JSON message and close the sending side of the connection (one message per connection). `$timeout` is in seconds.

- `sendToDaemon()` does not wait for an answer: it returns `true` once the message is sent, and `false` (with an error in the log) if the daemon cannot be reached.
- `requestDaemon()` waits for the answer and returns it decoded, or `null` if the daemon cannot be reached or did not answer properly. A daemon built on [`jeedomdaemon`](#with-jeedomdaemon) v3 answers `{"status": "ok", "result": ...}` or `{"status": "error", "error": "..."}`.

Neither method calls `deamon_info()` nor throws when the daemon is down: a stopped daemon is simply unreachable, so `sendToDaemon()` returns `false` and `requestDaemon()` returns `null`.

## Example

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\JeedomTools\UnixSocketDaemonTrait;

class pluginTemplate extends eqLogic {
    use UnixSocketDaemonTrait;

    protected static function getDaemonBootstrapData(): array {
        return [
            'username' => trim(config::byKey('username', __CLASS__)),
            'password' => trim(config::byKey('password', __CLASS__)),
        ];
    }

    public static function deamon_info() {
        $return = ['log' => __CLASS__, 'launchable' => 'ok']; // your own configuration check
        $return['state'] = self::isDaemonRunning() ? 'ok' : 'nok';
        return $return;
    }

    public static function deamon_stop() {
        self::stopDaemon();
    }

    public static function deamon_start() {
        self::deamon_stop();
        $path = realpath(__DIR__ . '/../../resources');
        return self::launchDaemon( // waits until the daemon has started
            self::PYTHON_PATH,
            "{$path}/mydaemond.py",
            'core/php/jeeCallback.php' // path of the callback in the plugin folder
        );
    }

    // any name of your own: do not override an eqLogic method such as refresh()
    public function askDaemonUpdate() {
        self::sendToDaemon(['action' => 'update']);
        $answer = self::requestDaemon(['action' => 'status']);
    }
}
```

The callback file must use `handleDaemonCallback()`, see [`BaseDaemonTrait`](BaseDaemonTrait.md#setup).

## Daemon side

In addition to the bootstrap exchange described in [`BaseDaemonTrait`](BaseDaemonTrait.md#daemon-side), the daemon must:

- listen on the Unix socket given by `--socket`, created with restrictive permissions (owner and group only: `0660`);
- read one JSON message per connection until the end of the stream, check its `apikey`, then handle the message; the answer, if any, is written back on the same connection.

### With `jeedomdaemon`

For a daemon written in Python, the library [`jeedomdaemon`](https://github.com/Mips2648/jeedom-daemon-py) handles all of this from **version 3** (`jeedomdaemon>=3` in `resources/requirements.txt`, Python 3.11 or later):

- its requests to the callback carry the API key in the `X-API-Key` header: check it with [`handleDaemonCallback()`](BaseDaemonTrait.md#handledaemoncallback), not `init('apikey')`;
- `--socket` and `--token` given by `launchDaemon()` are understood without any code; see [`BaseDaemonTrait`](BaseDaemonTrait.md#with-jeedomdaemon) for the secrets returned by `getDaemonBootstrapData()`;
- the `apikey` is checked and removed before your `on_message` callback receives the message as a `dict`;
- what `on_message` returns is sent back to `requestDaemon()` as `{"status": "ok", "result": ...}`, and an exception or a rejected message as `{"status": "error", "error": "..."}`.

```python
from jeedomdaemon import BaseDaemon

class MyDaemon(BaseDaemon):
    def __init__(self) -> None:
        super().__init__(on_message_cb=self.on_message)

    async def on_message(self, message: dict):
        if message['action'] == 'status':
            return {'connected': True}  # received by requestDaemon() as 'result'

MyDaemon().run()
```

Version 2 of the library only listens on a TCP port: it cannot be used with this trait.
