<?php

declare(strict_types=1);

namespace App\Tests\Unit\Wiki;

use App\Wiki\Application\WikiContentInterpolator;
use PHPUnit\Framework\TestCase;

final class WikiContentInterpolatorTest extends TestCase
{
    private WikiContentInterpolator $interpolator;

    protected function setUp(): void
    {
        $this->interpolator = new WikiContentInterpolator();
    }

    public function testInterpolatesHostAndSshPrefixWhilePreservingAppName(): void
    {
        $input = <<<'MD'
# Guide
Connect with:
```bash
{{ ssh }} repo list
{{ ssh }} signup {{ username|default('alice') }}
```
Clone:
```bash
git clone ssh://{{ host }}/my-repo.git
```
Config:
```text
Host {{ host }}
    HostName {{ host }}
```
DNS:
```text
api.example.com.   IN   CNAME   {{ host }}.
```
Welcome to **gickers.sh** on server {{ server_name }} (running application {{ app }})!
MD;

        $output = $this->interpolator->interpolate(
            $input,
            'vps-dyn.duckdns.org',
            'ssh -p 2223 vps-dyn.duckdns.org',
            2223,
            null,
            'My Forge'
        );

        self::assertStringContainsString('ssh -p 2223 vps-dyn.duckdns.org repo list', $output);
        self::assertStringContainsString('ssh -p 2223 vps-dyn.duckdns.org signup alice | bash', $output);
        self::assertStringContainsString('git clone ssh://vps-dyn.duckdns.org/my-repo.git', $output);
        self::assertStringContainsString('Host vps-dyn.duckdns.org', $output);
        self::assertStringContainsString('HostName vps-dyn.duckdns.org', $output);
        self::assertStringContainsString('api.example.com.   IN   CNAME   vps-dyn.duckdns.org.', $output);

        // Crucial test: Software name gickers.sh in prose is PRESERVED!
        self::assertStringContainsString('Welcome to **gickers.sh** on server My Forge (running application gickers.sh)!', $output);
    }

    public function testInterpolatesNonStandardPortWithVariables(): void
    {
        $input = <<<'MD'
```bash
{{ ssh }} repo list
{{ ssh }} signup {{ username|default('alice') }}
git clone ssh://git@{{ host }}:2222/my-repo.git
```
MD;

        $output = $this->interpolator->interpolate($input, 'codes.sh', 'ssh -p 2222 codes.sh', 2222);

        self::assertStringContainsString('ssh -p 2222 codes.sh repo list', $output);
        self::assertStringContainsString('ssh -p 2222 codes.sh signup alice | bash', $output);
        self::assertStringContainsString('git clone ssh://git@codes.sh:2222/my-repo.git', $output);
    }

    public function testEnsuresSignupCommandsHavePipedBash(): void
    {
        $input = <<<'MD'
```bash
ssh codes.sh signup alice
ssh -p 2223 localhost signup alice
ssh alice@codes.sh signup
ssh codes.sh signup alice -k "ssh-ed25519 AAAAC..."
```
Settings should not be piped:
```bash
ssh codes.sh settings allow-signup
ssh codes.sh settings allow-signup true
```
Already piped commands should remain untouched:
```bash
ssh codes.sh signup | bash
ssh codes.sh signup | iex
ssh codes.sh signup alice | bash
ssh codes.sh signup alice | iex
```
Claim hint in text:
Account @alice does not exist. Claim this username with: ssh alice@codes.sh signup
MD;

        $output = $this->interpolator->interpolate($input, 'codes.sh', 'ssh codes.sh');

        self::assertStringContainsString('ssh codes.sh signup alice | bash', $output);
        self::assertStringContainsString('ssh -p 2223 localhost signup alice | bash', $output);
        self::assertStringContainsString('ssh alice@codes.sh signup | bash', $output);
        self::assertStringContainsString('ssh codes.sh signup alice -k "ssh-ed25519 AAAAC..." | bash', $output);
        self::assertStringContainsString('ssh codes.sh settings allow-signup', $output);
        self::assertStringNotContainsString('allow-signup | bash', $output);
        self::assertStringContainsString('ssh codes.sh signup | bash', $output);
        self::assertStringContainsString('ssh codes.sh signup | iex', $output);
        self::assertStringContainsString('Claim this username with: ssh alice@codes.sh signup | bash', $output);
        self::assertStringNotContainsString('| bash | bash', $output);
    }

