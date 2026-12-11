<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Secure private file storage. Files live in storage/private (outside the web root),
 * get random names, are MIME-sniffed and size-checked, and are only served through
 * authenticated controllers.
 */
final class Files
{
    public const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];
    public const DOC_EXT = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    /**
     * @param array $file entry from $_FILES
     * @param string[] $allowedExt
     * @return int files.id
     */
    public static function store(array $file, string $area, array $allowedExt = self::DOC_EXT, ?int $maxMb = null): int
    {
        $maxMb ??= (int) Config::get('app.uploads.max_mb', 8);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ValidationException::one('file', match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => "The file is larger than the server allows ({$maxMb} MB).",
                UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded. Please try again.',
                default => 'File upload failed. Please try again.',
            });
        }
        if (!is_uploaded_file($file['tmp_name']) && PHP_SAPI !== 'cli') throw ValidationException::one('file', 'Invalid upload.');
        $size = (int) $file['size'];
        if ($size <= 0 || $size > $maxMb * 1024 * 1024) throw ValidationException::one('file', "File must be smaller than {$maxMb} MB.");
        $orig = mb_substr(basename((string) $file['name']), 0, 180);
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        $allowedMap = Config::get('app.uploads.allowed', []);
        if (!in_array($ext, $allowedExt, true) || !isset($allowedMap[$ext])) {
            throw ValidationException::one('file', 'File type not allowed. Allowed: ' . strtoupper(implode(', ', $allowedExt)) . '.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
        if (!in_array($mime, $allowedMap[$ext], true)) throw ValidationException::one('file', 'File content does not match its extension.');
        // Reject files containing server-side code markers (defence in depth; files are never executed).
        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 4096);
        if (preg_match('/<\?php|<\?=|<script\b/i', $head) && !in_array($ext, ['csv'], true)) {
            throw ValidationException::one('file', 'The file appears to contain executable content and was rejected.');
        }
        if (in_array($ext, self::IMAGE_EXT, true) && @getimagesize($file['tmp_name']) === false) {
            throw ValidationException::one('file', 'The image file is corrupt or invalid.');
        }
        $rel = $area . '/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $abs = STORAGE_PATH . '/private/' . $rel;
        if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0750, true);
        $ok = PHP_SAPI === 'cli' ? copy($file['tmp_name'], $abs) : move_uploaded_file($file['tmp_name'], $abs);
        if (!$ok) throw new \RuntimeException('Could not save uploaded file.');
        @chmod($abs, 0640);
        return DB::insert('files', [
            'disk_path' => $rel, 'original_name' => $orig, 'mime' => $mime, 'size' => $size,
            'sha256' => hash_file('sha256', $abs), 'area' => $area, 'uploaded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Stores generated content (PDF, export) and returns files.id. */
    public static function storeContent(string $content, string $area, string $name, string $mime): int
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';
        $rel = $area . '/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $abs = STORAGE_PATH . '/private/' . $rel;
        if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0750, true);
        file_put_contents($abs, $content, LOCK_EX);
        return DB::insert('files', [
            'disk_path' => $rel, 'original_name' => $name, 'mime' => $mime, 'size' => strlen($content),
            'sha256' => hash('sha256', $content), 'area' => $area, 'uploaded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function get(int $id): ?array
    {
        $f = DB::find('files', $id);
        if (!$f) return null;
        $f['abs'] = STORAGE_PATH . '/private/' . $f['disk_path'];
        return $f;
    }

    public static function absPath(array $f): string
    {
        $abs = realpath(STORAGE_PATH . '/private/' . $f['disk_path']);
        $root = realpath(STORAGE_PATH . '/private');
        if (!$abs || !$root || !str_starts_with($abs, $root)) throw new HttpException(404);
        return $abs;
    }

    /** Streams a file to the client. Authorization must be checked by the caller. */
    public static function serve(int $id, bool $inline = true): never
    {
        $f = self::get($id);
        if (!$f) throw new HttpException(404);
        $inlineSafe = $inline && in_array($f['mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        Response::download(self::absPath($f), $f['original_name'], $f['mime'], $inlineSafe);
    }
}
