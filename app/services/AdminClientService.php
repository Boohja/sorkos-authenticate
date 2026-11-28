<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use PDO;
use PDOException;
use Throwable;

class AdminClientService
{
    private const SECRET_LOCK_NAME = "CONCAT('auth-client-secrets:', LEFT(SHA2(DATABASE(), 256), 40))";

    public const FIELDS = [
        'client_id' => ['Client ID', 128, ''],
        'name' => ['Name', 255, ''],
        'display_name' => ['Display Name', 255, ''],
        'domain' => ['Domain', 255, ''],
        'default_language' => ['Default Language', 8, 'en'],
        'allowed_languages' => ['Allowed Languages', 255, 'en,de'],
        'enabled_providers' => ['Providers', 255, 'email,google,discord'],
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM auth_clients WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function redirects(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, redirect_uri, created_at FROM auth_client_redirect_uris WHERE client_id = :id ORDER BY id ASC'
        );
        $stmt->execute(['id' => $id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function save(string $mode, ?int $sourceId, array $post, int $adminId): int
    {
        $secret = self::input($post, 'client_secret');
        $hasNewSecret = trim($secret) !== '';
        $secretLockAcquired = false;

        try {
            if ($hasNewSecret) {
                // Keep checking and saving a secret atomic across concurrent admin requests.
                $secretLockAcquired = (int) $this->pdo->query('SELECT GET_LOCK(' . self::SECRET_LOCK_NAME . ', 10)')->fetchColumn() === 1;
                if (!$secretLockAcquired) {
                    throw new DomainException('Another client secret is being saved. Try again.');
                }
            }

            $this->pdo->beginTransaction();
            $source = $sourceId === null ? [] : $this->find($sourceId, true);
            if ($source === null) {
                throw new DomainException('The source client no longer exists.');
            }

            $values = [];
            foreach (self::FIELDS as $field => [$label, $limit]) {
                $value = trim(self::input($post, $field));
                if ($value === '' && in_array($field, ['client_id', 'name', 'display_name', 'default_language'], true)) {
                    throw new DomainException($label . ' is required.');
                }
                if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
                    throw new DomainException($label . ' must contain at most ' . $limit . ' characters.');
                }
                $values[$field] = $value;
            }

            $editedId = $mode === 'edit' ? $sourceId : null;
            $this->assertClientIdAvailable($values['client_id'], $editedId);

            $values['domain'] = $values['domain'] === '' ? null : $values['domain'];
            $values['is_active'] = (int) (self::input($post, 'is_active') === '1');
            $values['is_confidential'] = (int) (self::input($post, 'is_confidential') === '1');
            $values += (new ClientConfigurationService())->applyForm($source, $post);
            $values['updated_at'] = date('Y-m-d H:i:s');

            $hasStoredSecret = $editedId !== null && !empty($source['client_secret_hash']);
            if ($values['is_confidential'] && !$hasStoredSecret && !$hasNewSecret) {
                throw new DomainException('Enter a client secret for this confidential client.');
            }

            if ($hasNewSecret) {
                if (str_contains($secret, "\0") || (PASSWORD_DEFAULT === PASSWORD_BCRYPT && strlen($secret) > 72)) {
                    throw new DomainException('Enter a client secret of up to 72 bytes without null characters.');
                }
                $signingKey = ClientRequestSigner::deriveKey($secret);
                $this->assertSecretAvailable($secret, $signingKey, $editedId);
                $values['client_secret_hash'] = password_hash($secret, PASSWORD_DEFAULT);
                $values['request_signing_key'] = $signingKey;
            }

            $redirects = preg_split('/\r\n|\r|\n/', self::input($post, 'redirect_uris'));
            $redirects = array_values(array_filter(array_map('trim', $redirects), static fn (string $uri): bool => $uri !== ''));
            $sourceUris = array_column($sourceId === null ? [] : $this->redirects($sourceId), 'redirect_uri');
            foreach ($redirects as $uri) {
                if (!in_array($uri, $sourceUris, true) && (strlen($uri) > 65535
                    || !preg_match('/^[a-z][a-z0-9+.-]*:[^\s\x00-\x1f\x7f]+$/iuD', $uri))) {
                    throw new DomainException('Enter one absolute redirect URI per line.');
                }
            }

            if ($mode === 'edit') {
                $assignments = array_map(static fn (string $column): string => $column . ' = :' . $column, array_keys($values));
                $stmt = $this->pdo->prepare('UPDATE auth_clients SET ' . implode(', ', $assignments) . ' WHERE id = :id');
                $stmt->execute($values + ['id' => $sourceId]);
                $id = $sourceId;
            } else {
                $values['created_at'] = $values['updated_at'];
                $columns = implode(', ', array_keys($values));
                $placeholders = ':' . implode(', :', array_keys($values));
                $stmt = $this->pdo->prepare("INSERT INTO auth_clients ($columns) VALUES ($placeholders)");
                $stmt->execute($values);
                $id = (int) $this->pdo->lastInsertId();
            }

            $this->saveRedirects($id, $redirects, $values['updated_at']);
            $audit = $this->pdo->prepare(
                "INSERT INTO auth_audit_log (actor_type, actor_id, action, target_type, target_id, metadata_json, created_at)
                 VALUES ('admin', :actor_id, :action, 'client', :target_id, :metadata, :created_at)"
            );
            $audit->execute([
                'actor_id' => $adminId,
                'action' => 'client.' . $mode,
                'target_id' => (string) $id,
                'metadata' => json_encode([
                    'source_client_id' => $mode === 'duplicate' ? $sourceId : null,
                    'secret_set' => $hasNewSecret,
                ], JSON_THROW_ON_ERROR),
                'created_at' => $values['updated_at'],
            ]);
            $this->pdo->commit();

            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('This Client ID is already in use.', 0, $exception);
            }

            throw $exception;
        } finally {
            if ($secretLockAcquired) {
                $this->pdo->query('SELECT RELEASE_LOCK(' . self::SECRET_LOCK_NAME . ')');
            }
        }
    }

    private function assertClientIdAvailable(string $clientId, ?int $editedId): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM auth_clients WHERE client_id = :client_id AND id <> :id');
        $stmt->execute(['client_id' => $clientId, 'id' => $editedId ?? 0]);

        if ($stmt->fetchColumn()) {
            throw new DomainException('This Client ID is already in use.');
        }
    }

