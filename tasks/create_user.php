<?php
declare(strict_types=1);

/**
 * Creates a user account. There is no web registration; this is the only way to make one.
 *
 *   php tasks/create_user.php
 *
 * It asks for the email address and a first password to give the person. The password isn't shown
 * while you type, and is deliberately not accepted as an argument, where shell history would keep
 * it. The account is marked "reset_password": they must choose their own password at first sign-in.
 * Piped input works too: one line each for email, password and password again.
 */

use Musich\UserAccount;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}



function Fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function ReadLineInput(): string
{
    $line = fgets(STDIN);
    if ($line === false) {
        Fail(PHP_EOL . 'No input. Nothing was created.');
    }
    // Windows PowerShell can put a UTF-8 byte order mark in front of piped text
    if (str_starts_with($line, "\xEF\xBB\xBF")) {
        $line = substr($line, 3);
    }
    return rtrim($line, "\r\n");
}

function Prompt(string $label): string
{
    echo $label;
    return ReadLineInput();
}

/** Never falls back to showing the password: if it can't be hidden, the task stops. */
function PromptPassword(string $label): string
{
    echo $label;

    if (!stream_isatty(STDIN)) {
        return ReadLineInput(); // piped: there's nothing on screen to hide
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        $mode = trim((string)shell_exec('stty -g'));
        if ($mode === '') {
            Fail(PHP_EOL . 'Could not hide the password input.');
        }
        exec('stty -echo', $output, $status);
        if ($status !== 0) {
            Fail('Could not hide the password input.');
        }
        try {
            return ReadLineInput();
        } finally {
            shell_exec('stty ' . escapeshellarg($mode));
            echo PHP_EOL;
        }
    }

    // PHP can't turn off echo on Windows, so PowerShell reads the keys without showing them.
    // The password comes back base64 encoded so the console code page can't change it.
    $script = <<<'PS'
$ErrorActionPreference = 'Stop'
$text = New-Object System.Text.StringBuilder
while ($true) {
    $key = [Console]::ReadKey($true)
    if ($key.Key -eq 'Enter') { break }
    if ($key.Key -eq 'Backspace') {
        if ($text.Length -gt 0) { [void]$text.Remove($text.Length - 1, 1) }
    } elseif ($key.KeyChar -ne [char]0) {
        [void]$text.Append($key.KeyChar)
    }
}
[Console]::Out.Write('ok:' + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($text.ToString())))
PS;

    $powershell = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    $pipes = [];
    $process = proc_open(
        [$powershell, '-NoProfile', '-NoLogo', '-EncodedCommand', base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        Fail(PHP_EOL . 'Could not hide the password input.');
    }
    $output = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    echo PHP_EOL;

    $password = $exit === 0 && str_starts_with($output, 'ok:') ? base64_decode(substr($output, 3), true) : false;
    if ($password === false) {
        Fail('Could not read the password. Nothing was created.');
    }
    return $password;
}

try {
    require __DIR__ . '/../app/bootstrap.php';
    echo 'Create a user account' . PHP_EOL;

    $email = Prompt('Email: ');
    if ($problem = UserAccount::EmailProblem($email)) {
        Fail($problem);
    }
    if (UserAccount::Find($email)) {
        Fail('An account already exists for ' . UserAccount::NormalizeEmail($email));
    }

    $password = PromptPassword('Password: ');
    if ($problem = UserAccount::PasswordProblem($password)) {
        Fail($problem);
    }
    if (PromptPassword('Confirm password: ') !== $password) {
        Fail('The passwords do not match. Nothing was created.');
    }

    // the person chooses their own password when they first sign in
    $account = UserAccount::Create($email, $password, mustChangePassword: true);
} catch (RuntimeException|InvalidArgumentException $e) {
    Fail($e->getMessage());
}

echo 'Created the account for ' . $account->Email . PHP_EOL;
echo 'They must choose a new password when they first sign in.' . PHP_EOL;
echo UserAccount::FileFor($account->Email) . PHP_EOL;
