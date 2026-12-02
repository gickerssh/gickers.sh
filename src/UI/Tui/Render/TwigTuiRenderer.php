<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use App\Shared\Infrastructure\Process\MinimalProcessEnv;
use Termstrap\Image\ImageOverlay;
use Termstrap\Termstrap;
use Twig\Environment;

/**
 * Service orchestrating Twig templates rendering into ANSI strings via Termstrap.
 */
final class TwigTuiRenderer
{
    /** @var array<string, list<string>> */
    private array $renderCache = [];
    private const CACHE_LIMIT = 300;

    public function __construct(
        private readonly Environment $twig,
        private readonly ?TermstrapRenderer $termstrapRenderer = null,
    ) {
    }

    public function termstrapRenderer(): ?TermstrapRenderer
    {
        return $this->termstrapRenderer;
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $options
     */
    public function render(string $template, array $context = [], int $width = 80, array $options = []): string
    {
        return implode("\n", $this->renderLines($template, $context, $width, $options));
    }

    /**
     * Renders a Twig template (HTML + CSS via Termstrap, or direct ANSI lines).
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public function renderLines(string $template, array $context = [], int $width = 80, array $options = []): array
    {
        $context['width'] = $width;
        $context['terminal_width'] = $width;

        $caps = TerminalCapabilities::detect();
        $protocolHint = MinimalProcessEnv::applyTerminalImageProtocolHint();
        $capsKey = \sprintf(
            '%s:%d%d%d%d',
            $protocolHint,
            (int) $caps->kittyGraphics,
            (int) $caps->styledUnderlines,
            (int) $caps->kittyTextSizing,
            (int) $caps->synchronizedOutput,
        );
        $cacheKey = $this->buildCacheKey($template, $width, $capsKey, $context, $options);
        if (null !== $cacheKey && isset($this->renderCache[$cacheKey])) {
            return $this->renderCache[$cacheKey];
        }

        $raw = $this->twig->render($template, $context);

        if (str_contains($raw, '<') && str_contains($raw, '>')) {
            $ansi = $this->renderHtml($raw, $width, $options);
            $rawLines = preg_split('/\r\n|\r|\n/', rtrim($ansi, "\r\n")) ?: [];
        } else {
            $decoded = html_entity_decode($raw, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
            $rawLines = preg_split('/\r\n|\r|\n/', $decoded) ?: [];
        }

        $lines = [];
        foreach ($rawLines as $line) {
            if ('' === trim($line) && !str_contains($raw, '<')) {
                continue;
            }
            $lines[] = \App\UI\Tui\Format\Ansi::fit($line, $width);
        }

        if (null !== $cacheKey) {
            if (\count($this->renderCache) >= self::CACHE_LIMIT) {
                $this->renderCache = \array_slice($this->renderCache, intdiv(self::CACHE_LIMIT, 2), null, true);
            }
            $this->renderCache[$cacheKey] = $lines;
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $options
     */
    private function buildCacheKey(string $template, int $width, string $protocolHint, array $context, array $options): ?string
    {
        try {
            return $template . '|' . $width . '|' . $protocolHint . '|' . md5(serialize([$context, $options]));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Render raw HTML snippet directly via Termstrap with the shared TUI theme.
     *
     * @param array<string, mixed> $options
     */
    public function renderHtml(string $html, int $width = 80, array $options = []): string
    {
        MinimalProcessEnv::applyTerminalImageProtocolHint();
        $projectDir = \dirname(__DIR__, 4);
        $html = $this->resolveLocalAssetImages($html, $projectDir);

        $stylesheets = [
            (string) file_get_contents($projectDir . '/assets/tui/theme.css'),
        ];
        $termstrapCssPath = $projectDir . '/assets/tui/termstrap.css';
        if (is_file($termstrapCssPath)) {
            $stylesheets[] = (string) file_get_contents($termstrapCssPath);
        }

        $mergedOptions = array_merge([
            'width' => $width,
            'theme' => 'none',
            'link_mode' => 'osc8',
            'image_mode' => 'smart',
            'root_path' => $projectDir . '/assets',
            'wrap_code' => true,
            'text_sizing' => TerminalCapabilities::detect()->kittyTextSizing ? 'kitty' : 'none',
            'stylesheets' => $stylesheets,
        ], $options);

        [$rendered, $overlays] = (new Termstrap())->renderWithOverlays($html, $mergedOptions);
        if ([] !== $overlays) {
            $rendered = $this->compositeImageOverlays($rendered, $overlays, $width, str_contains($html, 'text-center'));
        }

        return TerminalEnhancer::enhance($rendered, allowTextSizing: 'none' !== ($mergedOptions['text_sizing'] ?? null));
    }

    /**
     * Composites Termstrap graphic image overlays (Kitty APC / iTerm2 OSC / Sixel)
     * inline into the rendered output, reserving enough vertical rows so text below
     * never overlaps the image.
     *
     * @param list<ImageOverlay> $overlays
     */
    private function compositeImageOverlays(string $rendered, array $overlays, int $width, bool $centerFallback): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $rendered) ?: [''];
        $rowShift = 0;

        foreach ($overlays as $overlay) {
            $escape = $overlay->escape;
            $cols = min(max(1, $width), max(1, $overlay->width));
            $rows = max(1, $overlay->height);

            // Kitty Graphics Protocol: inject explicit cell grid dimensions (c=cols,r=rows)
            // and C=1 (do not move cursor) so ScreenWriter differential rendering stays
            // in sync and terminals (CMUX, Ghostty, Kitty, WezTerm) scale the image cleanly.
            if (str_starts_with($escape, "\x1b_G") && 1 === preg_match('/s=(\d+),v=(\d+)/', $escape, $dims)) {
                $pxW = max(1, (int) $dims[1]);
                $pxH = max(1, (int) $dims[2]);
                $rows = max(1, (int) ceil($cols * ($pxH / $pxW) / 2.0));
                $extraParams = '';
                if (!str_contains($escape, ',c=')) {
                    $extraParams .= ',c=' . $cols . ',r=' . $rows;
                }
                if (!str_contains($escape, ',C=')) {
                    $extraParams .= ',C=1';
                }
                if ('' !== $extraParams) {
                    $escape = (string) preg_replace(
                        '/(\x1b_G[^\x1b;]*s=\d+,v=\d+)/',
                        '$1' . $extraParams,
                        $escape,
                        1
                    );
                }
            }

            $padCol = $overlay->col > 1
                ? $overlay->col
                : ($centerFallback ? max(0, intdiv($width - $cols, 2)) : 0);

            $targetRow = max(0, $overlay->row + $rowShift);
            while (\count($lines) <= $targetRow) {
                $lines[] = '';
            }

            $lines[$targetRow] = str_repeat(' ', $padCol) . $escape;
            $extraRows = max(0, $rows - max(1, $overlay->height));
            if ($extraRows > 0) {
                array_splice($lines, $targetRow + 1, 0, array_fill(0, $extraRows, ''));
                $rowShift += $extraRows;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Resolves web-style local asset URLs (e.g. from Twig `asset('logo.png')` -> `/logo.png`)
     * to filesystem paths in `public/` or `assets/` so Termstrap can load them.
     */
    private function resolveLocalAssetImages(string $html, string $projectDir): string
    {
        if (!str_contains(strtolower($html), '<img')) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/<img\b[^>]*>/i',
            static function (array $tagMatch) use ($projectDir): string {
                $tag = $tagMatch[0];
                if (1 !== preg_match('/\bsrc=(["\'])([^"\']+)\1/i', $tag, $srcMatch)) {
                    return $tag;
                }

                $src = $srcMatch[2];
                if (
                    1 === preg_match('#^(?:https?:|data:|file:)#i', $src)
                    || is_file($src)
                ) {
                    return $tag;
                }

                $pathOnly = preg_replace('/[?#].*$/', '', $src) ?? $src;
                $relative = ltrim($pathOnly, '/');
                if ('' === $relative || str_contains($relative, '..')) {
                    return $tag;
                }

                $maxPxW = 384;
                if (1 === preg_match('/\bwidth=["\']?(\d+)/i', $tag, $wMatch)) {
                    $maxPxW = max(64, ((int) $wMatch[1]) * 8);
                }

                foreach ([$projectDir . '/public/' . $relative, $projectDir . '/assets/' . $relative] as $candidate) {
                    if (is_file($candidate)) {
                        $prepared = self::prepareLocalImageForTermstrap($candidate, $maxPxW);

                        return str_replace($srcMatch[0], 'src=' . $srcMatch[1] . $prepared . $srcMatch[1], $tag);
                    }
                }

                return $tag;
            },
            $html
        );
    }

    /**
     * Pre-scales oversized local PNGs to <= $maxPxW wide using imagecopyresampled()
     * (preserving alpha) so Termstrap's KittyRenderer never triggers GD's IMG_BICUBIC
     * failure on PHP 8.5 and renders ~10x faster.
     */
    private static function prepareLocalImageForTermstrap(string $path, int $maxPxW = 384): string
    {
        if (!\function_exists('imagecreatefrompng') || !\function_exists('imagecopyresampled')) {
            return $path;
        }
        if ('png' !== strtolower(pathinfo($path, \PATHINFO_EXTENSION))) {
            return $path;
        }

        $info = @getimagesize($path);
        if (false === $info || $info[0] <= $maxPxW || $info[1] <= 0) {
            return $path;
        }

        $mtime = @filemtime($path) ?: 0;
        $cachePath = sys_get_temp_dir() . '/gickers_tui_img_' . md5($path . '|' . $mtime) . '_' . $maxPxW . '.png';
        if (is_file($cachePath)) {
            return $cachePath;
        }

        $src = @imagecreatefrompng($path);
        if (false === $src) {
            return $path;
        }

        $targetW = max(1, $maxPxW);
        $targetH = max(1, (int) round($info[1] * ($targetW / $info[0])));
        $dst = imagecreatetruecolor($targetW, $targetH);
        if (false === $dst) {
            return $path;
        }

        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        if (false !== $transparent) {
            imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $transparent);
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $info[0], $info[1]);

        if (@imagepng($dst, $cachePath)) {
            return $cachePath;
        }

        return $path;
    }
}