    private function assertSecretAvailable(string $secret, string $signingKey, ?int $editedId): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT client_secret_hash, request_signing_key FROM auth_clients
             WHERE id <> :id AND (
                 request_signing_key = :signing_key
                 OR ((request_signing_key IS NULL OR request_signing_key = '') AND client_secret_hash IS NOT NULL)
             )"
        );
        $stmt->execute(['id' => $editedId ?? 0, 'signing_key' => $signingKey]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $client) {
            if ($client['request_signing_key'] === $signingKey || password_verify($secret, (string) $client['client_secret_hash'])) {
                throw new DomainException('This client secret is already in use. Enter a different secret.');
            }
        }
    }

    public static function input(array $post, string $field): string
    {
        return is_string($post[$field] ?? null) ? $post[$field] : '';
    }

    private function saveRedirects(int $id, array $uris, string $timestamp): void
    {
        $pending = array_count_values($uris);
        $delete = $this->pdo->prepare('DELETE FROM auth_client_redirect_uris WHERE id = :id AND client_id = :client_id');

        foreach ($this->redirects($id) as $row) {
            $uri = $row['redirect_uri'];
            if (($pending[$uri] ?? 0) > 0) {
                $pending[$uri]--;
            } else {
                $delete->execute(['id' => $row['id'], 'client_id' => $id]);
            }
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO auth_client_redirect_uris (client_id, redirect_uri, created_at) VALUES (:id, :uri, :created_at)'
        );
        foreach ($uris as $uri) {
            if ($pending[$uri] > 0) {
                $insert->execute(['id' => $id, 'uri' => $uri, 'created_at' => $timestamp]);
                $pending[$uri]--;
            }
        }
    }
}
