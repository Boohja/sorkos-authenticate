<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use lbuchs\WebAuthn\Attestation\AuthenticatorData;
use lbuchs\WebAuthn\WebAuthn;
use Throwable;

require_once dirname(__DIR__, 2) . '/lib/webauthn/src/WebAuthn.php';

final class PasskeyService
{
    private const CHALLENGE_TTL = 120;

    public function __construct(private Db $db, private string $origin)
    {
    }

    public static function origin(array $config): ?string
    {
        $url = parse_url((string) ($config['app']['base_url'] ?? ''));
        $scheme = strtolower($url['scheme'] ?? '');
        $host = strtolower($url['host'] ?? '');
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && $host === 'localhost'))) {
            return null;
        }

        $port = $url['port'] ?? ($scheme === 'https' ? 443 : 80);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        return $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
    }

    public static function available(Db $db, array $config): bool
    {
        return self::origin($config) !== null && $db->isConfigured() && extension_loaded('openssl');
    }

    public function rows(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, label, created_at, last_used_at
             FROM auth_passkeys WHERE user_id = :user_id ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    public function registrationOptions(array $user, string $binding): object
    {
        $stmt = $this->db->pdo()->prepare('SELECT credential_id FROM auth_passkeys WHERE user_id = :user_id');
        $stmt->execute(['user_id' => (int) $user['id']]);
        $webauthn = $this->webauthn();
        $options = $webauthn->getCreateArgs(
            $this->userHandle($user),
            (string) ($user['email'] ?: $user['public_id']),
            (string) ($user['display_name'] ?: $user['email'] ?: $user['public_id']),
            timeout: 90,
            requireResidentKey: 'required',
            requireUserVerification: 'required',
            excludeCredentialIds: $stmt->fetchAll(\PDO::FETCH_COLUMN),
        );
        $options->publicKey->attestation = 'none';
        unset($options->publicKey->extensions);
        $this->rememberChallenge('register', $binding, $webauthn);

        return $options;
    }

    public function register(array $user, string $binding, array $input): void
    {
        $challenge = $this->takeChallenge('register', $binding);
        [$credentialId, $clientData, $response] = $this->credential($input);
        $label = is_string($input['label'] ?? null) ? trim($input['label']) : '';
        if (!preg_match('/^[^\p{C}]{0,80}$/uD', $label)) {
            throw new InvalidArgumentException('Invalid passkey label.');
        }

        $data = $this->webauthn()->processCreate(
            $clientData,
            $this->decode($response['attestationObject'] ?? null),
            $challenge,
            requireUserVerification: true,
        );
        if (!hash_equals($data->credentialId, $credentialId) || ($data->isBackedUp && !$data->isBackupEligible)) {
            throw new InvalidArgumentException('Invalid passkey registration.');
        }

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO auth_passkeys (user_id, credential_hash, credential_id, public_key, signature_count, backup_eligible, label)
             VALUES (:user_id, :credential_hash, :credential_id, :public_key, :signature_count, :backup_eligible, :label)'
        );
        $stmt->execute([
            'user_id' => (int) $user['id'],
            'credential_hash' => hash('sha256', $credentialId, true),
            'credential_id' => $credentialId,
            'public_key' => $data->credentialPublicKey,
            'signature_count' => $data->signatureCounter,
            'backup_eligible' => (int) $data->isBackupEligible,
            'label' => $label,
        ]);
    }

    public function authenticationOptions(string $purpose, string $binding): object
    {
        $webauthn = $this->webauthn();
        $options = $webauthn->getGetArgs(timeout: 90, requireUserVerification: 'required');
        $this->rememberChallenge($purpose, $binding, $webauthn);

        return $options;
    }

    public function authenticate(string $purpose, string $binding, array $input, ?int $expectedUserId): array
    {
        $challenge = $this->takeChallenge($purpose, $binding);
        [$credentialId, $clientData, $response] = $this->credential($input);
        $handle = $this->decode($response['userHandle'] ?? null, 64);
        $authenticatorData = $this->decode($response['authenticatorData'] ?? null);
        $signature = $this->decode($response['signature'] ?? null, 1024);
        $flags = new AuthenticatorData($authenticatorData);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'SELECT u.*, p.id AS passkey_id, p.credential_id, p.public_key, p.signature_count, p.backup_eligible
                 FROM auth_passkeys p INNER JOIN auth_users u ON u.id = p.user_id
                 WHERE p.credential_hash = :credential_hash AND u.disabled_at IS NULL FOR UPDATE'
            );
            $stmt->execute(['credential_hash' => hash('sha256', $credentialId, true)]);
            $user = $stmt->fetch();

            if (!$user || !hash_equals($user['credential_id'], $credentialId)
                || !hash_equals($this->userHandle($user), $handle)
                || ($expectedUserId !== null && (int) $user['id'] !== $expectedUserId)
                || (bool) $user['backup_eligible'] !== $flags->getIsBackupEligible()
                || ($flags->getIsBackup() && !$flags->getIsBackupEligible())) {
                throw new InvalidArgumentException('Passkey could not be verified.');
            }

            $webauthn = $this->webauthn();
            $previousCount = (int) $user['signature_count'];
            $webauthn->processGet(
                $clientData,
                $authenticatorData,
                $signature,
                $user['public_key'],
                $challenge,
                // Synced copies can have independent counters.
                prevSignatureCnt: $user['backup_eligible'] ? null : $previousCount,
                requireUserVerification: true,
            );

            $update = $pdo->prepare(
                'UPDATE auth_passkeys SET last_used_at = NOW(), signature_count = :signature_count WHERE id = :id'
            );
            $update->execute([
                'id' => (int) $user['passkey_id'],
                'signature_count' => max($previousCount, $webauthn->getSignatureCounter() ?? 0),
            ]);
            $updateUser = $pdo->prepare('UPDATE auth_users SET last_login_at = NOW() WHERE id = :id');
            $updateUser->execute(['id' => (int) $user['id']]);
            $pdo->commit();

            return $user;
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
    }

    public function delete(int $userId, int $passkeyId): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM auth_passkeys WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $passkeyId, 'user_id' => $userId]);
    }

    private function webauthn(): WebAuthn
    {
        return new WebAuthn('Sorkos', parse_url($this->origin, PHP_URL_HOST), ['none'], true);
    }

    private function userHandle(array $user): string
    {
        return hash('sha256', 'sorkos-passkey:' . $user['public_id'], true);
    }

    private function rememberChallenge(string $purpose, string $binding, WebAuthn $webauthn): void
    {
        $_SESSION['passkey_challenges'][$purpose] = [
            'challenge' => $webauthn->getChallenge()->getBinaryString(),
            'binding' => $binding,
            'expires_at' => time() + self::CHALLENGE_TTL,
        ];
    }

    private function takeChallenge(string $purpose, string $binding): string
    {
        $stored = $_SESSION['passkey_challenges'][$purpose] ?? null;
        unset($_SESSION['passkey_challenges'][$purpose]);

        if ($stored === null || !hash_equals($stored['binding'], $binding) || $stored['expires_at'] < time()) {
            throw new InvalidArgumentException('Passkey challenge has expired.');
        }

        return $stored['challenge'];
    }

    private function credential(array $input): array
    {
        $response = $input['response'] ?? null;
        if (($input['type'] ?? null) !== 'public-key' || !is_array($response)) {
            throw new InvalidArgumentException('Invalid passkey response.');
        }

        $credentialId = $this->decode($input['rawId'] ?? null, 1023);
        $clientData = $this->decode($response['clientDataJSON'] ?? null, 4096);
        $client = json_decode($clientData, true);
        if (!is_array($client) || ($client['origin'] ?? null) !== $this->origin
            || ($client['crossOrigin'] ?? false) !== false || isset($client['topOrigin'])
            || !is_string($client['challenge'] ?? null) || !is_string($client['type'] ?? null)) {
            throw new InvalidArgumentException('Invalid passkey origin or client data.');
        }

        return [$credentialId, $clientData, $response];
    }

    private function decode(mixed $value, int $maxBytes = 16384): string
    {
        if (!is_string($value) || strlen($value) > (int) ceil($maxBytes * 4 / 3)
            || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new InvalidArgumentException('Invalid passkey response encoding.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > $maxBytes) {
            throw new InvalidArgumentException('Invalid passkey response length.');
        }

        return $decoded;
    }
}
