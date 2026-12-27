# `DaemonBootstrapTrait`

`Mips\JeedomTools\DaemonBootstrapTrait` starts a plugin daemon **without any secret on its command line**.

It is the part shared by [`TcpSocketDaemonTrait`](TcpSocketDaemonTrait.md) and [`UnixSocketDaemonTrait`](UnixSocketDaemonTrait.md), which both include it: you do not have to `use` it yourself, and everything below is available as soon as your class uses one of them.

## Why

Anything passed as a command-line argument (API key, user name, password...) can be read by every local user running `ps` or looking at `/proc/<pid>/cmdline`. With the bootstrap, the daemon is started with a **one-time token** only, and exchanges it for its configuration once it is running.

## How it works

1. **Start**: `launchDaemon()` creates a one-time token and starts the daemon with non-sensitive arguments and `--token`.
2. **Bootstrap**: the daemon sends the token to the plugin callback (a PHP file of the plugin). The callback checks it, consumes it and answers with the daemon configuration: the API key and any extra values (user, password...).
3. **Run**: the daemon is reachable through its transport (TCP port or Unix socket, depending on the trait you chose). It still uses the API key to authenticate its calls to the plugin callback, which checks it with `denyUnauthorizedDaemonRequest()`.

## Methods

| Method | Visibility | Description |
| --- | --- | --- |
| `launchDaemon(string $interpreter, string $script, string $callback, float $cycle = 0.5, array $extraArgs = []): void` | public static | Starts the daemon. |
| `handleDaemonBootstrapRequest(): void` | public static | To call at the top of the callback file; answers bootstrap requests. |
| `denyUnauthorizedDaemonRequest(): void` | public static | To call at the top of the callback file, instead of the `jeedom::apiAccess(init('apikey'), ...)` check: stops the script with HTTP 401 if the daemon request does not carry the right API key. |
| `isDaemonRequestAuthorized(): bool` | public static | Checks the API key of a daemon request, sent in the `X-API-Key` header or in the url, without stopping the script. |
| `getDaemonRequestApiKey(): string` | public static | Reads that API key (used by `isDaemonRequestAuthorized()`). |
| `createDaemonBootstrapToken(): string` | public static | Creates a one-time token (used by `launchDaemon()`). |
| `getDaemonBootstrapData(): array` | protected static, **overridable** | Returns `[]` by default; override it in the plugin class to give the daemon its own secrets. |
| `daemonBootstrapTtl(): int` | protected static, **overridable** | Validity of the bootstrap token in seconds, `5` by default. Override it in the plugin class if the daemon needs more time to call the callback. |
| `getDaemonTransportArgs(): array` | protected static, abstract | Implemented by `TcpSocketDaemonTrait` and `UnixSocketDaemonTrait`; not for the plugin. |

### `launchDaemon()`

Builds the command line and runs it in the background, with the output appended to the `<plugin>_daemon` log.

The daemon can be written in any language: `$interpreter` is the command that runs `$script`. It is inserted as is, so it can be a path or hold options, while `$script` is escaped with `escapeshellarg()`:

```PHP
self::launchDaemon(system::getCmdPython3(__CLASS__), "{$path}/mydaemond.py", $callback); // Python, venv managed by the Jeedom core
self::launchDaemon(self::PYTHON_PATH, "{$path}/mydaemond.py", $callback);               // Python, venv managed by the plugin
self::launchDaemon('node', "{$path}/mydaemond.js", $callback);                          // Node.js
```

Arguments given to the daemon:

| Argument | Value |
| --- | --- |
| `--loglevel` | Jeedom log level of the plugin, converted with `log::convertLogLevel()` |
| transport argument | `--socketport <port>` with `TcpSocketDaemonTrait`, `--socket <path>` with `UnixSocketDaemonTrait` |
| `--callback` | the `$callback` URL |
| `--cycle` | `$cycle`: how often, in seconds, the daemon sends its pending data to the callback; `0.5` by default |
| `--token` | the one-time bootstrap token |
| `--pid` | `<plugin tmp folder>/daemon.pid` |

`$extraArgs` adds more arguments (`['--maxchangespercycle' => 1000]`); keep them **non-sensitive**, as they are visible in `ps`. Every value is passed through `escapeshellarg()`.

Started with `--token`, as `launchDaemon()` does, `jeedomdaemon` v3 sends the API key in the `X-API-Key` header of its requests to the callback. If needed, `['--apikeytransport' => 'url']` in `$extraArgs` makes it send the key in the url (`?apikey=...`) as before v3. **This is not recommended**: the url, API key included, ends up in the access logs of the web server. `denyUnauthorizedDaemonRequest()` accepts both, so there is no reason to use it once the callback is updated.