    public function testInterpolatesHttpAuthUrlsAndPlaceholders(): void
    {
        $input = <<<'MD'
```bash
git clone https://ss_98a72bf108420f8d...@{{ host }}/alice/my-app.git
git clone "https://token:${TOKEN}@{{ host }}/alice/my-app.git"
curl -fsSL {{ http }}/alice/my-app/raw/main/config/routes.yaml
# Username for '{{ http }}': token
```
Placeholders:
Run `{ssh} info` on `{host}` at `{http}`.
MD;

        $output = $this->interpolator->interpolate(
            $input,
            'vps-dynamic.duckdns.org',
            'ssh -p 2223 vps-dynamic.duckdns.org',
            2223
        );

        self::assertStringContainsString('git clone https://ss_98a72bf108420f8d...@vps-dynamic.duckdns.org/alice/my-app.git', $output);
        self::assertStringContainsString('git clone "https://token:${TOKEN}@vps-dynamic.duckdns.org/alice/my-app.git"', $output);
        self::assertStringContainsString('curl -fsSL https://vps-dynamic.duckdns.org/alice/my-app/raw/main/config/routes.yaml', $output);
        self::assertStringContainsString("# Username for 'https://vps-dynamic.duckdns.org': token", $output);
        self::assertStringContainsString('Run `ssh -p 2223 vps-dynamic.duckdns.org info` on `vps-dynamic.duckdns.org` at `https://vps-dynamic.duckdns.org`.', $output);
    }

    public function testInterpolatesTwigUsernameWithAuthenticatedUser(): void
    {
        $input = <<<'MD'
Hello {{ username }}!
Clone your repo: `git clone ssh://{{ username }}@{{ host }}/my-repo.git`
Fallback example: {{ username|default('alice') }} and {{ username | default("bob") }}
MD;

        $output = $this->interpolator->interpolate(
            $input,
            'codes.sh',
            'ssh codes.sh',
            null,
            'charlie'
        );

        self::assertStringContainsString('Hello charlie!', $output);
        self::assertStringContainsString('git clone ssh://charlie@codes.sh/my-repo.git', $output);
        self::assertStringContainsString('Fallback example: charlie and charlie', $output);
    }

    public function testInterpolatesTwigUsernameWithAnonymousUser(): void
    {
        $input = <<<'MD'
Default username: {{ username }}
With fallback: {{ username|default('alice') }}
With double quotes: {{ username | default("bob") }}
With empty default: [{{ username|default('') }}]
MD;

        $output = $this->interpolator->interpolate(
            $input,
            'codes.sh',
            'ssh codes.sh',
            null,
            null
        );

        self::assertStringContainsString('Default username: username', $output);
        self::assertStringContainsString('With fallback: alice', $output);
        self::assertStringContainsString('With double quotes: bob', $output);
        self::assertStringContainsString('With empty default: []', $output);
    }

    public function testInterpolatesTwigHostSshHttpAndSignup(): void
    {
        $input = <<<'MD'
Connect to {{ host }} via {{ ssh }} or browse {{ http }}.
Signup command:
```bash
ssh {{ host }} signup {{ username|default('alice') }}
```
Piped signup with session user:
```bash
{{ ssh }} signup {{ username|default('alice') }}
```
MD;

        $outputAnon = $this->interpolator->interpolate(
            $input,
            'vps-test.io',
            'ssh -p 2222 vps-test.io',
            2222,
            null
        );

        self::assertStringContainsString('Connect to vps-test.io via ssh -p 2222 vps-test.io or browse https://vps-test.io.', $outputAnon);
        self::assertStringContainsString('ssh vps-test.io signup alice | bash', $outputAnon);
        self::assertStringContainsString('ssh -p 2222 vps-test.io signup alice | bash', $outputAnon);

        $outputAuth = $this->interpolator->interpolate(
            $input,
            'vps-test.io',
            'ssh -p 2222 vps-test.io',
            2222,
            'david'
        );

        self::assertStringContainsString('ssh vps-test.io signup david | bash', $outputAuth);
        self::assertStringContainsString('ssh -p 2222 vps-test.io signup david | bash', $outputAuth);
    }
}
