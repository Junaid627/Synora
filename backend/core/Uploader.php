<?php
declare(strict_types=1);

/** Validates and stores uploads OUTSIDE the web root (storage/files). Files are served through api/v1/files/{id}. */
final class Uploader
{
    private const ALLOWED = [
        'avatar' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'],
        'attachment' => [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
            'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/zip' => 'zip',
            'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/ogg' => 'ogg', 'video/mp4' => 'mp4', 'video/webm' => 'webm',
        ],
        'voice' => ['audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/mp4' => 'm4a', 'video/mp4' => 'm4a'],
    ];

    public static function store(array $file, string $purpose, int $ownerId): array
    {
        $allowed = self::ALLOWED[$purpose] ?? throw new HttpException('Unsupported upload purpose', 400);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $msg = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'File is too large' : 'Upload failed';
            throw new HttpException($msg, 413, 'upload_failed');
        }
        $max = (require BASE_PATH . '/config/config.php')['upload_max_bytes'];
        if ($file['size'] > $max || $file['size'] <= 0) {
            throw new HttpException('File is too large (max ' . intdiv($max, 1048576) . ' MB)', 413, 'upload_too_large');
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new HttpException('Invalid upload', 400);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
        if ($mime === 'application/octet-stream' && $purpose === 'attachment' && str_ends_with(strtolower($file['name']), '.docx')) {
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        }
        if (!isset($allowed[$mime])) {
            throw new HttpException('This file type is not allowed', 415, 'upload_type');
        }
        $dir = BASE_PATH . '/storage/files/' . gmdate('Y/m');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new RuntimeException('Cannot create storage directory');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $dest = "$dir/$name";

        if ($purpose === 'avatar') {
            self::saveAvatar($file['tmp_name'], $dest, $mime);
            $mime = 'image/jpeg';
            $dest = preg_replace('/\.\w+$/', '.jpg', $dest);
            $name = basename($dest);
        } elseif (!move_uploaded_file($file['tmp_name'], $dest)) {
            throw new RuntimeException('Cannot store file');
        }
        $original = preg_replace('/[^\p{L}\p{N}\._\- ]+/u', '_', basename((string)$file['name']));
        $original = mb_substr($original === '' ? 'file' : $original, 0, 200);
        $id = Database::insert(
            'INSERT INTO files (owner_id, purpose, original_name, stored_path, mime, size_bytes, sha256) VALUES (?,?,?,?,?,?,?)',
            [$ownerId, $purpose, $original, gmdate('Y/m') . '/' . $name, $mime, filesize($dest), hash_file('sha256', $dest)]
        );
        return Database::one('SELECT * FROM files WHERE id = ?', [$id]);
    }

    /** Re-encodes the avatar as a 512px square JPEG, which also strips any hidden payload. */
    private static function saveAvatar(string $src, string $dest, string $mime): void
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new HttpException('Avatar upload needs the PHP GD extension. In XAMPP enable extension=gd in php.ini and restart Apache.', 501, 'gd_missing');
        }
        $img = @imagecreatefromstring((string)file_get_contents($src));
        if (!$img) {
            throw new HttpException('Invalid image', 415, 'upload_type');
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $side = min($w, $h);
        $out = imagecreatetruecolor(512, 512);
        imagecopyresampled($out, $img, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 512, 512, $side, $side);
        $dest = preg_replace('/\.\w+$/', '.jpg', $dest);
        imagejpeg($out, $dest, 88);
        imagedestroy($img);
        imagedestroy($out);
    }
}
