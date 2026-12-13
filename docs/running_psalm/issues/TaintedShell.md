# TaintedShell

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when user-controlled input can be passed into an `exec` call or similar.

## Risk

User input that reaches a shell command lets an attacker run commands with the rights of the PHP process.

## Example

```php
<?php

$command = $_GET["command"];

runCode($command);

function runCode(string $command) {
    exec($command);
}
```

The arguments of a command given as an array are escaped, but Psalm reports all those after the `-c` of a shell, and all
those of `ssh`, which the shell of the server runs:

```php
<?php

$name = (string) $_GET["name"];

proc_open(["ls", $name], [], $pipes); // no issue
proc_open([$name, "-l"], [], $pipes); // TaintedShell
proc_open(["bash", "-c", "ls " . $name], [], $pipes); // TaintedShell
proc_open(["bash", "-c", "ls " . escapeshellarg($name)], [], $pipes); // no issue
proc_open(["ssh", "example.com", "ls", $name], [], $pipes); // TaintedShell
proc_open(["bash", "-c", 'ls "$1"', "bash", $name], [], $pipes); // TaintedShell
proc_open(["bash", "script.sh", $name], [], $pipes); // no issue
```

## Mitigations

- Avoid the shell: use the PHP function that does the job.
- Pass each argument through `escapeshellarg()` (and the command through `escapeshellcmd()`), or pass the arguments as an array to `proc_open()`, without a shell (`bash -c`) as the program.
- Check input against an allowlist.

## Further resources

- [OWASP Wiki for Command Injection](https://owasp.org/www-community/attacks/Command_Injection)
- [OS Command Injection Defense Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/OS_Command_Injection_Defense_Cheat_Sheet.html)
- [CWE-78](https://cwe.mitre.org/data/definitions/78.html)
