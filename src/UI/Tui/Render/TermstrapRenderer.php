<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use App\Shared\Infrastructure\Process\MinimalProcessEnv;
use App\Shared\Infrastructure\Process\PhpBinary;
use App\UI\Tui\AsyncLoader;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Termstrap\Termstrap;

final class TermstrapRenderer implements MarkdownRenderer
{
    private static ?string $overrideCssCache = null;

    public const THEME_OVERRIDE_CSS = <<<'CSS'
h1 { margin-top: 0 !important; margin-bottom: 1 !important; padding: 0 !important; }
h2 { margin-top: 1 !important; margin-bottom: 1 !important; padding: 0 !important; }
h3 { margin-top: 1 !important; margin-bottom: 0 !important; padding: 0 !important; }
h4, h5, h6 { margin-top: 0 !important; margin-bottom: 0 !important; padding: 0 !important; }
blockquote { border-left: 1px solid !important; border-style: solid !important; border-left-color: #7dcfff !important; color: #a9b1d6 !important; padding: 0 2 !important; margin-top: 1 !important; margin-bottom: 1 !important; }
pre { margin-top: 0 !important; margin-bottom: 0 !important; padding: 0.5 2 !important; border-left: 3px solid !important; border-style: background !important; border-left-color: #7aa2f7 !important; background-color: #1a1b26 !important; white-space: pre-wrap !important; }
code { white-space: pre-wrap !important; }
a code { background-color: transparent !important; color: inherit !important; padding: 0 !important; border: none !important; }
hr { border: none !important; border-bottom: 1px solid #3b4261 !important; height: 0 !important; padding: 0 !important; margin-top: 1 !important; margin-bottom: 1 !important; }
CSS;

    private static function loadOverrideCss(): string
    {
        if (null !== self::$overrideCssCache) {
            return self::$overrideCssCache;
        }

        $path = \dirname(__DIR__, 4) . '/assets/tui/termstrap.css';
        $contents = is_file($path) ? @file_get_contents($path) : false;

        return self::$overrideCssCache = (false !== $contents && '' !== trim($contents) ? $contents : self::THEME_OVERRIDE_CSS);
    }

    private Termstrap $termstrap;
    private bool $termstrapAvailable = true;
    private ?PersistentRenderWorker $worker = null;
    private ?DocumentCache $docCache = null;
    private ?RemoteImageCache $imageCache = null;

    public function __construct()
    {
        $this->termstrap = new Termstrap();
        $this->termstrapAvailable = true;
    }

    public function isAvailable(): bool
    {
        return $this->termstrapAvailable;
    }

    /**
     * Renders a full document (Markdown, CSV, TSV, HTML) into ANSI terminal output.
     *
     * @param array<string, mixed> $options Additional options (step, root_path, theme, etc.)
     */
    public function renderDocument(string $filename, string $content, int $width, array $options = []): string
    {
        if ($width <= 0) {
            $width = 80;
        }

        MinimalProcessEnv::applyTerminalImageProtocolHint();

        $ext = $this->normalizeExt($filename);
        $isMarkdown = false;
        $input = $content;

        switch ($ext) {
            case '.csv':
                $input = $this->csvToHtml($content, ',');
                break;
            case '.tsv':
                $input = $this->csvToHtml($content, "\t");
                break;
            case '.html':
            case '.htm':
                $input = HoverBorderHtmlInjector::inject($content);
                break;
            case '.gif':
                $input = '<img src="' . htmlspecialchars($filename, \ENT_QUOTES, 'UTF-8') . '" alt="Animated GIF" />';
                break;
            default:
                $input = HoverBorderHtmlInjector::inject($content);
                $isMarkdown = true;
                break;
        }

        if (!$this->termstrapAvailable) {
            return $this->fallbackRender($input, $width);
        }

        $termstrapOptions = [
            'width' => $width,
            'theme' => $options['theme'] ?? 'tokyonight',
            'link_mode' => $options['link_mode'] ?? 'osc8',
            'image_mode' => $options['image_mode'] ?? 'smart',
            'disable_animated_images' => true,
            'syntax_theme' => $options['syntax_theme'] ?? 'monokai',
            'stylesheets' => [self::loadOverrideCss()],
            'markdown' => $isMarkdown,
            'wrap_code' => true,
            'text_sizing' => $options['text_sizing'] ?? (TerminalCapabilities::detect()->kittyTextSizing ? 'kitty' : 'none'),
        ];

        if (isset($options['step'])) {
            $termstrapOptions['step'] = (int) $options['step'];
        }
        if (isset($options['root_path'])) {
            $termstrapOptions['root_path'] = (string) $options['root_path'];
        }

        // Merge any other passed options
        foreach ($options as $key => $val) {
            if (!isset($termstrapOptions[$key])) {
                $termstrapOptions[$key] = $val;
            }
        }

        if ('placeholder' === ($termstrapOptions['remote_images'] ?? null) && ($isMarkdown || '.html' === $ext || '.htm' === $ext)) {
            /** @var array<string, string> $overrides */
            $overrides = \is_array($termstrapOptions['image_path_overrides'] ?? null)
                ? $termstrapOptions['image_path_overrides']
                : [];
            $input = RemoteImageCache::rewriteInputRemoteImages($input, $isMarkdown, $overrides);
        }

        try {
            [$rendered, $overlays] = $this->termstrap->renderWithOverlays($input, $termstrapOptions);
            if ([] !== $overlays) {
                $rendered = ImageOverlayCompositor::composite($rendered, $overlays, $width, str_contains($input, 'text-center'));
            }

            $enhanced = TerminalEnhancer::enhance($rendered, allowTextSizing: 'none' !== ($termstrapOptions['text_sizing'] ?? null));

            return self::collapseCodeBlockTopMargin($enhanced);
        } catch (\Throwable) {
            return $this->fallbackRender($input, $width);
        }
    }

    /**
     * Remove a single blank whitespace line immediately before a code-block top
     * cap (`▄`) so Markdown `<p>` bottom margin does not double the micro-spacing.
     */
    private static function collapseCodeBlockTopMargin(string $rendered): string
    {
        $lines = explode("\n", $rendered);
        $count = \count($lines);
        if ($count < 2) {
            return $rendered;
        }

        $out = [];
        for ($i = 0; $i < $count; ++$i) {
            if (
                $i + 1 < $count
                && !str_contains($lines[$i], "\x1b_G")
                && '' === trim(AnsiUtils::stripAnsiCodes($lines[$i]))
                && self::isCodeTopCapLine($lines[$i + 1])
            ) {
                continue;
            }
            $out[] = $lines[$i];
        }

        return implode("\n", $out);
    }

    private static function isCodeTopCapLine(string $line): bool
    {
        if (!str_contains($line, '▄')) {
            return false;
        }

        return 1 === preg_match('/^\s*▄{4,}\s*$/u', AnsiUtils::stripAnsiCodes($line));
    }

    public function documentCache(): DocumentCache
    {
        return $this->docCache ??= new DocumentCache();
    }

    public function remoteImageCache(): RemoteImageCache
    {
        return $this->imageCache ??= new RemoteImageCache();
    }

    /**
     * Render asynchronously via the long-lived session worker, falling back to a one-shot
     * process only if the persistent worker cannot be started.
     *
     * @param array<string, mixed>                     $options
     * @param \Closure(bool $ok, string $output): void $onDone
     */
    public function renderDocumentAsync(
        object $owner,
        AsyncLoader $async,
        string $filename,
        string $content,
        int $width,
        array $options,
        \Closure $onDone,
    ): void {
        try {
            $this->worker ??= new PersistentRenderWorker();
            $this->worker->requestDocument($owner, $async, $filename, $content, $width, $options, $onDone);

            return;
        } catch (\Throwable) {
            $this->worker?->shutdown();
            $this->worker = null;
        }

        $process = $this->startRenderDocumentProcess($filename, $content, $width, $options);
        $async->watch($owner, $process, static function (Process $p) use ($onDone): void {
            $onDone($p->isSuccessful(), $p->getOutput());
        });
    }

    /**
     * Highlight asynchronously via the long-lived session worker, falling back to a one-shot process.
     *
     * @param \Closure(bool $ok, ?list<string> $lines): void $onDone
     */
    public function highlightAsync(
        object $owner,
        AsyncLoader $async,
        string $path,
        string $content,
        \Closure $onDone,
    ): void {
        try {
            $this->worker ??= new PersistentRenderWorker();
            $this->worker->requestHighlight($owner, $async, $path, $content, $onDone);

            return;
        } catch (\Throwable) {
            $this->worker?->shutdown();
            $this->worker = null;
        }

        $process = (new CodeHighlighter())->startHighlightProcess($path, $content);
        $async->watch($owner, $process, static function (Process $p) use ($onDone): void {
            if (!$p->isSuccessful()) {
                $onDone(false, null);

                return;
            }
            $raw = trim($p->getOutput());
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true);
            if (\is_array($decoded)) {
                /** @var list<string> $lines */
                $lines = array_values(array_filter($decoded, static fn (mixed $l): bool => \is_string($l)));
                $onDone(true, $lines);

                return;
            }
            $onDone(false, null);
        });
    }

    public function cancelWorkerJobs(object $owner): void
    {
        $this->worker?->cancelOwner($owner);
    }

    public function shutdownWorker(): void
    {
        $this->worker?->shutdown();
        $this->worker = null;
    }

    /**
     * Starts a non-blocking PHP subprocess that runs {@see renderDocument()} so heavy FFI
     * rendering (remote badges/images, large documents) never blocks the TUI event loop.
     *
     * @param array<string, mixed> $options
     */
    public function startRenderDocumentProcess(string $filename, string $content, int $width, array $options = []): Process
    {
        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = 'require $argv[1];'
            . '$payload = json_decode(stream_get_contents(STDIN), true);'
            . 'if (!is_array($payload)) { exit(1); }'
            . '$r = new \App\UI\Tui\Render\TermstrapRenderer();'
            . 'fwrite(STDOUT, $r->renderDocument((string) $payload["filename"], (string) $payload["content"], (int) $payload["width"], (array) ($payload["options"] ?? [])));';

        $payload = json_encode([
            'filename' => $filename,
            'content' => $content,
            'width' => $width,
            'options' => $options,
        ], \JSON_THROW_ON_ERROR);

        $process = new Process([PhpBinary::find(), '-r', $script, $autoload]);
        $process->setInput($payload);
        $process->start();

        return $process;
    }

    /**
     * Starts a non-blocking PHP subprocess that renders a batch of snippets via {@see renderSnippet()}
     * and outputs a JSON object mapping each key to its rendered ANSI string.
     *
     * @param array<string, string> $snippets key => raw snippet text
     */
    public function startRenderSnippetsBatchProcess(string $filename, array $snippets, int $width, string $docDefs = ''): Process
    {
        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $script = 'require $argv[1];'
            . '$payload = json_decode(stream_get_contents(STDIN), true);'
            . 'if (!is_array($payload)) { exit(1); }'
            . '$r = new \App\UI\Tui\Render\TermstrapRenderer();'
            . '$out = [];'
            . 'foreach (($payload["snippets"] ?? []) as $k => $line) {'
            . '    $out[$k] = $r->renderSnippet((string) $payload["filename"], (string) $line, (int) $payload["width"], (string) ($payload["docDefs"] ?? ""));'
            . '}'
            . 'fwrite(STDOUT, json_encode($out, JSON_THROW_ON_ERROR));';

        $payload = json_encode([
            'filename' => $filename,
            'snippets' => $snippets,
            'width' => $width,
            'docDefs' => $docDefs,
        ], \JSON_THROW_ON_ERROR);

        $process = new Process([PhpBinary::find(), '-r', $script, $autoload]);
        $process->setInput($payload);
        $process->start();

        return $process;
    }

    /**
     * Renders a single line / snippet for live preview in the editor, matching
     * Go Soft Serve `pkg/ui/render/renderer.go:RenderSnippet`.
     */
    public function renderSnippet(string $filename, string $snippet, int $width, string $docDefs = ''): string
    {
        $trimmed = trim($snippet);
        if ('' === $trimmed) {
            return '';
        }

        $leftTrimmed = ltrim($snippet, " \t");
        $leadIndent = substr($snippet, 0, strlen($snippet) - strlen($leftTrimmed));
        $content = $leftTrimmed;

        $renderInput = $content;
        if ('' !== $docDefs && str_contains($content, '][')) {
            $renderInput = $content . "\n\n" . $docDefs;
        }

        $ext = $this->normalizeExt($filename);
        $isMarkdown = false;
        $input = $renderInput;

        switch ($ext) {
            case '.csv':
                $input = $this->csvToHtml($renderInput, ',');
                break;
            case '.tsv':
                $input = $this->csvToHtml($renderInput, "\t");
                break;
            case '.html':
            case '.htm':
                $input = $renderInput;
                break;
            default:
                $input = $renderInput;
                $isMarkdown = true;
                break;
        }

        if ($width <= 0) {
            $width = 80;
        }

        MinimalProcessEnv::applyTerminalImageProtocolHint();

        if (!$this->termstrapAvailable) {
            return $leadIndent . $this->fallbackRender($input, $width);
        }

        $termstrapOptions = [
            'width' => $width,
            'theme' => 'tokyonight',
            'link_mode' => 'osc8',
            'image_mode' => 'smart',
            'disable_animated_images' => true,
            'stylesheets' => [self::loadOverrideCss()],
            'markdown' => $isMarkdown,
            'wrap_code' => true,
            'text_sizing' => $options['text_sizing'] ?? (TerminalCapabilities::detect()->kittyTextSizing ? 'kitty' : 'none'),
        ];

        try {
            $out = $this->termstrap->render($input, $termstrapOptions);
            $lines = explode("\n", $out);
            $target = '';
            foreach ($lines as $line) {
                $stripped = preg_replace('/\e\[[0-9;]*m/', '', $line) ?? $line;
                if ('' !== trim($stripped)) {
                    $target = rtrim($line, ' ');
                    break;
                }
            }
            if ('' === $target) {
                if (str_starts_with($trimmed, '>')) {
                    $target = "\e[38;5;240m│\e[0m ";
                } else {
                    $target = $content;
                }
            }

            return $leadIndent . $target;
        } catch (\Throwable) {
            return $leadIndent . $this->fallbackRender($input, $width);
        }
    }

    /**
     * Converts CSV/TSV content into an HTML table with Bootstrap styling.
     */
    public function csvToHtml(string $csvContent, string $delimiter = ','): string
    {
        if ('' === trim($csvContent)) {
            return '';
        }

        $lines = explode("\n", $csvContent);
        $rows = [];
        foreach ($lines as $line) {
            if ('' === $line && count($rows) > 0) {
                continue;
            }
            $record = str_getcsv($line, $delimiter, '"', '\\');
            $rows[] = $record;
        }

        if (empty($rows)) {
            return '';
        }

        $html = '<table class="table table-striped table-hover table-sm">';
        $html .= '<thead><tr>';
        foreach ($rows[0] as $col) {
            $html .= '<th>' . htmlspecialchars((string) $col, \ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $html .= '</tr></thead>';

        if (count($rows) > 1) {
            $html .= '<tbody>';
            for ($i = 1; $i < count($rows); ++$i) {
                $html .= '<tr>';
                foreach ($rows[$i] as $col) {
                    $html .= '<td>' . htmlspecialchars((string) $col, \ENT_QUOTES, 'UTF-8') . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody>';
        }
        $html .= '</table>';

        return $html;
    }

    public function normalizeExt(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
        if ('' === $ext) {
            $lower = strtolower($filename);

            return match ($lower) {
                'csv', 'tsv', 'html', 'htm', 'md', 'markdown', 'gif' => '.' . $lower,
                default => '',
            };
        }

        return '.' . $ext;
    }

    private function fallbackRender(string $content, int $width): string
    {
        $wrapped = wordwrap($content, max(1, $width), "\n", true);

        return $wrapped;
    }
}
