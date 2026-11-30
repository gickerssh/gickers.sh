<?php

declare(strict_types=1);

namespace Tests\Unit\Deploy;

use App\Deploy\Domain\DeployRefType;
use App\Deploy\Domain\Model\DeployDomain;
use App\Deploy\Domain\Model\DeployEnvironment;
use App\Deploy\Infrastructure\Caddy\CaddyReverseProxyRouter;
use App\Identity\Domain\Model\User;
use App\Repo\Domain\Model\Repo;
use App\Repo\Domain\RepoName;
use App\Shared\Infrastructure\Config\ServerSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CaddyReverseProxyRouterTest extends TestCase
{
    private string $tempDir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir().'/caddy_test_'.bin2hex(random_bytes(6));
        $this->fs->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    public function testSyncDomainsGeneratesOnDemandTlsWhenNoTlsDirective(): void
    {
        $settings = new ServerSettings(
            name: 'Gickers.sh',
            dataPath: $this->tempDir,
            sshListenAddr: '0.0.0.0:22',
            sshPublicUrl: 'ssh://gits.run',
            httpListenAddr: '0.0.0.0:80',
            httpPublicUrl: 'https://gits.run',
            lfsEnabled: true,
            anonAccess: 'read-only',
            allowKeyless: true,
            initialAdminKeys: '',
        );

        $client = $this->createMock(HttpClientInterface::class);
        $router = new CaddyReverseProxyRouter(
            settings: $settings,
            httpClient: $client,
            projectDir: $this->tempDir,
            caddyAdminAddr: null,
            caddyTls: null,
            deployGatewayHost: 'deploy-dockerd',
            filesystem: $this->fs,
        );

        $user = new User('alice', false, new \DateTimeImmutable());
        $repo = new Repo(RepoName::fromInput('user/my-app'), $user, 'proj', 'desc', false, false, false, null, new \DateTimeImmutable());
        $env = new DeployEnvironment($repo, 'main', DeployRefType::Branch, new \DateTimeImmutable());
        $domain = new DeployDomain($env, 'sub.gits.run', 'web', 8080, new \DateTimeImmutable());
        $customDomain = new DeployDomain($env, 'mycustomdomain.com', 'web', 8080, new \DateTimeImmutable());
        $idProp = new \ReflectionProperty(DeployDomain::class, 'id');
        $idProp->setValue($domain, 1);
        $idProp->setValue($customDomain, 2);

        $router->syncDomains([$domain, $customDomain], reload: false);

        $targetFile = $this->tempDir.'/caddy/sites/deployed_domains.caddy';
        self::assertFileExists($targetFile);
        $content = file_get_contents($targetFile);

        self::assertStringContainsString('sub.gits.run {', $content);
        self::assertStringContainsString('mycustomdomain.com {', $content);
        self::assertStringContainsString('on_demand', $content);
        self::assertStringNotContainsString('http://sub.gits.run', $content);
    }

    public function testSyncDomainsUsesCustomTlsForSubdomainsWhenTlsDirectiveProvided(): void
    {
        $settings = new ServerSettings(
            name: 'Gickers.sh',
            dataPath: $this->tempDir,
            sshListenAddr: '0.0.0.0:22',
            sshPublicUrl: 'ssh://gits.run',
            httpListenAddr: '0.0.0.0:80',
            httpPublicUrl: 'https://gits.run',
            lfsEnabled: true,
            anonAccess: 'read-only',
            allowKeyless: true,
            initialAdminKeys: '',
        );

        $client = $this->createMock(HttpClientInterface::class);
        $router = new CaddyReverseProxyRouter(
            settings: $settings,
            httpClient: $client,
            projectDir: $this->tempDir,
            caddyAdminAddr: null,
            caddyTls: 'tls /app/gits.run.pem /app/gits.run-key.pem',
            deployGatewayHost: 'deploy-dockerd',
            filesystem: $this->fs,
        );

        $user = new User('alice', false, new \DateTimeImmutable());
        $repo = new Repo(RepoName::fromInput('user/my-app'), $user, 'proj', 'desc', false, false, false, null, new \DateTimeImmutable());
        $env = new DeployEnvironment($repo, 'main', DeployRefType::Branch, new \DateTimeImmutable());
        $subdomain = new DeployDomain($env, 'preview.gits.run', 'web', 8080, new \DateTimeImmutable());
        $customDomain = new DeployDomain($env, 'external-client.com', 'web', 8080, new \DateTimeImmutable());
        $idProp = new \ReflectionProperty(DeployDomain::class, 'id');
        $idProp->setValue($subdomain, 3);
        $idProp->setValue($customDomain, 4);

        $router->syncDomains([$subdomain, $customDomain], reload: false);

        $targetFile = $this->tempDir.'/caddy/sites/deployed_domains.caddy';
        self::assertFileExists($targetFile);
        $content = file_get_contents($targetFile);

        self::assertStringContainsString('https://preview.gits.run {', $content);
        self::assertStringContainsString('tls /app/gits.run.pem /app/gits.run-key.pem', $content);
        self::assertStringContainsString('external-client.com {', $content);
        self::assertStringContainsString('on_demand', $content);
    }
}
