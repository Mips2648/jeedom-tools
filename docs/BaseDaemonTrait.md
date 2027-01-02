# `BaseDaemonTrait`

`Mips\JeedomTools\BaseDaemonTrait` is the base of the daemon traits: everything that does not depend on the transport. It comes with [`TcpSocketDaemonTrait`](TcpSocketDaemonTrait.md) and [`UnixSocketDaemonTrait`](UnixSocketDaemonTrait.md), which both include it: you do not have to `use` it yourself, and everything below is available as soon as your class uses one of them.

It covers three things:

- [**Life cycle**](#life-cycle): start the daemon and wait until it has started, tell whether it runs, stop it; for `deamon_start()`, `deamon_info()` and `deamon_stop()`.
- [**Callback**](#callback): handle the requests of the daemon to the PHP file of the plugin that it calls (bootstrap, API key check, start-up test, data).
- [**Bootstrap**](#bootstrap): start the daemon **without any secret on its command line**, with a one-time token that it exchanges for its configuration.

## Setup

A plugin with a daemon needs the four usual Jeedom methods and a callback file. With this trait, they come down to:

```PHP
public static function deamon_info() {
    $return = [];
    $return['log'] = __CLASS__;
    $return['launchable'] = 'ok'; // your own configuration check
    $return['state'] = self::isDaemonRunning() ? 'ok' : 'nok';
    return $return;
}

public static function deamon_start() {
    self::deamon_stop();
    $deamon_info = self::deamon_info();
    if ($deamon_info['launchable'] != 'ok') {
        throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
    }
    $path = realpath(__DIR__ . '/../../resources');
    return self::launchDaemon( // waits until the daemon has started
        self::PYTHON_PATH,
        "{$path}/mydaemond.py",
        'core/php/jeeCallback.php' // path of the callback in the plugin folder
    );
}

public static function deamon_stop() {
    self::stopDaemon();
    // your own clean-up, if any
}
```

The callback file:

```PHP
require_once __DIR__ . '/../../../../core/php/core.inc.php';

// bootstrap, API key check (X-API-Key header or ?apikey=), start-up test: answered here, the script stops
$data = pluginTemplate::handleDaemonCallback();

// ... handle the data sent by the daemon
pluginTemplate::handleFeedback($data);
```

`handleDaemonCallback()` replaces this usual code:

```PHP
if (!jeedom::apiAccess(init('apikey'), 'pluginTemplate')) {
    echo __("Vous n'etes pas autorisé à effectuer cette action", __FILE__);
    die();
}
if (init('test') != '') {
    echo 'OK';
    die();
}
$result = json_decode(file_get_contents('php://input'), true);
if (!is_array($result)) {
    die();
}
```

Updating the callback is required with `launchDaemon()`: the daemon, started with `--token`, sends the API key in the `X-API-Key` header, which `init('apikey')` does not read, so the old check would reject every request, and since it answers HTTP 200 the daemon would not even notice. It is recommended even for a daemon still started with `--apikey`, which sends the key in the url: `handleDaemonCallback()` accepts it too, and answers HTTP 401 instead of 200 to an invalid request. `launchDaemon()` also relies on it to know when the daemon has started.

## Life cycle

### `launchDaemon()`

Builds the command line and runs it in the background, with the output appended to the `<plugin>_daemon` log.

The daemon can be written in any language: `$interpreter` is the command that runs `$script`. It is inserted as is, so it can be a path or hold options, while `$script` is escaped with `escapeshellarg()`:

```PHP
self::launchDaemon(system::getCmdPython3(__CLASS__), "{$path}/mydaemond.py", $callback); // Python, venv managed by the Jeedom core
self::launchDaemon(self::PYTHON_PATH, "{$path}/mydaemond.py", $callback);               // Python, venv managed by the plugin
self::launchDaemon('node', "{$path}/mydaemond.js", $callback);                          // Node.js
```

`$callback` is the path of the callback file in the plugin folder, for example `'core/php/jeeMyPlugin.php'`. `launchDaemon()` builds its URL on `127.0.0.1` (`network::getNetworkAccess('internal', 'proto:127.0.0.1:port:comp')`, then `/plugins/<plugin id>/` and the path): the daemon runs on the same machine, and the bootstrap only accepts local calls. On Docker, the core replaces `127.0.0.1` by the internal address of Jeedom; see [Docker](#docker). A full URL, starting with `http://` or `https://`, is still accepted and used as is.

Arguments given to the daemon:

| Argument | Value |
| --- | --- |
| `--loglevel` | Jeedom log level of the plugin, converted with `log::convertLogLevel()` |
| transport argument | `--socketport <port>` with `TcpSocketDaemonTrait`, `--socket <path>` with `UnixSocketDaemonTrait` |
| `--callback` | URL of the callback, built from `$callback` on `127.0.0.1` (on Docker, on the internal address of Jeedom) |
| `--cycle` | `$cycle`: how often, in seconds, the daemon sends its pending data to the callback; `0.5` by default |
| `--token` | the one-time [bootstrap](#bootstrap) token |
| `--pid` | `<plugin tmp folder>/daemon.pid` |

`$extraArgs` adds more arguments (`['--maxchangespercycle' => 1000]`); keep them **non-sensitive**, as they are visible in `ps`. Every value is passed through `escapeshellarg()`.

Then it **waits until the daemon has started**, checking every 250 ms, for at most `daemonStartTimeout()` seconds (10 by default):

- the daemon is considered started when its **start-up test** (`GET <callback>?test=1`) reaches the callback, which records it through `handleDaemonTestRequest()` (called by `handleDaemonCallback()`);
- on success, `launchDaemon()` removes the `unableStartDeamon` message from the message center and returns `true`;
- otherwise, it logs an error with the `unableStartDeamon` logical id, which also creates a message in the message center, and returns `false`.

The daemon sends this test once it has its configuration, after the bootstrap. Receiving it proves that the bootstrap succeeded, that the API key is right and that the callback answers. Waiting for the pid file, as `deamon_start()` usually does, does not: `jeedomdaemon` writes it **before** the bootstrap, so a daemon that is about to stop because its bootstrap failed may look started.

This requires the callback to use `handleDaemonCallback()` (or `handleDaemonTestRequest()`): a callback that answers the test itself does not record it, and `launchDaemon()` then always returns `false` after the timeout.

Started with `--token`, as `launchDaemon()` does, `jeedomdaemon` v3 sends the API key in the `X-API-Key` header of its requests to the callback. If needed, `['--apikeytransport' => 'url']` in `$extraArgs` makes it send the key in the url (`?apikey=...`) as before v3. **This is not recommended**: the url, API key included, ends up in the access logs of the web server. `handleDaemonCallback()` accepts both, so there is no reason to use it once the callback is updated.

### `isDaemonRunning()` and `stopDaemon()`

`launchDaemon()` gives the daemon a pid file, `<plugin tmp folder>/daemon.pid` (`--pid`), which the daemon writes at start-up and removes when it stops. These two methods use it, so the plugin does not need to know its path; they therefore only work with a daemon started by `launchDaemon()`:

- `isDaemonRunning()` returns whether the process of the pid file is running (`posix_getsid()`; a zombie process, which has ended but not been reaped yet, as can happen in a container, counts as stopped), and removes a pid file left by a daemon that is no longer running. Use it for the `state` of `deamon_info()`; Jeedom relies on it to show the daemon status and to restart the daemon automatically.
- `stopDaemon()` sends `SIGTERM` to the daemon, so that it stops by itself (`jeedomdaemon` then calls `on_stop`), waits at most `daemonStopTimeout()` seconds (5 by default), kills it with `SIGKILL` if it is still running (with a warning in the log), and removes the pid file. It does nothing if there is no pid file.

The pid file tells whether the process is running, which is what Jeedom asks. Connecting to the daemon would rather tell whether it answers right now: a daemon busy for a few seconds would look stopped, and the automatic restart would kill a daemon that works.

See [Setup](#setup) for `deamon_info()` and `deamon_stop()`.

## Callback

### `handleDaemonCallback()`

Handles every request of the daemon to the plugin callback, in the order that matters:

1. a **bootstrap request** is answered, then the script stops (see [`handleDaemonBootstrapRequest()`](#handledaemonbootstraprequest)); it carries no API key, so it must come first;
2. a request with a **missing or invalid API key** is refused with HTTP 401, then the script stops (see [`denyUnauthorizedDaemonRequest()`](#denyunauthorizeddaemonrequest-isdaemonrequestauthorized-and-getdaemonrequestapikey));
3. the **start-up test** of the daemon (`GET <callback>?test=1`) is answered `OK`, with a debug log, then the script stops (see [`handleDaemonTestRequest()`](#handledaemontestrequest)); it comes after the API key check, so that nobody else gets an `OK`.

Any other request carries data: `handleDaemonCallback()` returns its body decoded as an array. If the body is not a JSON object or array, it logs a warning, answers **HTTP 400** and stops the script, so that the daemon logs an error instead of believing the data was received.

See [Setup](#setup) for the callback file. The methods it calls stay public: a plugin that needs to do something between two steps can call them itself, in the same order.

### `denyUnauthorizedDaemonRequest()`, `isDaemonRequestAuthorized()` and `getDaemonRequestApiKey()`

Every request of the daemon to the callback (the start-up test `GET <callback>?test=1` and the `POST` of data) carries the plugin API key:

- in the `X-API-Key` HTTP header with a `jeedomdaemon` v3 daemon started with `--token` (by `launchDaemon()`), or with `--apikeytransport header`;
- in the url, as the `apikey` parameter, with a `jeedomdaemon` v3 daemon started with `--apikey` (deprecated), with `--apikeytransport url`, or with older daemons.

`getDaemonRequestApiKey()` is the single place where the key is read: the header first, then the `apikey` parameter of the request (url, then POST form), or `''` if there is none. `init('apikey')` cannot be used for this, since it does not read headers.

`isDaemonRequestAuthorized()` passes that key to `jeedom::apiAccess()` for the plugin and returns the result; it returns `false` when the request carries no key.

`denyUnauthorizedDaemonRequest()`, called by `handleDaemonCallback()` right after `handleDaemonBootstrapRequest()`, does nothing for an authorized request, and otherwise logs a warning, answers **HTTP 401** and stops the script. It covers both the start-up test and the data, whatever the daemon version.

The 401 is what makes the refusal visible: the daemon only looks at the HTTP status of the answer. The usual check of Jeedom callbacks, `echo` a message then `die()`, answers HTTP 200: the daemon then believes the start-up test succeeded and starts, and every piece of data it sends is silently dropped. Use `isDaemonRequestAuthorized()` only if you need a different answer, and then make sure to send an HTTP error status.

### `handleDaemonTestRequest()`

Answers the start-up test of the daemon (`GET <callback>?test=1`) with `OK`, writes `Test from daemon` in the debug log, records that the daemon has started (which [`launchDaemon()`](#launchdaemon) waits for) and stops the script. Any other request goes through. It must be called **after** the API key check.

### `handleDaemonBootstrapRequest()`

Reads the body of the request. If it is a bootstrap request (a JSON object with a `bootstrap_token` key) it answers and stops the script, see [the exchange](#the-exchange); otherwise it returns and the callback continues normally. It must therefore be called **before** the API key check, since a bootstrap request carries no API key.

## Bootstrap

### Why

Anything passed as a command-line argument (API key, user name, password...) can be read by every local user running `ps` or looking at `/proc/<pid>/cmdline`. With the bootstrap, the daemon is started with a **one-time token** only, and exchanges it for its configuration once it is running.

### The exchange

1. **Start**: `launchDaemon()` creates a one-time token (`createDaemonBootstrapToken()`) and starts the daemon with non-sensitive arguments and `--token`.
2. **Bootstrap**: the daemon sends the token to the plugin callback, which checks it, consumes it and answers with the daemon configuration (`handleDaemonBootstrapRequest()`):
   - request: `POST <callback>` with `{"bootstrap_token": "<token>"}`;
   - response (HTTP 200): `{"apikey": "<plugin API key>", ...<getDaemonBootstrapData()>}`;
   - response when the token is unknown, already used or expired, or when the caller is not local: HTTP 403 and `{"error": "..."}`.
3. **Run**: the daemon is reachable through its transport (TCP port or Unix socket, depending on the trait you chose). It still uses the API key to authenticate its calls to the plugin callback, which checks it with `handleDaemonCallback()`.

The token:

- is 32 random bytes (64 hexadecimal characters);
- is valid for 5 seconds by default (see `daemonBootstrapTtl()`) and can be used once;
- is never stored as is: only its SHA-256 hash is kept in the Jeedom cache;
- is only accepted from `127.0.0.1` or `::1`, or, on Docker, from an address of the IP whitelist of Jeedom (see below).

### Docker

On Docker, the daemon calls Jeedom on its internal address, and the address Jeedom sees depends on the network of the container (address of the host, of the gateway...). The bootstrap is therefore checked with `jeedom::apiModeResult('localhost')`, which on Docker accepts the addresses of the IP whitelist of the Jeedom configuration (`security::whiteips`, by default `127.0.0.1;192.168.*.*;10.*.*.*;172.*.*.*`). This requires Jeedom 4.4.2 or later.

If the daemon does not start and the log of the plugin shows `Bootstrap du démon refusé : appel non local (<address>)` (translated into the language of Jeedom), add this address to the whitelist.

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

## Methods

| Method | Visibility | Description |
| --- | --- | --- |
| **Life cycle** | | |
| `launchDaemon(string $interpreter, string $script, string $callback, float $cycle = 0.5, array $extraArgs = []): bool` | public static | Starts the daemon and waits until it has started; returns `false` if it did not. |
| `isDaemonRunning(): bool` | public static | Whether the daemon process is running, from its pid file: for the `state` of `deamon_info()`. |
| `stopDaemon(): void` | public static | Stops the daemon (SIGTERM, then SIGKILL if needed): for `deamon_stop()`. |
| `daemonStartTimeout(): int` | protected static, **overridable** | How long `launchDaemon()` waits for the daemon to start, in seconds, `10` by default. |
| `daemonStopTimeout(): int` | protected static, **overridable** | How long `stopDaemon()` lets the daemon stop by itself before killing it, in seconds, `5` by default. |
| **Callback** | | |
| `handleDaemonCallback(): array` | public static | **The one to use** at the top of the callback file: answers the bootstrap and the start-up test, refuses an invalid API key or body, and returns the data sent by the daemon. |
| `handleDaemonBootstrapRequest(): void` | public static | Answers bootstrap requests (called by `handleDaemonCallback()`). |
| `denyUnauthorizedDaemonRequest(): void` | public static | Stops the script with HTTP 401 if the daemon request does not carry the right API key (called by `handleDaemonCallback()`). |
| `handleDaemonTestRequest(): void` | public static | Answers the start-up test of the daemon with `OK` and records that the daemon has started (called by `handleDaemonCallback()`). |
| `isDaemonRequestAuthorized(): bool` | public static | Checks the API key of a daemon request, sent in the `X-API-Key` header or in the url, without stopping the script. |
| `getDaemonRequestApiKey(): string` | public static | Reads that API key (used by `isDaemonRequestAuthorized()`). |
| **Bootstrap** | | |
| `getDaemonBootstrapData(): array` | protected static, **overridable** | Returns `[]` by default; override it in the plugin class to give the daemon its own secrets. |
| `daemonBootstrapTtl(): int` | protected static, **overridable** | Validity of the bootstrap token in seconds, `5` by default. Override it in the plugin class if the daemon needs more time to call the callback. |
| `createDaemonBootstrapToken(): string` | public static | Creates a one-time token (used by `launchDaemon()`). |
| **Transport** | | |
| `getDaemonTransportArgs(): array` | protected static, abstract | Implemented by `TcpSocketDaemonTrait` and `UnixSocketDaemonTrait`; not for the plugin. |

## Daemon side

Whatever its language, the daemon must implement the other half of the exchange:

- accept all the arguments listed in [`launchDaemon()`](#launchdaemon), `--cycle` included, even if it has no use for some of them (and not expect the API key, user... on the command line);
- on start, send `{"bootstrap_token": <--token>}` to `--callback`, and apply the response to its configuration (at least `apikey`); it must not start if the exchange is refused;
- then listen on its transport as usual;
- send the API key with each request to the callback, in the `X-API-Key` header (or the `apikey` url parameter);
- once it has its configuration, send its start-up test, `GET <callback>?test=1`, and expect `OK`: `launchDaemon()` waits for this request to consider the daemon started;
- write its pid in the `--pid` file at start-up and remove it when it stops, and stop cleanly on `SIGTERM`: `isDaemonRunning()` and `stopDaemon()` rely on it.

### With `jeedomdaemon`

For a daemon written in Python, the library [`jeedomdaemon`](https://github.com/Mips2648/jeedom-daemon-py) (Python 3.11 or later) implements all of this from **version 3**: add it to `resources/requirements.txt`, there is nothing to code for the bootstrap itself.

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

Its requests to the callback carry the API key in the `X-API-Key` header, checked by `handleDaemonCallback()`; see [`launchDaemon()`](#launchdaemon) for `--apikeytransport url`, not recommended.

If Jeedom refuses the token or cannot be reached, the daemon does not start. See the [Secrets](https://github.com/Mips2648/jeedom-daemon-py#secrets) section of the library for details.

## Good to know

- The token is visible in `ps` for the short time the daemon is starting, but it is useless as soon as the daemon has used it, or once it has expired (5 seconds by default).
- The API key remains necessary: the daemon still authenticates its calls to the plugin callback with it, and the callback is reached over HTTP.
