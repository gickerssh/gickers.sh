<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use App\Shared\Infrastructure\Process\PhpBinary;
use Symfony\Component\Process\Process;

/**
 * Non-blocking remote README/Markdown image cache and placeholder rewriter.
 *
 * Remote `http(s)://` images never block initial TUI rendering: uncached URLs render
 * immediately as clickable OSC 8 placeholders while valid raster images (excluding
 * SVG / oversized responses) are downloaded concurrently in a background process.
 */
final class RemoteImageCache
{
    private const OK_TTL_SECONDS = 86400;
    private const SKIP_TTL_SECONDS = 3600;
    private const MAX_IMAGE_BYTES = 5_242_880;
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const TRANSFER_TIMEOUT_SECONDS = 3;

    private readonly string $dir;

    public function __construct(?string $cacheDir = null)
    {
        $preferred = $cacheDir ?? (\dirname(__DIR__, 4) . '/var/cache/tui_images');
        $this->dir = self::ensureWritableDir($preferred) ?? (sys_get_temp_dir() . '/gickers_tui_images');
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0o775, true);
        }
    }

    public function cacheDir(): string
    {
        return $this->dir;
    }

    /**
     * Extract unique remote HTTP(S) image URLs referenced by Markdown or HTML documents.
     *
     * @return list<string>
     */
    public static function extractRemoteImageUrls(string $content): array
    {
        $lower = strtolower($content);
        if (!str_contains($lower, 'http://') && !str_contains($lower, 'https://')) {
            return [];
        }

        $urls = [];
        if (str_contains($lower, '<img') && preg_match_all('/<img\b[^>]*\bsrc=(["\'])(https?:\/\/[^"\'\s]+)\1/i', $content, $htmlMatches)) {
            foreach ($htmlMatches[2] as $url) {
                $urls[$url] = true;
            }
        }
        if (str_contains($content, '![') && preg_match_all('/!\[[^\]]*\]\((https?:\/\/[^)\s]+)(?:\s+"[^"]*")?\)/i', $content, $mdMatches)) {
            foreach ($mdMatches[1] as $url) {
                $urls[$url] = true;
            }
        }

        return array_keys($urls);
    }

    /**
     * Partition remote URLs into ready local raster paths vs URLs still needing background fetch.
     *
     * @param list<string> $urls
     *
     * @return array{overrides: array<string, string>, missing: list<string>}
     */
    public function inspect(array $urls): array
    {
        $overrides = [];
        $missing = [];
        $now = time();

        foreach ($urls as $url) {
            if (self::isObviouslyNonRasterUrl($url)) {
                continue;
            }

            $meta = $this->readMeta($url);
            if (null === $meta) {
                $missing[] = $url;
                continue;
            }

            $age = $now - $meta['ts'];
            if ('ok' === $meta['status']) {
                $dataPath = $this->dataPath($url);
                if ($age < self::OK_TTL_SECONDS && is_file($dataPath) && filesize($dataPath) > 0) {
                    $overrides[$url] = $dataPath;
                } else {
                    $missing[] = $url;
                }
                continue;
            }

            if ($age >= self::SKIP_TTL_SECONDS) {
                $missing[] = $url;
            }
        }

        return ['overrides' => $overrides, 'missing' => $missing];
    }

    /**
     * Rewrite remote `http(s)://` image URLs for safe offline/placeholder rendering:
     * cached URLs are substituted with their local file path; uncached URLs become
     * clickable links so synchronous Termstrap rendering performs zero network I/O.
     *
     * @param array<string, string> $overrides
     */
    public static function rewriteInputRemoteImages(string $input, bool $isMarkdown, array $overrides): string
    {
        $lower = strtolower($input);
        if (!str_contains($lower, 'http://') && !str_contains($lower, 'https://')) {
            return $input;
        }

        // First handle Markdown badge/link images: [![alt](https://img)](https://target)
        if ($isMarkdown && str_contains($input, '![')) {
            $input = (string) preg_replace_callback(
                '/\[!\[([^\]]*)\]\((https?:\/\/[^)\s]+)(?:\s+"[^"]*")?\)\]/i',
                static function (array $m) use ($overrides): string {
                    $alt = trim($m[1]);
                    $url = $m[2];
                    if (isset($overrides[$url]) && is_file($overrides[$url])) {
                        return '[![' . $alt . '](' . $overrides[$url] . ')]';
                    }

                    return '[' . ($alt !== '' ? '[' . $alt . ']' : '[Image]') . ']';
                },
                $input,
            );

            // Standalone Markdown images: ![alt](https://img)
            $input = (string) preg_replace_callback(
                '/!\[([^\]]*)\]\((https?:\/\/[^)\s]+)(?:\s+"[^"]*")?\)/i',
                static function (array $m) use ($overrides): string {
                    $alt = trim($m[1]);
                    $url = $m[2];
                    if (isset($overrides[$url]) && is_file($overrides[$url])) {
                        return '![' . $alt . '](' . $overrides[$url] . ')';
                    }

                    $label = 'Image: ' . ($alt !== '' ? $alt : 'Image') . ' → ' . $url;

                    return '[' . $label . '](' . $url . ')';
                },
                $input,
            );
        }

        // Next handle HTML <img> tags (both in HTML docs and raw HTML embedded in Markdown)
        if (str_contains(strtolower($input), '<img')) {
            $input = (string) preg_replace_callback(
                '/<img\b([^>]*?)\bsrc=(["\'])(https?:\/\/[^"\'\s]+)\2([^>]*)>/i',
                static function (array $m) use ($overrides, $isMarkdown): string {
                    $attrs = $m[1] . ' ' . $m[4];
                    $url = $m[3];
                    if (isset($overrides[$url]) && is_file($overrides[$url])) {
                        return '<img' . $m[1] . 'src=' . $m[2] . $overrides[$url] . $m[2] . $m[4] . '>';
                    }

                    $alt = 'Image';
                    if (1 === preg_match('/\balt=(["\'])([^"\']*)\1/i', $attrs, $am) && '' !== trim($am[2])) {
                        $alt = trim($am[2]);
                    }

                    if ($isMarkdown) {
                        return '<a href="' . htmlspecialchars($url, \ENT_QUOTES, 'UTF-8') . '">Image: '
                            . htmlspecialchars($alt, \ENT_QUOTES, 'UTF-8') . ' → '
                            . htmlspecialchars($url, \ENT_QUOTES, 'UTF-8') . '</a>';
                    }

                    return '<a href="' . htmlspecialchars($url, \ENT_QUOTES, 'UTF-8') . '">Image: '
                        . htmlspecialchars($alt, \ENT_QUOTES, 'UTF-8') . ' → '
                        . htmlspecialchars($url, \ENT_QUOTES, 'UTF-8') . '</a>';
                },
                $input,
            );
        }

        return $input;
    }

    /**
     * Spawn a background process that downloads missing remote images concurrently.
     *
     * @param list<string> $urls
     */
    public function startPrefetchProcess(array $urls): Process
    {
        $script = \dirname(__DIR__, 4) . '/bin/tui-image-prefetch.php';
        $process = new Process([PhpBinary::find(), $script]);
        $process->setInput(json_encode([
            'cacheDir' => $this->dir,
            'urls' => $urls,
        ], \JSON_THROW_ON_ERROR));
        $process->setTimeout(15);
        $process->start();

        return $process;
    }

    /**
     * Synchronously fetch up to all $urls in this worker process using curl_multi (or bounded fopen)
     * and store valid raster images on disk. Returns the count of newly cached raster images.
     *
     * @param list<string> $urls
     */
    public function prefetchBatch(array $urls): int
    {
        if ([] === $urls) {
            return 0;
        }

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0o775, true)) {
            return 0;
        }

        $downloaded = 0;
        if (\function_exists('curl_multi_init') && \function_exists('curl_init')) {
            return $this->prefetchWithCurlMulti($urls);
        }

        foreach ($urls as $url) {
            if ($this->fetchSingleWithStream($url)) {
                ++$downloaded;
            }
        }

        return $downloaded;
    }

    /**
     * @param list<string> $urls
     */
    private function prefetchWithCurlMulti(array $urls): int
    {
        $mh = curl_multi_init();
        /** @var array<int, array{url: string, ch: \CurlHandle}> $handles */
        $handles = [];

        foreach ($urls as $idx => $url) {
            $ch = curl_init($url);
            if (false === $ch) {
                $this->writeSkipMeta($url);
                continue;
            }
            curl_setopt_array($ch, [
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_FOLLOWLOCATION => true,
                \CURLOPT_MAXREDIRS => 4,
                \CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                \CURLOPT_TIMEOUT => self::TRANSFER_TIMEOUT_SECONDS,
                \CURLOPT_USERAGENT => 'gickers-tui/1.0',
                \CURLOPT_HEADERFUNCTION => static function (\CurlHandle $h, string $headerLine): int {
                    $low = strtolower($headerLine);
                    if (str_starts_with($low, 'content-type:') && (str_contains($low, 'svg') || str_contains($low, 'text/html'))) {
                        return 0; // abort SVG/HTML early before body transfer
                    }
                    if (str_starts_with($low, 'content-length:')) {
                        $len = (int) trim(substr($headerLine, 15));
                        if ($len > self::MAX_IMAGE_BYTES) {
                            return 0;
                        }
                    }

                    return \strlen($headerLine);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = ['url' => $url, 'ch' => $ch];
        }

        do {
            $status = curl_multi_exec($mh, $running);
            if ($running > 0) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0 && \CURLM_OK === $status);

        $downloaded = 0;
        foreach ($handles as ['url' => $url, 'ch' => $ch]) {
            $code = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
            $body = curl_multi_getcontent($ch);
            curl_multi_remove_handle($mh, $ch);

            if ($code >= 200 && $code < 400 && \is_string($body) && $this->storeIfValidRaster($url, $body)) {
                ++$downloaded;
            } else {
                $this->writeSkipMeta($url);
            }
        }

        curl_multi_close($mh);

        return $downloaded;
    }

    private function fetchSingleWithStream(string $url): bool
    {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'follow_location' => 1,
                'max_redirects' => 4,
                'user_agent' => 'gickers-tui/1.0',
            ],
        ]);
        $stream = @fopen($url, 'rb', false, $ctx);
        if (false === $stream) {
            $this->writeSkipMeta($url);

            return false;
        }

        try {
            $meta = stream_get_meta_data($stream);
            $headers = $meta['wrapper_data'] ?? [];
            if (\is_array($headers)) {
                foreach ($headers as $h) {
                    if (!\is_string($h)) {
                        continue;
                    }
                    $low = strtolower($h);
                    if (str_starts_with($low, 'content-type:') && (str_contains($low, 'svg') || str_contains($low, 'text/html'))) {
                        $this->writeSkipMeta($url);

                        return false;
                    }
                }
            }

            $body = @stream_get_contents($stream, self::MAX_IMAGE_BYTES + 1);
            if (\is_string($body) && $this->storeIfValidRaster($url, $body)) {
                return true;
            }
        } finally {
            @fclose($stream);
        }

        $this->writeSkipMeta($url);

        return false;
    }

    private function storeIfValidRaster(string $url, string $body): bool
    {
        $len = \strlen($body);
        if (0 === $len || $len > self::MAX_IMAGE_BYTES) {
            return false;
        }
        $head = strtolower(substr($body, 0, 256));
        if (str_contains($head, '<svg') || str_contains($head, '<html') || str_contains($head, '<!doctype')) {
            return false;
        }
        if (\function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($body);
            if (false === $info || $info[0] < 32 && $info[1] < 32) {
                // Badges / tiny spacer pixels: skip storing so future renders stay clean placeholders
                return false;
            }
            if ($info[1] > 0 && ($info[0] / $info[1]) > 5.0) {
                // Wide banner badges (shields.io style) render far better as OSC 8 links
                return false;
            }
        }

        $dataPath = $this->dataPath($url);
        $tmp = $dataPath . '.' . getmypid() . '.tmp';
        if (false === @file_put_contents($tmp, $body) || !@rename($tmp, $dataPath)) {
            @unlink($tmp);

            return false;
        }

        return $this->writeMeta($url, 'ok');
    }

    private function writeSkipMeta(string $url): void
    {
        $this->writeMeta($url, 'skip');
    }

    private function writeMeta(string $url, string $status): bool
    {
        $path = $this->metaPath($url);
        $tmp = $path . '.' . getmypid() . '.tmp';
        try {
            $json = json_encode(['status' => $status, 'ts' => time()], \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }
        if (false === @file_put_contents($tmp, $json) || !@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * @return array{status: string, ts: int}|null
     */
    private function readMeta(string $url): ?array
    {
        $path = $this->metaPath($url);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (false === $raw) {
            return null;
        }
        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded) || !\is_string($decoded['status'] ?? null) || !\is_int($decoded['ts'] ?? null)) {
            return null;
        }

        return ['status' => $decoded['status'], 'ts' => $decoded['ts']];
    }

    private function metaPath(string $url): string
    {
        return $this->dir . '/' . md5($url) . '.json';
    }

    private function dataPath(string $url): string
    {
        return $this->dir . '/' . md5($url) . '.bin';
    }

    private static function isObviouslyNonRasterUrl(string $url): bool
    {
        $path = strtolower((string) parse_url($url, \PHP_URL_PATH));

        return str_ends_with($path, '.svg');
    }

    private static function ensureWritableDir(string $dir): ?string
    {
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
        if (!is_dir($dir) && @mkdir($dir, 0o775, true) && is_writable($dir)) {
            return $dir;
        }

        return null;
    }
}
