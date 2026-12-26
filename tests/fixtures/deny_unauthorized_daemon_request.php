<?php

/*
 * Runs DaemonBootstrapTrait::denyUnauthorizedDaemonRequest() in its own process, since it may exit.
 * Usage: php deny_unauthorized_daemon_request.php <header key> <url key>  (use '' for none)
 * Prints what the callback sends, then "|<http status>|<logged warning>".
 */

require __DIR__ . '/../../vendor/autoload.php';

class jeedom {
    public static function apiAccess($apikey = '', $plugin = 'core') {
        return $apikey === 'good-key';
    }
}

class log {
    public static $last = '';

    public static function add($plugin, $level, $message) {
        self::$last = "{$level}:{$message}";
    }
}

class myplugin {
    use Mips\JeedomTools\DaemonBootstrapTrait;

    protected static function getDaemonTransportArgs(): array {
        return [];
    }
}

if (($argv[1] ?? '') !== '') {
    $_SERVER['HTTP_X_API_KEY'] = $argv[1];
}
if (($argv[2] ?? '') !== '') {
    $_GET['apikey'] = $argv[2];
}

register_shutdown_function(function () {
    echo '|' . var_export(http_response_code(), true) . '|' . log::$last;
});

myplugin::denyUnauthorizedDaemonRequest();
echo 'CONTINUED';
