<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;

class AvatarService
{
    private const SIZE = 512;
    public const MAX_BYTES = 1048576;

    public function __construct(private Db $db)
    {
    }

    public function save(int $userId, string $baseUrl, string $upload): void
    {
        $jpeg = self::normalize($upload);
        $key = bin2hex(random_bytes(24));
        $url = rtrim($baseUrl, '/') . '/avatars/' . $key . '.jpg';
        $this->write($userId, $url, $key, $jpeg);
    }

    public function delete(int $userId): void
    {
        $this->write($userId, null, null, null);
    }

    public function image(string $key): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT avatar.jpeg FROM auth_user_avatars avatar
             INNER JOIN auth_users u ON u.id = avatar.user_id
             WHERE avatar.image_key = :image_key AND u.disabled_at IS NULL'
        );
        $stmt->execute(['image_key' => $key]);
        $image = $stmt->fetchColumn();

        return is_string($image) ? $image : null;
    }

    private static function normalize(string $upload): string
    {
        $info = strlen($upload) <= self::MAX_BYTES ? @getimagesizefromstring($upload) : false;
        if ($info === false || $info[0] !== self::SIZE || $info[1] !== self::SIZE || $info[2] !== IMAGETYPE_JPEG) {
            throw new InvalidArgumentException('Expected a square 512 px JPEG.');
        }

        $image = @imagecreatefromstring($upload);
        if ($image === false) {
            throw new InvalidArgumentException('The JPEG could not be decoded.');
        }

        ob_start();
        try {
            $encoded = imagejpeg($image, null, 90);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (!$encoded || $jpeg === false || $jpeg === '') {
            throw new \RuntimeException('Could not encode the avatar.');
        }

        return $jpeg;
    }

    private function write(int $userId, ?string $url, ?string $key, ?string $jpeg): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();

        try {
            // Updating the user first serializes concurrent changes to their image.
            $update = $pdo->prepare(
                'UPDATE auth_users SET avatar_url = :url, updated_at = :updated_at
                 WHERE id = :id AND disabled_at IS NULL'
            );
            $update->execute(['url' => $url, 'updated_at' => date('Y-m-d H:i:s'), 'id' => $userId]);

            if ($update->rowCount() > 0) {
                if ($jpeg === null) {
                    $delete = $pdo->prepare('DELETE FROM auth_user_avatars WHERE user_id = :user_id');
                    $delete->execute(['user_id' => $userId]);
                } else {
                    $save = $pdo->prepare(
                        'INSERT INTO auth_user_avatars (user_id, image_key, jpeg) VALUES (:user_id, :image_key, :jpeg)
                         ON DUPLICATE KEY UPDATE image_key = VALUES(image_key), jpeg = VALUES(jpeg)'
                    );
                    $save->bindValue('user_id', $userId, PDO::PARAM_INT);
                    $save->bindValue('image_key', $key);
                    $save->bindValue('jpeg', $jpeg, PDO::PARAM_LOB);
                    $save->execute();
                }
            }

            $pdo->commit();
        } catch (\Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
    }
}
