<?php

declare(strict_types=1);

namespace App\Tests\Unit\Wiki;

use App\Wiki\Infrastructure\Twig\SandboxedMarkdownTwigRenderer;
use App\Wiki\Infrastructure\Twig\WikiContextExtension;
use PHPUnit\Framework\TestCase;

final class SandboxedMarkdownTwigRendererTest extends TestCase
{
    private SandboxedMarkdownTwigRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new SandboxedMarkdownTwigRenderer();
    }

    public function testRendersWhitelistedVariables(): void
    {
        $input = 'Hello {{ username }} on {{ host }} via {{ ssh }} and {{ http }}!';
        $context = [
            'username' => 'alice',
            'host' => 'codes.sh',
            'ssh' => 'ssh codes.sh',
            'http' => 'https://codes.sh',
        ];

        $output = $this->renderer->renderString($input, $context);
        self::assertSame('Hello alice on codes.sh via ssh codes.sh and https://codes.sh!', $output);
    }

    public function testTreatsUnrecognizedTwigTagsAsLiteralVerbatim(): void
    {
        $input = <<<'MD'
# Guide
Here is a Helm template:
```yaml
image: {{ .Values.image.repository }}:{{ .Values.image.tag }}
tag: {{ non_whitelisted_variable }}
```
Vue snippet:
```html
<span>{{ message }}</span>
```
And dynamic codes.sh variable:
```bash
ssh {{ host }}
```
MD;

        $output = $this->renderer->renderString($input, ['host' => 'codes.sh']);

        self::assertStringContainsString('image: {{ .Values.image.repository }}:{{ .Values.image.tag }}', $output);
        self::assertStringContainsString('tag: {{ non_whitelisted_variable }}', $output);
        self::assertStringContainsString('<span>{{ message }}</span>', $output);
        self::assertStringContainsString('ssh codes.sh', $output);
    }

    public function testRendersTemplateFromDirectory(): void
    {
        $output = $this->renderer->renderTemplate('home', [
            'host' => 'codes.sh',
            'ssh' => 'ssh codes.sh',
            'http' => 'https://codes.sh',
            'username' => 'alice',
            'app' => 'gickers.sh',
            'server_name' => 'codes.sh',
        ]);

        self::assertStringContainsString('Server Documentation & Knowledge Base', $output);
        self::assertStringContainsString('ssh codes.sh wiki show deploy-guide', $output);
    }
}
