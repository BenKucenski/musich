<?php
declare(strict_types=1);

use Musich\Settings;
use Musich\UserAccount;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 4) {
    fwrite(STDERR, "Usage: php tasks/encrypt_mp3.php EMAIL INPUT.mp3 OUTPUT.age\n");
    exit(1);
}

try {
    require __DIR__ . '/../app/bootstrap.php';
    [, $email, $input, $output] = $argv;
    $account = UserAccount::Find($email);
    if (!$account || $account->MustChangePassword) {
        throw new RuntimeException('Sign in and finish account setup first.');
    }
    $recipient = Settings::read(Settings::forUser($account->Email))['age_recipient'] ?? '';
    if ($recipient === '' || !Settings::validRecipient($recipient)) {
        throw new RuntimeException('Save an encryption recipient in musich settings first.');
    }
    if (strtolower(pathinfo($input, PATHINFO_EXTENSION)) !== 'mp3' || !is_file($input) || !is_readable($input)) {
        throw new RuntimeException('Choose a readable .mp3 input file.');
    }
    if (strtolower(pathinfo($output, PATHINFO_EXTENSION)) !== 'age' || file_exists($output) || is_link($output)) {
        throw new RuntimeException('Choose a new .age output file.');
    }

    $temporary = dirname($output) . '/.musich-' . bin2hex(random_bytes(12)) . '.tmp';
    $stream = @fopen($temporary, 'xb');
    if ($stream === false) {
        throw new RuntimeException('Could not open the output directory for writing.');
    }

    try {
        $process = @proc_open(
            [getenv('MUSICH_AGE_BINARY') ?: 'age', '--encrypt', '--recipient', $recipient],
            [0 => ['file', $input, 'rb'], 1 => $stream, 2 => STDERR],
            $pipes
        );
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('age encryption failed. Check that age is installed and the recipient is valid.');
        }
        fclose($stream);
        if (!@link($temporary, $output)) {
            throw new RuntimeException('Could not publish the output. Check that the filesystem supports hard links and the output name is free.');
        }
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        unlink($temporary);
    }
    echo 'Encrypted ' . $output . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
