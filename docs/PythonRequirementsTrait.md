# `PythonRequirementsTrait`

`Mips\JeedomTools\PythonRequirementsTrait` checks that the Python packages listed in a plugin's `requirements.txt` are installed in the expected versions. It is meant to be used in `dependancy_info()`.

## Methods

All the methods of this trait are `private static`: call them with `self::` from the class that uses the trait.

### `pythonRequirementsInstalled(string $pythonPath, string $requirementsPath): bool`

Returns `true` if every requirement is satisfied.

- Returns `false` if the Python executable or the requirements file does not exist.
- Runs `<python> -m pip freeze` and reads the requirements file.
- Compares each requirement line with the installed packages:

| Requirement | Satisfied when |
| --- | --- |
| `package==1.2.3` | the installed version is exactly `1.2.3` |
| `package>=1.2.3` | the installed version is at least `1.2.3` |
| `package~=1.2.3` | the installed version is at least `1.2.3` |
| `package` | the package is installed, whatever its version |

- Lines that are not valid requirements (empty lines, comments, options...) are ignored. Extras (`package[extra]`), environment markers (`; ...`) and trailing constraints (`, ...`) are accepted but only the name, the operator and the first version are used.
- The reason for a failure (package missing, wrong version) is written to the plugin log at `debug` level.

It relies on `exec()` and `cat`, so it is meant for the Linux hosts that run Jeedom.

### `getRequiredPackageDetail(string $requirementLine, &$packageDetail): bool`

Internal helper. Parses one requirement line and returns `true` if it is a valid requirement. `$packageDetail` then contains the regular expression match, notably:

- `name`: the package name
- `operator`: `==`, `>=` or `~=` (absent if none)
- `version`: the requested version (absent if none)

### `getInstalledPackageDetail(string $packageName, array $installedPackages, &$packageDetail): bool`

Internal helper. Looks for a package in the output lines of `pip freeze` and returns `true` if it is installed. `$packageDetail[1]` then contains the installed version.

## Example

`resources/requirements.txt`:

```
aiohttp>=3.9
requests==2.31.0
jeedomdaemon
```

Plugin class:

```PHP
require_once __DIR__ . '/../../vendor/autoload.php';

use Mips\JeedomTools\PythonRequirementsTrait;

class pluginTemplate extends eqLogic {
    use PythonRequirementsTrait;

    const PYTHON_PATH = __DIR__ . '/../../resources/venv/bin/python3';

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
