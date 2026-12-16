<?php
declare(strict_types=1);

final class FileService
{
    /** Streams a stored file after checking that the viewer is allowed to see it. */
    public static function serve(int $fileId, int $me): void
    {
        $f = Database::one('SELECT * FROM files WHERE id = ?', [$fileId]);
        if (!$f) {
            throw new HttpException('File not found', 404, 'not_found');
        }
        $allowed = $f['purpose'] === 'avatar' || (int)$f['owner_id'] === $me || Database::val(
            'SELECT 1 FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ? AND cm.left_at IS NULL
             WHERE m.file_id = ? AND m.deleted_at IS NULL LIMIT 1',
            [$me, $fileId]
        );
        if (!$allowed) {
            throw new HttpException('File not found', 404, 'not_found');
        }
        $path = BASE_PATH . '/storage/files/' . $f['stored_path'];
        if (!is_file($path)) {
            throw new HttpException('File not found', 404, 'not_found');
        }
        $size = filesize($path);
        $inline = preg_match('#^(image/(jpeg|png|webp|gif)|audio/|video/|application/pdf)#', $f['mime']) === 1;
        $start = 0;
        $end = $size - 1;
        $status = 200;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] !== '') {
                $start = (int)$m[1];
                $end = $m[2] !== '' ? min((int)$m[2], $size - 1) : $size - 1;
            } elseif ($m[2] !== '') {
                $start = max(0, $size - (int)$m[2]);
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                return;
            }
            $status = 206;
        }
        http_response_code($status);
        header('Content-Type: ' . $f['mime']);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        if ($status === 206) {
            header("Content-Range: bytes $start-$end/$size");
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, max-age=86400');
        $name = rawurlencode($f['original_name']);
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''$name");
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $fp = fopen($path, 'rb');
        fseek($fp, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fp)) {
            $chunk = fread($fp, min(8192, $left));
            echo $chunk;
            $left -= strlen($chunk);
        }
        fclose($fp);
    }

    public static function remove(int $fileId): void
    {
        $f = Database::one('SELECT stored_path FROM files WHERE id = ?', [$fileId]);
        if ($f) {
            @unlink(BASE_PATH . '/storage/files/' . $f['stored_path']);
            Database::run('DELETE FROM files WHERE id = ?', [$fileId]);
        }
    }
}
