<?php
/**
 * Shared settings for media used by the blog post builder: which file types
 * each kind of media accepts, and how large an upload may be.
 */

if (!function_exists('blogMediaIniBytes')) {
    function blogMediaIniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $number = (float) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => (int) ($number * 1024 * 1024 * 1024),
            'm' => (int) ($number * 1024 * 1024),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }
}

if (!function_exists('blogMediaKinds')) {
    /**
     * Allowed extensions, the MIME types finfo may report for them, and the
     * size this site allows before the server's own PHP limits apply.
     */
    function blogMediaKinds(): array
    {
        return [
            'image' => [
                'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
                'mime_prefixes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
                'max' => defined('MAX_IMAGE_SIZE') ? (int) MAX_IMAGE_SIZE : 10 * 1024 * 1024,
            ],
            'video' => [
                'extensions' => ['mp4', 'webm', 'm4v'],
                'mime_prefixes' => ['video/', 'application/octet-stream'],
                'max' => 200 * 1024 * 1024,
            ],
            'audio' => [
                'extensions' => ['mp3', 'm4a', 'ogg', 'oga', 'wav'],
                'mime_prefixes' => ['audio/', 'video/mp4', 'video/ogg', 'application/ogg', 'application/octet-stream'],
                'max' => 50 * 1024 * 1024,
            ],
            'file' => [
                'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'zip'],
                'mime_prefixes' => [],
                'max' => defined('MAX_DOCUMENT_SIZE') ? (int) MAX_DOCUMENT_SIZE : 20 * 1024 * 1024,
            ],
        ];
    }
}

if (!function_exists('blogMediaLimit')) {
    /** The largest upload of this kind that will actually get through, in bytes. */
    function blogMediaLimit(string $kind): int
    {
        $kinds = blogMediaKinds();
        $limits = array_filter([
            $kinds[$kind]['max'] ?? 0,
            blogMediaIniBytes((string) ini_get('upload_max_filesize')),
            blogMediaIniBytes((string) ini_get('post_max_size')),
        ], static fn (int $value): bool => $value > 0);

        return $limits ? min($limits) : 0;
    }
}

if (!function_exists('blogMediaClientConfig')) {
    /** What the builder needs to know before it starts an upload. */
    function blogMediaClientConfig(): array
    {
        $config = [];
        foreach (blogMediaKinds() as $kind => $info) {
            $config[$kind] = [
                'extensions' => $info['extensions'],
                'max' => blogMediaLimit($kind),
            ];
        }

        return $config;
    }
}
