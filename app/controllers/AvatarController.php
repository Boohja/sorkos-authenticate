<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AvatarService;
use App\Services\SessionService;
use Base;
use InvalidArgumentException;
use PDOException;
use Throwable;

class AvatarController
{
    public static function csrfToken(int $userId): string
    {
        $_SESSION['account_avatar_csrf'] ??= bin2hex(random_bytes(32));

        return hash_hmac('sha256', (string) $userId, $_SESSION['account_avatar_csrf']);
    }

    public function change(Base $f3, bool $delete): void
    {
        $db = $f3->get('DB');
        $config = (array) $f3->get('APP_CONFIG');
        $user = (new SessionService($db, $config))->currentUser();

        header('Cache-Control: no-store');
        if ($user === null) {
            $this->error(401, 'session-expired');
            return;
        }

        $id = (int) $user['id'];
        $token = $f3->get('HEADERS.X-Avatar-Csrf');
        if (!is_string($token) || !hash_equals(self::csrfToken($id), $token)) {
            $this->error(403, 'stale-page');
            return;
        }

        $avatars = new AvatarService($db);
        try {
            if ($delete) {
                $avatars->delete($id);
            } else {
                $jpeg = $this->uploadedJpeg();
                if ($jpeg === null) {
                    return;
                }
                if (!function_exists('imagejpeg') || !(imagetypes() & IMG_JPG)) {
                    error_log('Avatar upload requires PHP GD with JPEG support.');
                    $this->error(503, 'image-processing');
                    return;
                }

                $avatars->save($id, (string) ($config['app']['base_url'] ?? ''), $jpeg);
            }
        } catch (InvalidArgumentException) {
            $this->error(422, 'invalid-image');
            return;
        } catch (PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            error_log('Avatar storage failed. SQLSTATE ' . $exception->getCode() . ', driver code ' . $driverCode);
            $this->error(503, $driverCode === 1146 ? 'storage-not-ready' : 'storage');
            return;
        } catch (Throwable $exception) {
            error_log('Avatar change failed: ' . get_class($exception));
            $this->error(500, 'server');
            return;
        }

        http_response_code(204);
    }

    private function uploadedJpeg(): ?string
    {
        $file = $_FILES['avatar'] ?? [];
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || (int) ($file['size'] ?? 0) > AvatarService::MAX_BYTES
            || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > AvatarService::MAX_BYTES + 4096
        ) {
            $this->error(413, 'too-large');
            return null;
        }
        if ($error === UPLOAD_ERR_PARTIAL) {
            $this->error(400, 'upload-interrupted');
            return null;
        }
        if (in_array($error, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
            error_log('PHP rejected the avatar upload. Upload error ' . $error);
            $this->error(503, 'image-processing');
            return null;
        }

        $path = $file['tmp_name'] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            $this->error(400, 'missing-upload');
            return null;
        }

        $jpeg = @file_get_contents($path, false, null, 0, AvatarService::MAX_BYTES + 1);
        if ($jpeg === false) {
            error_log('Avatar upload could not be read from temporary storage.');
            $this->error(503, 'image-processing');
            return null;
        }

        return $jpeg;
    }

    private function error(int $status, string $code): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $code]);
    }

    public function image(Base $f3, array $params): void
    {
        header('Cache-Control: no-store');
        $db = $f3->get('DB');
        $jpeg = preg_match('/^([a-f0-9]{48})\.jpg$/D', (string) ($params['key'] ?? ''), $match) === 1
            && $db->isConfigured() ? (new AvatarService($db))->image($match[1]) : null;

        if ($jpeg === null) {
            http_response_code(404);
            return;
        }

        header('Content-Type: image/jpeg');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: cross-origin');
        echo $jpeg;
    }
}
