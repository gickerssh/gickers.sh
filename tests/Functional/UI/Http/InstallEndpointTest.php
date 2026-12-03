<?php

declare(strict_types=1);

namespace App\Tests\Functional\UI\Http;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class InstallEndpointTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testGetInstallReturnsBashScriptByDefault(): void
    {
        $response = $this->get('/install', ['HTTP_USER_AGENT' => 'curl/8.7.1']);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $body = (string) $response->getContent();
        $this->assertStringStartsWith('#!/usr/bin/env bash', $body);
        $this->assertStringNotContainsString('__GUM_LIB__', $body);
        $this->assertStringNotContainsString('__HEADER_CARD__', $body);
        $this->assertStringNotContainsString('__DOMAIN__', $body);
    }

    public function testGetInstallDetectsPowerShellUserAgent(): void
    {
        $response = $this->get('/install', [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT; Windows NT 10.0; en-US) WindowsPowerShell/5.1.19041.1',
        ]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $body = (string) $response->getContent();
        $this->assertStringContainsString('$ErrorActionPreference = "Stop"', $body);
        $this->assertStringNotContainsString('__GUM_LIB__', $body);
        $this->assertStringNotContainsString('__HEADER_CARD__', $body);
    }

    public function testExplicitPowerShellEndpointsAndQueryParamsOverrideUserAgent(): void
    {
        foreach (['/install.ps1', '/install?ps1=1', '/install?format=ps1', '/install?os=windows'] as $uri) {
            $response = $this->get($uri, ['HTTP_USER_AGENT' => 'curl/8.7.1']);
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "Failed for {$uri}");
            $this->assertStringContainsString('$ErrorActionPreference = "Stop"', (string) $response->getContent(), "Failed for {$uri}");
        }
    }

    public function testExplicitBashEndpointsAndQueryParamsOverridePowerShellUserAgent(): void
    {
        foreach (['/install.sh', '/install?bash=1', '/install?format=bash'] as $uri) {
            $response = $this->get($uri, ['HTTP_USER_AGENT' => 'PowerShell/7.4.0']);
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), "Failed for {$uri}");
            $this->assertStringStartsWith('#!/usr/bin/env bash', (string) $response->getContent(), "Failed for {$uri}");
        }
    }

    public function testQueryParametersCustomizeGeneratedScript(): void
    {
        $response = $this->get('/install?domain=forge.example.com&yes=1&mode=native', [
            'HTTP_USER_AGENT' => 'curl/8.7.1',
        ]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $body = (string) $response->getContent();
        $this->assertStringContainsString('forge.example.com', $body);
        $this->assertStringContainsString('native', $body);
    }

    /**
     * @param array<string, string> $server
     */
    private function get(string $uri, array $server = []): Response
    {
        $request = Request::create($uri, 'GET', server: $server);

        return self::$kernel->handle($request);
    }
}
