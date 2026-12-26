# `DaemonBootstrapTrait`

`Mips\Helpers\DaemonBootstrapTrait` starts a plugin daemon **without any secret on its command line**.

It is the part shared by [`TcpSocketDaemonTrait`](TcpSocketDaemonTrait.md) and [`UnixSocketDaemonTrait`](UnixSocketDaemonTrait.md), which both include it: you do not have to `use` it yourself, and everything below is available as soon as your class uses one of them.

## Why

Anything passed as a command-line argument (API key, user name, password...) can be read by every local user running `ps` or looking at `/proc/<pid>/cmdline`. With the bootstrap, the daemon is started with a **one-time token** only, and exchanges it for its configuration once it is running.

## How it works

1. **Start**: `launchDaemon()` creates a one-time token and starts the daemon with non-sensitive arguments and `--token`.
2. **Bootstrap**: the daemon sends the token to the plugin callback (a PHP file of the plugin). The callback checks it, consumes it and answers with the daemon configuration: the API key and any extra values (user, password...).
3. **Run**: the daemon is reachable through its transport (TCP port or Unix socket, depending on the trait you chose). It still uses the API key to authenticate its calls to the plugin callback.

## Methods

| Method | Visibility | Description |
| --- | --- | --- |
| `launchDaemon(string $python, string $script, string $callback, array $extraArgs = []): void` | public static | Starts the daemon. |
| `handleDaemonBootstrapRequest(): void` | public static | To call at the top of the callback file; answers bootstrap requests. |
| `createDaemonBootstrapToken(): string` | public static | Creates a one-time token (used by `launchDaemon()`). |
| `getDaemonBootstrapData(): array` | protected static, **overridable** | Returns `[]` by default; override it in the plugin class to give the daemon its own secrets. |
| `daemonBootstrapTtl(): int` | protected static, **overridable** | Validity of the bootstrap token in seconds, `5` by default. Override it in the plugin class if the daemon needs more time to call the callback. |
| `getDaemonTransportArgs(): array` | protected static, abstract | Implemented by `TcpSocketDaemonTrait` and `UnixSocketDaemonTrait`; not for the plugin. |

### `launchDaemon()`

Builds the command line and runs it in the background, with the output appended to the `<plugin>_daemon` log. Arguments given to the daemon:

| Argument | Value |
| --- | --- |
| `--loglevel` | Jeedom log level of the plugin, converted with `log::convertLogLevel()` |
| transport argument | `--socketport <port>` with `TcpSocketDaemonTrait`, `--socket <path>` with `UnixSocketDaemonTrait` |
| `--callback` | the `$callback` URL |
| `--token` | the one-time bootstrap token |
| `--pid` | `<plugin tmp folder>/daemon.pid` |

`$extraArgs` adds more arguments (`['--cycle' => 0.5]`); keep them **non-sensitive**, as they are visible in `ps`. Every value is passed through `escapeshellarg()`.

### `handleDaemonBootstrapRequest()`

Reads the body of the request. If it is a bootstrap request (a JSON object with a `bootstrap_token` key) it answers and stops the script; otherwise it returns and the callback continues normally. It must therefore be called **before** the API key check of your callback.

The exchange:

- Request: `POST <callback>` with `{"bootstrap_token": "<token>"}`.
- Response (HTTP 200): `{"apikey": "<plugin API key>", ...<getDaemonBootstrapData()>}`.
- Response when the token is unknown, already used or expired, or when the caller is not local: HTTP 403 and `{"error": "..."}`.

The token:

- is 32 random bytes (64 hexadecimal characters);
- is valid for 5 seconds by default (see `daemonBootstrapTtl()`) and can be used once;
- is never stored as is: only its SHA-256 hash is kept in the Jeedom cache;
- is only accepted from `127.0.0.1` or `::1`.

### `getDaemonBootstrapData()`

Returns an empty array by default. Override it in the plugin class to hand extra configuration to the daemon:

```PHP
protected static function getDaemonBootstrapData(): array {
    return [
        'username' => trim(config::byKey('username', __CLASS__)),
        'password' => trim(config::byKey('password', __CLASS__)),
    ];
}
```

The returned keys are set on the daemon configuration. The `apikey` key is always added by the trait.

## Setup

**1. Start the daemon** in `deamon_start()`:

```PHP
public static function deamon_start() {
    self::deamon_stop();
    $path = realpath(__DIR__ . '/../../resources');
    self::launchDaemon(
        self::PYTHON_PATH,
        "{$path}/mydaemond.py",
        network::getNetworkAccess('internal', 'proto:127.0.0.1:port:comp') . '/plugins/pluginTemplate/core/php/jeeCallback.php'
    );
    // then wait for the daemon, as usual
}
```

**2. Answer the bootstrap** at the top of the callback file, before the API key check:

```PHP
require_once __DIR__ . '/../../../../core/php/core.inc.php';
pluginTemplate::handleDaemonBootstrapRequest();

// ... existing callback code, including the API key check
```

## Daemon side

The daemon must implement the other half of the exchange:

- accept the arguments listed above (and not expect the API key, user... on the command line);
- on start, send `{"bootstrap_token": <--token>}` to `--callback`, and apply the response to its configuration (at least `apikey`); it must not start if the exchange is refused;
- then listen on its transport as usual.

### With `jeedomdaemon`

The Python library [`jeedomdaemon`](https://github.com/Mips2648/jeedom-daemon-py) (Python 3.11 or later) implements this exchange from **version 3**: add it to `resources/requirements.txt`, there is nothing to code for the bootstrap itself.

```
jeedomdaemon>=3
```

Each key returned by `getDaemonBootstrapData()` is applied to the daemon configuration as if it had been given on the command line, so it must be declared as an argument, **not** `required` since it is not on the command line. With the `username` and `password` keys of the example above:

```python
from jeedomdaemon import BaseConfig, BaseDaemon

class MyConfig(BaseConfig):
    def __init__(self):
        super().__init__()
        self.add_argument("--username", type=str)
        self.add_argument("--password", type=str)

class MyDaemon(BaseDaemon):
    def __init__(self) -> None:
        super().__init__(config=MyConfig(), on_message_cb=self.on_message)

    async def on_message(self, message: dict):
        # self._config.username, self._config.password
        ...

MyDaemon().run()
```

If Jeedom refuses the token or cannot be reached, the daemon does not start. See the [Secrets](https://github.com/Mips2648/jeedom-daemon-py#secrets) section of the library for details.

## Good to know

- The token is visible in `ps` for the short time the daemon is starting, but it is useless as soon as the daemon has used it, or once it has expired (5 seconds by default).
- The API key remains necessary: the daemon still authenticates its calls to the plugin callback with it, and the callback is reached over HTTP.
- If Jeedom and the daemon run in different containers, the bootstrap request does not come from `127.0.0.1` and is refused.
