<?php
declare(strict_types=1);

/**
 * Detect a file's real type from its bytes (finfo / libmagic), not from its
 * name or the browser's claim, so renamed or unsupported files are refused
 * at upload instead of failing later in the worker.
 */
final class Media
{
    public const SUPPORTED = [
        'image/jpeg' => 'image',
        'image/png' => 'image',
        'image/webp' => 'image',
        'image/heic' => 'image',
        'image/heif' => 'image',
        'application/pdf' => 'pdf',
        'audio/mpeg' => 'audio',
        'audio/wav' => 'audio',
        'audio/flac' => 'audio',
        'audio/ogg' => 'audio',
        'audio/aac' => 'audio',
        'audio/mp4' => 'audio',
    ];

    // libmagic reports several audio formats under other names.
    private const ALIASES = [
        'audio/x-wav' => 'audio/wav',
        'audio/vnd.wave' => 'audio/wav',
        'audio/wave' => 'audio/wav',
        'audio/x-flac' => 'audio/flac',
        'audio/x-m4a' => 'audio/mp4',
        'audio/m4a' => 'audio/mp4',
        'audio/x-hx-aac-adts' => 'audio/aac',
        'audio/x-aac' => 'audio/aac',
        'application/ogg' => 'audio/ogg',
        'audio/mp3' => 'audio/mpeg',
        'audio/x-mpeg' => 'audio/mpeg',
    ];

    /** @return array{mime: ?string, kind: ?string} */
    public static function detect(string $bytes, string $filename = ''): array
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: null;
        if ($mime !== null) {
            $mime = self::ALIASES[$mime] ?? $mime;
        }
        // .m4a voice memos are MP4 containers; accept them only when named as audio.
        if ($mime === 'video/mp4' && preg_match('/\.(m4a|mp4a)$/i', $filename)) {
            $mime = 'audio/mp4';
        }
        return ['mime' => $mime, 'kind' => self::SUPPORTED[$mime ?? ''] ?? null];
    }

    public static function summary(): string
    {
        return 'JPEG, PNG, WEBP, HEIC images; PDF documents; MP3, WAV, FLAC, OGG, AAC, M4A audio';
    }
}
