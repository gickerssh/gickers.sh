<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class InstallCommandTest extends KernelTestCase
{
    private Application $application;

    protected function setUp(): void
    {
        self::bootKernel();
        self::assertNotNull(self::$kernel);
        $this->application = new Application(self::$kernel);
    }

    public function testInstallBashOutputsScript(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--bash' => true, '--domain' => 'vps.mygit.org', '--ssh-port' => 2223]);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('#!/usr/bin/env bash', $out);
        self::assertStringContainsString('vps.mygit.org', $out);
        self::assertStringContainsString('SSH_PORT="2223"', $out);
        self::assertStringContainsString('gum_choose', $out);
        self::assertStringContainsString('gum_input', $out);
    }

    public function testInstallPowerShellOutputsScript(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--ps1' => true, '--domain' => 'win.mygit.org']);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('win.mygit.org', $out);
        self::assertStringContainsString('Gum-Choose', $out);
        self::assertStringContainsString('Gum-Input', $out);
    }

    public function testDeployAliasResolvesToInstall(): void
    {
        $command = $this->application->find('deploy');
        $tester = new CommandTester($command);

        $tester->execute(['--bash' => true]);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('gickers.sh — One-Shot Production Installer', $out);
    }

    public function testInstallBashWithSystemOnlyOutputsFlag(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--bash' => true, '--system-only' => true]);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('SYSTEM_ONLY="1"', $out);
        self::assertStringContainsString('run_system_only', $out);
    }

    public function testInstallBashIsolatesStdinAndWrapsMain(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--bash' => true]);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('run_logged_step', $out);
        self::assertStringContainsString('gum_stream_spin', $out);
        self::assertStringContainsString("main() {\n", $out);
        self::assertStringContainsString("\nmain \"\$@\"", $out);
    }

    public function testInstallPowerShellHasNoMidFileBomAndUsesNoBomEnvWriter(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--ps1' => true]);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        $withoutLeadingBom = str_starts_with($out, "\xEF\xBB\xBF") ? substr($out, 3) : $out;
        self::assertStringNotContainsString("\xEF\xBB\xBF", $withoutLeadingBom);
        self::assertStringContainsString('Run-LoggedStep', $out);
        self::assertStringContainsString('Write-Utf8NoBomFile', $out);
        self::assertStringContainsString('if (-not $nonInteractive) {', $out);
        self::assertStringContainsString('ACME_EMAIL', $out);
        self::assertStringContainsString('ZeroSSL', $out);
        self::assertStringContainsString('Vérification de l\'émission SSL', $out);
        self::assertStringContainsString('Attente de disponibilité de PostgreSQL', $out);
    }

    public function testInstallBashSupportsAcmeEmailAndZeroSsl(): void
    {
        $command = $this->application->find('install');
        $tester = new CommandTester($command);

        $tester->execute(['--bash' => true, '--acme-email' => 'admin@gits.run', '--domain' => 'gits.run']);

        self::assertSame(0, $tester->getStatusCode());
        $out = $tester->getDisplay();

        self::assertStringContainsString('ACME_EMAIL="admin@gits.run"', $out);
        self::assertStringContainsString('--acme-email', $out);
        self::assertStringContainsString('ZeroSSL', $out);
    }
}