### `denyUnauthorizedDaemonRequest()`, `isDaemonRequestAuthorized()` and `getDaemonRequestApiKey()`

Every request of the daemon to the callback (the start-up test `GET <callback>?test=1` and the `POST` of data) carries the plugin API key:

- in the `X-API-Key` HTTP header with a `jeedomdaemon` v3 daemon started with `--token` (by `launchDaemon()`), or with `--apikeytransport header`;
- in the url, as the `apikey` parameter, with a `jeedomdaemon` v3 daemon started with `--apikey` (deprecated), with `--apikeytransport url`, or with older daemons.

`getDaemonRequestApiKey()` is the single place where the key is read: the header first, then the `apikey` parameter of the request (url, then POST form), or `''` if there is none. `init('apikey')` cannot be used for this, since it does not read headers.

`isDaemonRequestAuthorized()` passes that key to `jeedom::apiAccess()` for the plugin and returns the result; it returns `false` when the request carries no key.

`denyUnauthorizedDaemonRequest()` is what the callback should call, once at the top, right after `handleDaemonBootstrapRequest()`: it does nothing for an authorized request, and otherwise logs a warning, answers **HTTP 401** and stops the script. It covers both the start-up test and the data, whatever the daemon version.

The 401 is what makes the refusal visible: the daemon only looks at the HTTP status of the answer. The usual check of Jeedom callbacks, `echo` a message then `die()`, answers HTTP 200: the daemon then believes the start-up test succeeded and starts, and every piece of data it sends is silently dropped. Use `isDaemonRequestAuthorized()` only if you need a different answer, and then make sure to send an HTTP error status.

The bootstrap request itself carries no API key; it is handled by `handleDaemonBootstrapRequest()`, before this check.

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

**2. Update the callback file**: answer the bootstrap first, then replace the usual API key check by `denyUnauthorizedDaemonRequest()`:

```PHP
require_once __DIR__ . '/../../../../core/php/core.inc.php';

pluginTemplate::handleDaemonBootstrapRequest(); // answers the bootstrap request and stops, otherwise does nothing

pluginTemplate::denyUnauthorizedDaemonRequest(); // X-API-Key header (daemon started with --token) or ?apikey= (--apikey, older daemons); HTTP 401 and stops if invalid

if (init('test') != '') { // start-up test of the daemon
    echo 'OK';
    die();
}

$result = json_decode(file_get_contents('php://input'), true);
// ... handle the data sent by the daemon
```

This step is required with `launchDaemon()`: the daemon, started with `--token`, sends the API key in the `X-API-Key` header, which `init('apikey')` does not read, so the old check would reject every request, and since it answers HTTP 200 the daemon would not even notice. It is recommended even for a daemon still started with `--apikey`, which sends the key in the url: `denyUnauthorizedDaemonRequest()` accepts it too, and answers HTTP 401 instead of 200 to an invalid request.

## Daemon side

Whatever its language, the daemon must implement the other half of the exchange:

- accept all the arguments listed in [`launchDaemon()`](#launchdaemon), `--cycle` included, even if it has no use for some of them (and not expect the API key, user... on the command line);
- on start, send `{"bootstrap_token": <--token>}` to `--callback`, and apply the response to its configuration (at least `apikey`); it must not start if the exchange is refused;
- then listen on its transport as usual;
- send the API key with each request to the callback, in the `X-API-Key` header (or the `apikey` url parameter).

### With `jeedomdaemon`

For a daemon written in Python, the library [`jeedomdaemon`](https://github.com/Mips2648/jeedom-daemon-py) (Python 3.11 or later) implements this exchange from **version 3**: add it to `resources/requirements.txt`, there is nothing to code for the bootstrap itself.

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

Its requests to the callback carry the API key in the `X-API-Key` header, checked by `denyUnauthorizedDaemonRequest()`; see [`launchDaemon()`](#launchdaemon) for `--apikeytransport url`, not recommended.

If Jeedom refuses the token or cannot be reached, the daemon does not start. See the [Secrets](https://github.com/Mips2648/jeedom-daemon-py#secrets) section of the library for details.

## Good to know

- The token is visible in `ps` for the short time the daemon is starting, but it is useless as soon as the daemon has used it, or once it has expired (5 seconds by default).
- The API key remains necessary: the daemon still authenticates its calls to the plugin callback with it, and the callback is reached over HTTP.
- If Jeedom and the daemon run in different containers, the bootstrap request does not come from `127.0.0.1` and is refused.
