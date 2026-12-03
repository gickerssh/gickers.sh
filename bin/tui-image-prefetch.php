<?php

declare(strict_types=1);

use App\UI\Tui\Render\RemoteImageCache;

require \dirname(__DIR__) . '/vendor/autoload.php';

$raw = stream_get_contents(\STDIN);
/** @var mixed $payload */
$payload = false !== $raw ? json_decode($raw, true) : null;
if (!\is_array($payload)) {
    fwrite(\STDOUT, '0');
    exit(0);
}

$cacheDir = \is_string($payload['cacheDir'] ?? null) ? $payload['cacheDir'] : null;
$rawUrls = \is_array($payload['urls'] ?? null) ? $payload['urls'] : [];
/** @var list<string> $urls */
$urls = array_values(array_filter($rawUrls, static fn (mixed $u): bool => \is_string($u) && '' !== $u));

$cache = new RemoteImageCache($cacheDir);
$downloaded = $cache->prefetchBatch($urls);

fwrite(\STDOUT, (string) $downloaded);
