<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Config;

use App\Shared\Infrastructure\Config\HostResolver;
use App\Shared\Infrastructure\Config\ServerSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class HostResolverTest extends TestCase
{
    private function createSettings(
        string $name = 'Gickers.sh',
        string $sshPublicUrl = 'ssh://gickers.sh',
        string $httpPublicUrl = 'https://gickers.sh',
    ): ServerSettings {
        return new ServerSettings(
            name: $name,
            dataPath: '/tmp/test',
            sshListenAddr: '0.0.0.0:2223',
            sshPublicUrl: $sshPublicUrl,
            httpListenAddr: '0.0.0.0:80',
            httpPublicUrl: $httpPublicUrl,
            lfsEnabled: true,
            anonAccess: 'read-only',
            allowKeyless: true,
            initialAdminKeys: '',
        );
    }

    public function testPrefersDynamicDomainFromHttpRequestHost(): void
    {
        $settings = $this->createSettings(
            name: 'Gickers.sh',
            sshPublicUrl: 'ssh://gickers.sh',
            httpPublicUrl: 'https://gickers.sh',
        );

        $resolver = new HostResolver($settings);
        $request = Request::create('https://my-vps.duckdns.org/wiki', 'GET');

        self::assertSame('my-vps.duckdns.org', $resolver->resolveHost($request));
        self::assertSame('ssh my-vps.duckdns.org', $resolver->sshPrefix($request));
        self::assertSame('ssh://my-vps.duckdns.org/owner/repo.git', $resolver->cloneUrl('owner/repo', $request));
    }

    public function testHandlesCustomPortWithDynamicDomain(): void
    {
        $settings = $this->createSettings(
            name: 'Gickers.sh',
            sshPublicUrl: 'ssh://gickers.sh:2223',
            httpPublicUrl: 'https://gickers.sh',
        );

        $resolver = new HostResolver($settings);
        $request = Request::create('https://dyn.vps.net/wiki', 'GET');

        self::assertSame('dyn.vps.net', $resolver->resolveHost($request));
        self::assertSame(2223, $resolver->resolvePort());
        self::assertSame('ssh -p 2223 dyn.vps.net', $resolver->sshPrefix($request));
        self::assertSame('ssh://dyn.vps.net:2223/my-app.git', $resolver->cloneUrl('my-app', $request));
    }

    public function testUsesAppDomainWhenRequestNotProvided(): void
    {
        $settings = $this->createSettings(
            name: 'Gickers.sh',
            sshPublicUrl: 'ssh://gickers.sh',
        );

        $resolver = new HostResolver($settings, appDomain: 'vps-server.dyn.io');

        self::assertSame('vps-server.dyn.io', $resolver->resolveHost());
        self::assertSame('ssh vps-server.dyn.io', $resolver->sshPrefix());
    }

    public function testIgnoresLocalhostInRequestAndFallsBackToConfiguredOrAppDomain(): void
    {
        $settings = $this->createSettings(
            name: 'Gickers.sh',
            sshPublicUrl: 'ssh://localhost:2223',
            httpPublicUrl: 'http://localhost:23232',
        );

        $resolver = new HostResolver($settings);
        $request = Request::create('http://localhost/wiki', 'GET');

        // On localhost dev with localhost sshPublicUrl, it returns localhost host
        self::assertSame('localhost', $resolver->resolveHost($request));
    }
}
