<?php

declare(strict_types=1);

use App\Shared\Infrastructure\Process\MinimalProcessEnv;
use App\UI\Tui\Render\CodeHighlighter;
use App\UI\Tui\Render\TermstrapRenderer;

require \dirname(__DIR__) . '/vendor/autoload.php';

MinimalProcessEnv::applyTerminalImageProtocolHint();

$renderer = new TermstrapRenderer();
$highlighter = new CodeHighlighter();

while (($line = fgets(\STDIN)) !== false) {
    $line = trim($line);
    if ('' === $line) {
        continue;
    }

    /** @var mixed $req */
    $req = json_decode($line, true);
    if (!\is_array($req)) {
        continue;
    }

    $id = \is_int($req['id'] ?? null) ? $req['id'] : 0;
    $op = \is_string($req['op'] ?? null) ? $req['op'] : '';

    try {
        if ('doc' === $op) {
            /** @var array<string, mixed> $options */
            $options = \is_array($req['options'] ?? null) ? $req['options'] : [];
            $out = $renderer->renderDocument(
                \is_string($req['filename'] ?? null) ? $req['filename'] : '',
                \is_string($req['content'] ?? null) ? $req['content'] : '',
                \is_int($req['width'] ?? null) ? $req['width'] : 80,
                $options,
            );
            $response = ['id' => $id, 'ok' => true, 'output' => $out];
        } elseif ('highlight' === $op) {
            $lines = $highlighter->highlightLines(
                \is_string($req['path'] ?? null) ? $req['path'] : '',
                \is_string($req['content'] ?? null) ? $req['content'] : '',
            );
            $response = ['id' => $id, 'ok' => true, 'lines' => $lines];
        } else {
            $response = ['id' => $id, 'ok' => false, 'error' => 'unknown_op'];
        }
    } catch (\Throwable $e) {
        $response = ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
    }

    fwrite(\STDOUT, json_encode($response, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    fflush(\STDOUT);
}
