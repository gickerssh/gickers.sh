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

    public function testInterpolatesHostAndSshPrefix(): void
    {
        $input = <<<'MD'
# Guide
Connect with:
```bash
ssh gickers.sh repo list
ssh alice@gickers.sh signup
```
Clone:
```bash
git clone ssh://gickers.sh/my-repo.git
```
Config:
```text
Host gickers.sh
    HostName gickers.sh
```
DNS:
```text
api.example.com.   IN   CNAME   gickers.sh.
```
Welcome to **gickers.sh**!
MD;

        $output = $this->interpolator->interpolate($input, 'codes.sh', 'ssh codes.sh');

        self::assertStringContainsString('ssh codes.sh repo list', $output);
        self::assertStringContainsString('ssh alice@codes.sh signup | bash', $output);
        self::assertStringContainsString('git clone ssh://codes.sh/my-repo.git', $output);
        self::assertStringContainsString('Host codes.sh', $output);
        self::assertStringContainsString('HostName codes.sh', $output);
        self::assertStringContainsString('api.example.com.   IN   CNAME   codes.sh.', $output);
        self::assertStringContainsString('Welcome to **codes.sh**!', $output);
        self::assertStringNotContainsString('gickers.sh', $output);
    }

    public function testInterpolatesNonStandardPort(): void
    {
        $input = <<<'MD'
```bash
ssh gickers.sh repo list
ssh alice@gickers.sh signup
git clone ssh://git@gickers.sh/my-repo.git
```
MD;

        $output = $this->interpolator->interpolate($input, 'codes.sh', 'ssh -p 2222 codes.sh', 2222);

        self::assertStringContainsString('ssh -p 2222 codes.sh repo list', $output);
        self::assertStringContainsString('ssh -p 2222 alice@codes.sh signup | bash', $output);
        self::assertStringContainsString('git clone ssh://git@codes.sh:2222/my-repo.git', $output);
    }

    public function testEnsuresSignupCommandsHavePipedBash(): void
    {
        $input = <<<'MD'
```bash
ssh gickers.sh signup alice
ssh -p 2223 localhost signup alice
ssh alice@gickers.sh signup
ssh gickers.sh signup alice -k "ssh-ed25519 AAAAC..."
```
Settings should not be piped:
```bash
ssh gickers.sh settings allow-signup
ssh gickers.sh settings allow-signup true
```
Already piped commands should remain untouched:
```bash
ssh gickers.sh signup | bash
ssh gickers.sh signup | iex
ssh gickers.sh signup alice | bash
ssh gickers.sh signup alice | iex
```
Claim hint in text:
Account @alice does not exist. Claim this username with: ssh alice@gickers.sh signup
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
git clone https://ss_98a72bf108420f8d...@gickers.sh/alice/my-app.git
git clone "https://token:${TOKEN}@gickers.sh/alice/my-app.git"
curl -fsSL https://gickers.sh/alice/my-app/raw/main/config/routes.yaml
# Username for 'https://gickers.sh': token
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
        self::assertStringNotContainsString('gickers.sh', $output);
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
            'gickers.sh',
            'ssh gickers.sh',
            null,
            'charlie'
        );

        self::assertStringContainsString('Hello charlie!', $output);
        self::assertStringContainsString('git clone ssh://charlie@gickers.sh/my-repo.git', $output);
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
            'gickers.sh',
            'ssh gickers.sh',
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
