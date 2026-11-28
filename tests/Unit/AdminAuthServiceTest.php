<?php

use App\Services\AdminAuthService;
use App\Services\Db;

it('does not write sensitive data to output during failed admin login attempts', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec(
        'CREATE TABLE auth_admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            totp_secret_encrypted TEXT,
            is_active INTEGER NOT NULL,
            last_login_at TEXT
        )'
    );
    $stmt = $pdo->prepare(
        'INSERT INTO auth_admin_users (username, password_hash, totp_secret_encrypted, is_active)
         VALUES (:username, :password_hash, :totp_secret, 1)'
    );
    $stmt->execute([
        'username' => 'admin',
        'password_hash' => password_hash('correct-password', PASSWORD_DEFAULT),
        'totp_secret' => 'SECRETSECRET',
    ]);

    $db = new class($pdo) extends Db {
        public function __construct(private PDO $pdo)
        {
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function pdo(): PDO
        {
            return $this->pdo;
        }
    };

    ob_start();
    $result = (new AdminAuthService($db))->attempt('admin', 'wrong-password', '000000');
    $output = ob_get_clean();

    expect($result)->toBeFalse()
        ->and($output)->toBe('');
});

it('clears expired admin privileges and CSRF tokens while retaining the public flow', function (int $authenticatedAge, int $idleAge): void {
    $db = new class extends Db {
        public function __construct()
        {
        }

        public function pdo(): PDO
        {
            throw new LogicException('Expired sessions must be rejected before looking up the admin.');
        }
    };

    $previousSession = $_SESSION ?? [];
    $now = time();
    $_SESSION = [
        'admin_user_id' => 7,
        'admin_authenticated_at' => $now - $authenticatedAge,
        'admin_last_seen_at' => $now - $idleAge,
        'admin_csrf' => 'test-admin-token',
        'pending_authorize' => ['client_id' => 'public-flow'],
    ];

    try {
        expect((new AdminAuthService($db))->currentAdmin())->toBeNull()
            ->and($_SESSION)->toBe(['pending_authorize' => ['client_id' => 'public-flow']]);
    } finally {
        $_SESSION = $previousSession;
    }
})->with([
    'idle timeout' => [901, 901],
    'absolute timeout' => [28801, 5],
]);
