<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

class AdminAuthService
{
    private const IDLE_TIMEOUT = 15 * 60;
    private const MAX_SESSION_AGE = 8 * 60 * 60;

    private Db $db;
    private TotpService $totp;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->totp = new TotpService();
    }

    public function attempt(string $username, string $password, string $otp): bool
    {
        $admin = $this->findActiveByUsername($username);

        if ($admin === null) {
            return false;
        }

        if (!password_verify($password, (string) $admin['password_hash'])) {
            return false;
        }

        if (empty($admin['totp_secret_encrypted']) || !$this->totp->verify((string) $admin['totp_secret_encrypted'], $otp)) {
            return false;
        }

        if (!session_regenerate_id(true)) {
            return false;
        }

        $stmt = $this->db->pdo()->prepare('UPDATE auth_admin_users SET last_login_at = :last_login_at WHERE id = :id');
        $stmt->execute([
            'id' => (int) $admin['id'],
            'last_login_at' => date('Y-m-d H:i:s'),
        ]);

        $now = time();
        unset($_SESSION['admin_csrf'], $_SESSION['admin_client_csrf']);
        $_SESSION['admin_user_id'] = (int) $admin['id'];
        $_SESSION['admin_authenticated_at'] = $now;
        $_SESSION['admin_last_seen_at'] = $now;

        return true;
    }

    public function currentAdmin(): ?array
    {
        $adminId = (int) ($_SESSION['admin_user_id'] ?? 0);

        if ($adminId < 1) {
            return null;
        }

        $now = time();
        $authenticatedAt = (int) ($_SESSION['admin_authenticated_at'] ?? 0);
        $lastSeenAt = (int) ($_SESSION['admin_last_seen_at'] ?? $authenticatedAt);
        if ($authenticatedAt <= 0 || $authenticatedAt > $now || $lastSeenAt > $now
            || $now - $authenticatedAt >= self::MAX_SESSION_AGE || $now - $lastSeenAt >= self::IDLE_TIMEOUT) {
            $this->logout();
            return null;
        }

        $stmt = $this->db->pdo()->prepare('SELECT id, username, last_login_at FROM auth_admin_users WHERE id = :id AND is_active = 1 LIMIT 1');
        $stmt->execute(['id' => $adminId]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($admin)) {
            $this->logout();
            return null;
        }

        $_SESSION['admin_last_seen_at'] = $now;
        return $admin;
    }

    public function logout(): void
    {
        unset(
            $_SESSION['admin_user_id'],
            $_SESSION['admin_username'],
            $_SESSION['admin_authenticated_at'],
            $_SESSION['admin_last_seen_at'],
            $_SESSION['admin_csrf'],
            $_SESSION['admin_client_csrf']
        );
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    private function findActiveByUsername(string $username): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM auth_admin_users WHERE username = :username AND is_active = 1 LIMIT 1');
        $stmt->execute(['username' => trim($username)]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($admin) ? $admin : null;
    }
}
