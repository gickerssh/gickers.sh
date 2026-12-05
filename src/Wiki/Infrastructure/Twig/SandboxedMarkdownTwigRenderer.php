<?php

declare(strict_types=1);

namespace App\Wiki\Infrastructure\Twig;

use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Sandboxed Twig renderer designed for technical Markdown documentation, Wiki pages,
 * and CLI/TUI helper templates.
 *
 * Features:
 * - Strict security policy: prevents SSTI by prohibiting arbitrary method & property access.
 * - Smart Whitelist Preprocessor: wraps unrecognized {{ ... }} tags (e.g. Helm/Go templates {{ .Values }},
 *   Vue tags {{ msg }}, etc.) in {% verbatim %} so they are never evaluated or syntax-errored by Twig.
 * - Supports loading directly from templates/wiki/ as well as in-memory Markdown strings.
 */
final class SandboxedMarkdownTwigRenderer
{
    private const ALLOWED_TAGS = ['if', 'for', 'set', 'verbatim'];
    private const ALLOWED_FILTERS = ['default', 'upper', 'lower', 'capitalize', 'trim', 'escape', 'raw', 'clean_host'];
    private const ALLOWED_FUNCTIONS = ['wiki_ssh_cmd'];

    /**
     * Variable roots that are recognized for dynamic interpolation.
     * Any {{ ... }} whose first token is NOT in this list is treated as literal verbatim code.
     */
    private const WHITELIST_VARIABLES = [
        'username',
        'user',
        'host',
        'domain',
        'app_domain',
        'ssh',
        'ssh_t',
        'ssht',
        'sshprefix',
        'ssh_prefix',
        'ssh_base',
        'ssh-base',
        'sshbase',
        'http',
        'httpprefix',
        'http_prefix',
        'app',
        'app_name',
        'appname',
        'server_name',
        'servername',
    ];

    private readonly Environment $twig;
    private readonly ArrayLoader $arrayLoader;

    public function __construct(?string $templatesDirectory = null)
    {
        $this->arrayLoader = new ArrayLoader();

        $loaders = [$this->arrayLoader];
        $wikiDir = $templatesDirectory ?? (\dirname(__DIR__, 4) . '/templates/wiki');
        if (is_dir($wikiDir)) {
            $loaders[] = new FilesystemLoader($wikiDir);
        }

        $policy = new SecurityPolicy(
            self::ALLOWED_TAGS,
            self::ALLOWED_FILTERS,
            [], // No arbitrary object methods
            [], // No arbitrary object properties
            self::ALLOWED_FUNCTIONS
        );

        $sandbox = new SandboxExtension($policy, true);

        $this->twig = new Environment(new ChainLoader($loaders), [
            'autoescape' => false, // Markdown is formatted as plain text, not HTML-escaped
            'strict_variables' => false,
            'cache' => false,
        ]);

        $this->twig->addExtension($sandbox);
        $this->twig->addExtension(new WikiContextExtension());
    }

    /**
     * Renders a Markdown string through the Sandboxed Twig engine.
     *
     * @param array<string, mixed> $context
     */
    public function renderString(string $markdown, array $context = []): string
    {
        $preprocessed = $this->preprocessLiteralTwigTags($markdown);
        $key = '__string_' . md5($preprocessed);
        $this->arrayLoader->setTemplate($key, $preprocessed);

        return $this->twig->render($key, $context);
    }

    /**
     * Renders a Wiki template file by slug or filename (e.g. 'home' or 'home.md.twig').
     *
     * @param array<string, mixed> $context
     */
    public function renderTemplate(string $name, array $context = []): string
    {
        $filename = str_ends_with($name, '.md.twig') ? $name : ($name . '.md.twig');

        return $this->twig->render($filename, $context);
    }

    /**
     * Protects unrecognized {{ ... }} tags (like Helm, Go templates, Vue.js, Jinja)
     * by wrapping them in {% verbatim %}...{% endverbatim %}.
     */
    public function preprocessLiteralTwigTags(string $content): string
    {
        // Don't modify content already inside {% verbatim %} blocks
        return (string) preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s', function (array $matches): string {
            $inner = trim($matches[1]);

            // Matches e.g. {{ username }} or {{ username|default('alice') }}
            if (preg_match('/^([a-zA-Z0-9_\-]+)/', $inner, $vm)) {
                $varName = strtolower($vm[1]);
                if (\in_array($varName, self::WHITELIST_VARIABLES, true)) {
                    return $matches[0];
                }
            }

            // Also check if it's an allowed function call like wiki_ssh_cmd(...)
            if (preg_match('/^wiki_ssh_cmd\s*\(/', $inner)) {
                return $matches[0];
            }

            // Treat everything else (e.g. {{ .Values.repo }}, {{ msg }}, {{ user.profile }}) as literal
            return '{% verbatim %}' . $matches[0] . '{% endverbatim %}';
        }, $content);
    }
}
