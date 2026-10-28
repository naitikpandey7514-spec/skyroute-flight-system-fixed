<?php
declare(strict_types=1);

// Creates an administrator account from the command line. There is no default admin password.
// Usage (from /backend):
//   php bin/create_admin.php --email=ops@example.com --name="Full Name"
// Password: set SKYROUTE_ADMIN_PASSWORD for automation, or enter it at the secure prompt.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Repositories\UserRepository;
use SkyRoute\Services\AuditLogger;
use SkyRoute\Services\PasswordPolicy;

$options = getopt('', ['email:', 'name:']);
$email = mb_strtolower(trim((string) ($options['email'] ?? '')));
$name = trim((string) ($options['name'] ?? ''));

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($name) < 2) {
    fwrite(STDERR, "Usage: php bin/create_admin.php --email=ops@example.com --name=\"Full Name\"\n");
    exit(1);
}

$users = new UserRepository();
if ($users->findByEmail($email) !== null) {
    fwrite(STDERR, "An account with this email already exists. Remove it manually or use a different email.\n");
    exit(1);
}

$password = getenv('SKYROUTE_ADMIN_PASSWORD');
if ($password === false || $password === '') {
    fwrite(STDOUT, 'New admin password (input hidden): ');
    $isTty = function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($isTty) {
        shell_exec('stty -echo');
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if ($isTty) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
}

$errors = PasswordPolicy::errors($password, $email);
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

$id = $users->create([
    'full_name' => $name,
    'email' => $email,
    'mobile' => null,
    'date_of_birth' => null,
    'password_hash' => PasswordPolicy::hash($password),
], [], 'admin');

(new AuditLogger())->record($id, 'admin.created_via_cli', 'user', (string) $id, ['role' => 'admin']);
echo "Administrator account created (id {$id}). Log in and change the password from your profile.\n";
