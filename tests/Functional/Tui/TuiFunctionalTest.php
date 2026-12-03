<?php

declare(strict_types=1);

namespace App\Tests\Functional\Tui;

use App\Deploy\Domain\DeployRefType;
use App\Deploy\Domain\DeployStatus;
use App\Deploy\Domain\DeployStore;
use App\Deploy\Domain\Model\DeployDomain;
use App\Deploy\Domain\Model\DeployEnvironment;
use App\Deploy\Domain\Model\DeployEnvVar;
use App\Deploy\Domain\Model\DeployRelease;
use App\Identity\Domain\Model\SshKey;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\UserStore;
use Doctrine\ORM\EntityManagerInterface;
use App\Repo\Application\CreateRepo;
use App\Repo\Domain\RepoDirectory;
use App\Repo\Infrastructure\Git\GitRepositoryReader;
use App\Tests\GitTestHelper;
use App\UI\Console\Command\BrowseCommand;
use App\UI\Console\Command\TuiCommand;
use App\UI\Tui\AsyncLoader;
use App\UI\Tui\Render\TermstrapRenderer;
use App\UI\Tui\TuiAppFactory;
use App\UI\Tui\Widget\DocumentWidget;
use Revolt\EventLoop;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class TuiFunctionalTest extends KernelTestCase
{
    private TuiAppFactory $apps;
    private UserStore $userStore;
    private CreateRepo $createRepo;
    private GitRepositoryReader $gitReader;
    private RepoDirectory $repoDirectory;
    private DeployStore $deployStore;
    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->apps = $container->get(TuiAppFactory::class);
        $this->userStore = $container->get(UserStore::class);
        $this->createRepo = $container->get(CreateRepo::class);
        $this->gitReader = $container->get(GitRepositoryReader::class);
        $this->repoDirectory = $container->get(RepoDirectory::class);
        $this->deployStore = $container->get(DeployStore::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                (new Process(['rm', '-rf', $dir]))->run();
            }
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    private function createTempDir(string $prefix = 'tui_test_'): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . uniqid('', true);
        mkdir($path, 0755, true);
        $this->tempDirs[] = $path;

        return $path;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function createFixtureRepo(): array
    {
        $dir = $this->createTempDir('fixture_repo_');
        $cmd = sprintf(
            'cd %s && git init -b main && git config user.email "tester@example.com" && git config user.name "Tester"',
            escapeshellarg($dir)
        );
        exec($cmd);

        file_put_contents($dir . '/README.md', "# Demo Repository\n\nWelcome to demo.");
        mkdir($dir . '/src', 0755, true);
        file_put_contents(
            $dir . '/src/Calculator.php',
            "<?php\n\nnamespace App;\n\nclass Calculator\n{\n    public function add(int \$a, int \$b): int\n    {\n        return \$a + \$b;\n    }\n}\n"
        );

        exec(sprintf('cd %s && git add . && git commit -m "initial commit"', escapeshellarg($dir)));
        exec(sprintf('cd %s && git tag v1.0.0', escapeshellarg($dir)));

        $headSha = trim((string) shell_exec(sprintf('cd %s && git rev-parse HEAD', escapeshellarg($dir))));

        return [$dir, $headSha];
    }

    /**
     * Drives TUI ticks until all background git processes settle, returning the
     * concatenated terminal output (including the initial spinner frame and final content).
     */
    private function tickUntilSettled(Tui $tui, VirtualTerminal $vt, int $maxTicks = 120): string
    {
        $tui->tick();
        $out = $vt->consumeOutput();
        $emptyStreak = 0;
        for ($i = 0; $i < $maxTicks; ++$i) {
            usleep(10000);
            $tui->tick();
            $chunk = $vt->consumeOutput();
            if ('' !== $chunk) {
                $out .= $chunk;
                $emptyStreak = 0;
                continue;
            }
            if (++$emptyStreak >= 8) {
                break;
            }
        }

        return $out;
    }

    public function testSelectionPageVisibleTextAndTabSwitching(): void
    {
        $user = new User('alice', false, new \DateTimeImmutable());
        $this->userStore->save($user);

        ($this->createRepo)($user, 'alice/feed-project', false, false, 'A public project', 'feed-project');

        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Feed', $output);
        $this->assertStringContainsString('My Repositories', $output);
        $this->assertStringContainsString('About', $output);
        $this->assertStringContainsString('Profile', $output);
        $this->assertStringContainsString('Git Forge', $output);

        // Switch to Feed
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('feed-project', $output);

        // Switch to My Repositories
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('My Repositories', $output);

        // Switch to Profile
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Username', $output);
        $this->assertStringContainsString('alice', $output);

        // Switch to Wiki
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Wiki', $output);

        // Tab back to About
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Git Forge', $output);
        // Quit with q
        $vt->simulateInput('q');
        $tui->tick();
        $this->assertFalse($tui->isRunning());

        $tui->stop();
    }

    public function testFeedRefreshKeyPicksUpNewRepos(): void
    {
        $user = new User('refresher', false, new \DateTimeImmutable());
        $this->userStore->save($user);

        ($this->createRepo)($user, 'refresher/refresh-early', false, false, 'Loaded first', 'refresh-early');

        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Load the Feed tab (caches the repo list).
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('refresh-early', $output);
        $this->assertStringNotContainsString('refresh-late', $output);

        // A repo created after the initial load is not visible yet.
        ($this->createRepo)($user, 'refresher/refresh-late', false, false, 'Created later', 'refresh-late');
        $tui->tick();
        $this->assertStringNotContainsString('refresh-late', $vt->consumeOutput());

        // Pressing 'r' reloads the list and flashes feedback.
        $vt->simulateInput('r');
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('refresh-late', $output);
        $this->assertStringContainsString('Refreshed', $output);

        $vt->simulateInput('q');
        $tui->tick();
        $tui->stop();
    }

    public function testSelectionPageHelpModal(): void
    {
        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, null, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $initialOutput = $this->tickUntilSettled($tui, $vt);
        $this->assertTrue(str_contains($initialOutput, 'Gickers.sh') || str_contains($initialOutput, 'Soft Serve'));
        $this->assertStringContainsString('About', $initialOutput);

        // Open expanded help grid
        $vt->simulateInput('?');
        $tui->tick();

        $refTui = new \ReflectionClass($tui);
        $propWriter = $refTui->getProperty('screenWriter');
        $writer = $propWriter->getValue($tui);
        $refWriter = new \ReflectionClass($writer);
        $propLines = $refWriter->getProperty('previousLines');
        /** @var list<string> $screenLines */
        $screenLines = $propLines->getValue($writer);
        $screenText = implode("\n", $screenLines);

        // Ensure help is displayed at the bottom
        $this->assertStringContainsString('go to end', $screenText);
        $this->assertStringContainsString('toggle help', $screenText);
        // Ensure header and main selection page content remain visible above the helper
        $this->assertTrue(str_contains($screenText, 'Gickers.sh') || str_contains($screenText, 'Soft Serve'));
        $this->assertStringContainsString('About', $screenText);
        $this->assertTrue(str_contains($screenText, '▀') || str_contains($screenText, 'a=T,f=100') || str_contains($screenText, "\x1b_Ga=p,i="));

        // Verify the help grid lines appear below the page header lines
        $headerLineIndex = null;
        $helpLineIndex = null;
        foreach ($screenLines as $idx => $line) {
            if (null === $headerLineIndex && (str_contains($line, 'Soft Serve') || str_contains($line, 'Gickers.sh'))) {
                $headerLineIndex = $idx;
            }
            if (null === $helpLineIndex && str_contains($line, 'toggle help')) {
                $helpLineIndex = $idx;
            }
        }
        $this->assertNotNull($headerLineIndex);
        $this->assertNotNull($helpLineIndex);
        $this->assertGreaterThan($headerLineIndex, $helpLineIndex);

        // Toggle help off with '?'
        $vt->simulateInput('?');
        $tui->tick();
        $screenLinesClosed = $propLines->getValue($writer);
        $screenTextClosed = implode("\n", $screenLinesClosed);
        $this->assertStringNotContainsString('go to end', $screenTextClosed);

        $tui->stop();
    }

    public function testDocumentWidgetRendersAndScrolls(): void
    {
        $vt = new VirtualTerminal(80, 2);
        $tui = new Tui(terminal: $vt);
        $async = new AsyncLoader($tui);
        $tui->onTick(static fn(): bool => $async->poll());
        $widget = new DocumentWidget(new TermstrapRenderer(), $async);
        $tui->add($widget);
        $tui->setFocus($widget->scrollWidget());
        $this->assertTrue($widget->isVerticallyExpanded());

        $widget->setDocument('TEST.md', "# Heading\n\nParagraph with **bold** text.\nLine 3\nLine 4\nLine 5\nLine 6");
        $tui->start();
        $this->tickUntilSettled($tui, $vt);
        $scroll = $widget->scrollWidget();
        $this->assertGreaterThanOrEqual(3, \count($scroll->lines()));
        $this->assertSame(0, $scroll->scroll());

        $scroll->setScroll(1);
        $this->assertSame(1, $scroll->scroll());
        $tui->handleInput('k');
        $this->assertSame(0, $scroll->scroll());
        $tui->stop();
    }

    public function testBrowseCommand(): void
    {
        [$dir] = $this->createFixtureRepo();
        $vt = new VirtualTerminal(80, 24);

        $cmd = new BrowseCommand($this->apps, $this->gitReader, null, $vt);
        $tester = new CommandTester($cmd);

        EventLoop::defer(static function () use ($vt): void {
            $vt->simulateInput('q');
        });

        $status = $tester->execute(['path' => $dir]);
        $this->assertSame(0, $status);
    }

    public function testTuiCommand(): void
    {
        $vt = new VirtualTerminal(80, 24);

        $cmd = new TuiCommand($this->apps, null, $vt);
        $tester = new CommandTester($cmd);

        EventLoop::defer(static function () use ($vt): void {
            $vt->simulateInput('q');
        });

        $status = $tester->execute([]);
        $this->assertSame(0, $status);
    }

    public function testSpinnerLoaderAnimatesDuringAsyncLoading(): void
    {
        [$dir] = $this->createFixtureRepo();
        $git = $this->gitReader->openRepository($dir);
        $user = new User('spinner-user', false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, false);
        $app->start($app->views()->repoForGit($git));
        $tui = $app->tui();

        $tui->start();
        // First tick renders immediately with spinner frame 0 (⠋) while git ls-tree runs in background
        $tui->tick();
        $firstFrame = $vt->consumeOutput();
        $this->assertStringContainsString('⠋', $firstFrame);
        $this->assertStringContainsString('Loading README...', $firstFrame);

        // Wait 85ms so the real-time 80ms PeriodicStepper advances to the next frame (⠙)
        usleep(85000);
        $settledOutput = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Demo Repository', $settledOutput);
        $tui->stop();
    }

    public function testFilesTabFuzzySearchFiltersAndOpensNestedFile(): void
    {
        [$dir] = $this->createFixtureRepo();
        mkdir($dir . '/src/Deep/Nested', 0755, true);
        file_put_contents(
            $dir . '/src/Deep/Nested/TargetService.php',
            "<?php\n\nnamespace App\\Deep\\Nested;\n\nfinal class TargetService {}\n"
        );
        exec(sprintf('cd %s && git add . && git commit -m "add nested target"', escapeshellarg($dir)));

        $git = $this->gitReader->openRepository($dir);
        $user = new User('fuzzy-user', false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, false);
        $app->start($app->views()->repoForGit($git));
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Switch to Files tab (shortcut 2)
        $vt->simulateInput('2');
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('README.md', $output);

        // Open fuzzy search with '/'
        $vt->simulateInput('/');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('[SEARCH]', $plain);
        $this->assertStringContainsString('src/Deep/Nested/TargetService.php', $plain);
        $this->assertStringContainsString('src/Calculator.php', $plain);

        // Type fuzzy query "trgsrv" to match src/Deep/Nested/TargetService.php
        $vt->simulateInput('trgsrv');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('/trgsrv', $plain);
        $this->assertStringContainsString('src/Deep/Nested/TargetService.php', $plain);
        $this->assertStringNotContainsString('README.md', $plain);
        $this->assertStringContainsString('# 1/1', $plain);

        // Press Enter to open the matched file directly
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainCode = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('final class TargetService', $plainCode);

        // Press Esc to exit file viewer back to directory view
        $vt->simulateInput("\e");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainAfterEsc = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('README.md', $plainAfterEsc);

        $tui->stop();
    }

    public function testCommitsBranchesAndTagsFuzzySearch(): void
    {
        $user = new User('alice-dev', true, new \DateTimeImmutable());
        $this->userStore->save($user);

        $repo = ($this->createRepo)($user, 'fuzzy-all-tabs-' . uniqid(), false, false, 'Fuzzy tabs repo');
        $repoPath = $this->repoDirectory->pathFor($repo->name());
        $gitRepo = $this->gitReader->openRepository($repoPath);

        GitTestHelper::writeFile(
            $gitRepo,
            'main',
            'README.md',
            "# Main\n",
            "Initial commit\n\nBootstrap documentation body",
            'Alice Author',
            'alice@gickers.sh',
        );
        GitTestHelper::writeFile(
            $gitRepo,
            'main',
            'src/Security.php',
            "<?php\n// security\n",
            "Harden OAuth2 token validation\n\nFixes CVE-2026-9999 in token verifier",
            'Bob Security',
            'bob@security.org',
        );

        (new Process(['git', 'branch', 'feature/oauth-refresh', 'main'], $repoPath))->mustRun();
        GitTestHelper::writeFile(
            $gitRepo,
            'feature/oauth-refresh',
            'src/Refresh.php',
            "<?php\n// refresh\n",
            'Implement refresh rotation',
            'Bob Security',
            'bob@security.org',
        );
        (new Process(['git', 'tag', 'v1.0.0-alpha', 'main~1'], $repoPath))->mustRun();
        (new Process(['git', 'tag', 'v2.4.0-release', 'main'], $repoPath))->mustRun();

        $vt = new VirtualTerminal(100, 28);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->repoByName($repo->nameString()));
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // 1. Commits tab (shortcut 3): search by commit body + author ("bob cve9999")
        $vt->simulateInput('3');
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Initial commit', $output);
        $this->assertStringContainsString('Harden OAuth2 token validation', $output);

        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('bob cve9999');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('/bob cve9999', $plain);
        $this->assertStringContainsString('Harden OAuth2 token validation', $plain);
        $this->assertStringNotContainsString('Initial commit', $plain);
        $this->assertStringContainsString('p. 1/1', $plain);

        // Enter opens commit diff
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainDiff = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('src/Security.php', $plainDiff);

        // Close diff
        $vt->simulateInput("\e");
        $this->tickUntilSettled($tui, $vt);

        // 2. Branches tab (shortcut 4): fuzzy filter branch and switch to it with Enter
        $vt->simulateInput('4');
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('feature/oauth-refresh', $output);

        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('ftrfrsh');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('feature/oauth-refresh', $plain);
        $this->assertStringContainsString('p. 1/1', $plain);

        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('Switched to feature/oauth-refresh', $plain);

        // 3. Tags tab (shortcut 5): fuzzy filter tags
        $vt->simulateInput('5');
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('v1.0.0-alpha', $output);
        $this->assertStringContainsString('v2.4.0-release', $output);

        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('24rel');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('v2.4.0-release', $plain);
        $this->assertStringNotContainsString('v1.0.0-alpha', $plain);
        $this->assertStringContainsString('p. 1/1', $plain);

        // Close tag search with Esc
        $vt->simulateInput("\e");
        $this->tickUntilSettled($tui, $vt);

        $tui->stop();
    }

    public function testSelectionPageFeedAndMyRepositoriesFuzzySearch(): void
    {
        $alice = new User('alice-owner-' . uniqid(), false, new \DateTimeImmutable());
        $this->userStore->save($alice);
        $bob = new User('bob-owner-' . uniqid(), false, new \DateTimeImmutable());
        $this->userStore->save($bob);

        ($this->createRepo)($alice, $alice->username() . '/alpha-engine', false, false, 'High performance physics engine', 'Alpha Engine');
        ($this->createRepo)($alice, $alice->username() . '/zeta-dashboard', false, false, 'Admin analytics UI', 'Zeta Dashboard');
        ($this->createRepo)($bob, $bob->username() . '/omega-payments', false, false, 'Stripe billing gateway', 'Omega Payments');

        $vt = new VirtualTerminal(90, 24);
        $app = $this->apps->create($vt, $alice, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Switch to Feed tab (Tab 1)
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('alpha-engine', $output);
        $this->assertStringContainsString('omega-payments', $output);

        // Open fuzzy search on Feed with '/' and filter by description + name ("stripe omg")
        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('stripe omg');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('omega-payments', $plain);
        $this->assertStringNotContainsString('alpha-engine', $plain);

        // Switch to My Repositories tab (Tab 2) — automatically resets fuzzy search
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('alpha-engine', $plain);
        $this->assertStringContainsString('zeta-dashboard', $plain);
        $this->assertStringNotContainsString('omega-payments', $plain);

        // Open fuzzy search on My Repositories with '/' and filter for "zeta analytics"
        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('zeta analytics');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('zeta-dashboard', $plain);
        $this->assertStringNotContainsString('alpha-engine', $plain);

        // Press Enter to navigate directly to the matched repository page
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainRepo = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('zeta-dashboard', $plainRepo);
        $this->assertStringContainsString('Readme', $plainRepo);
        $this->assertStringContainsString('Files', $plainRepo);

        $tui->stop();
    }

    public function testSelectionPageShowsFlashMessageWhenOpeningOrphanRepositoryWithoutDiskDirectory(): void
    {
        $user = new User('orphan-tester-' . uniqid(), true, new \DateTimeImmutable());
        $this->userStore->save($user);

        $repo = ($this->createRepo)($user, 'orphan-repo-' . uniqid(), false, false, 'An orphan test repo', 'Orphan Repo');
        $repoDiskPath = $this->repoDirectory->pathFor($repo->name());
        $this->assertTrue(is_dir($repoDiskPath));
        // Simulate the orphan state by deleting the git repository directory on disk
        (new Process(['rm', '-rf', $repoDiskPath]))->mustRun();
        $this->assertFalse(is_dir($repoDiskPath));

        $vt = new VirtualTerminal(90, 24);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Switch to Feed tab (Tab 1) where all public repos are visible
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString($repo->nameString(), $output);

        // Press Enter on the orphan repo
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('directory does not exist on disk', $plain);
        $this->assertStringContainsString($repo->nameString(), $plain);

        // Pressing down/up clears the flash
        $vt->simulateInput('j');
        $this->tickUntilSettled($tui, $vt);

        // Pressing 'l' also triggers selection and shows the flash message again
        $vt->simulateInput('l');
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('directory does not exist on disk', $plain);
        $tui->stop();
    }

    public function testSelectionPageMouseClickSwitchesTabAndOpensRepo(): void
    {
        [$dir] = $this->createFixtureRepo();
        $user = new User('mia', false, new \DateTimeImmutable());
        $this->userStore->save($user);
        $repo = ($this->createRepo)($user, 'mia/clickable', false, false, 'Clickable repo', 'clickable');
        // Point the repo at the fixture working tree so it opens on disk.
        $target = $this->repoDirectory->pathFor($repo->name());
        (new Process(['rm', '-rf', $target]))->run();
        (new Process(['cp', '-R', $dir . '/.git', $target]))->run();

        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();
        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Click the "Feed" tab label (row y=4; "• About" is 7 cells, a 3-cell gap,
        // then "Feed" begins at inner col 10 → terminal x=13).
        $vt->simulateInput("\e[<0;13;4M");
        $output = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('clickable', $output);

        // The first feed row is already selected, so a single click on it (body
        // starts at y=6) opens the repo.
        $vt->simulateInput("\e[<0;6;6M");
        $output = $this->tickUntilSettled($tui, $vt);
        // RepoPage chrome (tab bar + status) is now visible — proves the click opened the repo.
        $this->assertStringContainsString('Commits', $output);
        $this->assertStringContainsString('? Help', $output);

        $tui->stop();
    }

    public function testDeploymentsTabListAndDetailedDisplayView(): void
    {
        $user = new User('deploy-tui-' . uniqid(), true, new \DateTimeImmutable());
        $this->userStore->save($user);

        $repo = ($this->createRepo)($user, 'deploy-tui-app-' . uniqid(), false, false, 'Deployable TUI repo');
        $repoPath = $this->repoDirectory->pathFor($repo->name());
        $gitRepo = $this->gitReader->openRepository($repoPath);

        GitTestHelper::writeFile($gitRepo, 'main', 'Dockerfile', "FROM alpine\n", 'Initial deploy commit');

        $now = new \DateTimeImmutable();
        $envMain = new DeployEnvironment($repo, 'main', DeployRefType::Branch, $now);
        $envMain->markDeployed('04a54bef59c494670dac37af76384308cf2552b3', $now);
        $this->deployStore->saveEnvironment($envMain);

        $domain = new DeployDomain($envMain, 'prod.gickers.sh', 'web', 8080, $now);
        $this->deployStore->saveDomain($domain);

        $envVar = new DeployEnvVar($envMain, 'APP_SECRET_KEY', 'super-secret-encrypted-val', $now);
        $this->deployStore->saveEnvVar($envVar);

        $rel1 = new DeployRelease($envMain, '04a54bef59c494670dac37af76384308cf2552b3', $user, $now);
        $rel1->appendLog("==> Building release 1\n[error] healthcheck failed\n");
        $rel1->markFailed('healthcheck failed', $now->modify('+4 seconds'));
        $this->deployStore->saveRelease($rel1);

        $rel2 = new DeployRelease($envMain, '04a54bef59c494670dac37af76384308cf2552b3', $user, $now->modify('+10 seconds'));
        $rel2->appendLog("==> Building release 2\n==> Deployment succeeded.\n");
        $rel2->markSucceeded($now->modify('+22 seconds'));
        $this->deployStore->saveRelease($rel2);

        $envStaging = new DeployEnvironment($repo, 'staging', DeployRefType::Branch, $now);
        $envStaging->setStatus(DeployStatus::Stopped, $now);
        $this->deployStore->saveEnvironment($envStaging);

        $vt = new VirtualTerminal(120, 60);
        $app = $this->apps->create($vt, $user, true);
        $app->start($app->views()->repoByName($repo->nameString()));
        $tui = $app->tui();

        $tui->start();
        $initial = $this->tickUntilSettled($tui, $vt);
        $this->assertStringContainsString('Deployments', $initial);

        // Switch to Deployments tab (shortcut 6)
        $vt->simulateInput('6');
        $output = $this->tickUntilSettled($tui, $vt);
        $plainList = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);

        $this->assertStringContainsString('main (branch)', $plainList);
        $this->assertStringContainsString('[running]', $plainList);
        $this->assertStringContainsString('Uptime:', $plainList);
        $this->assertStringContainsString('04a54be', $plainList);
        $this->assertStringContainsString('prod.gickers.sh -> web:8080', $plainList);
        $this->assertStringContainsString('staging (branch)', $plainList);
        $this->assertStringContainsString('[stopped]', $plainList);
        $this->assertStringContainsString('Uptime: — (stopped)', $plainList);
        $this->assertStringContainsString('# 1/2', $plainList);

        // Fuzzy filter deployments with '/'
        $vt->simulateInput('/');
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput('prod.gickers');
        $output = $this->tickUntilSettled($tui, $vt);
        $plainFiltered = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('main (branch)', $plainFiltered);
        $this->assertStringNotContainsString('staging (branch)', $plainFiltered);
        $this->assertStringContainsString('# 1/1', $plainFiltered);

        // Press Enter on 'main' to open the DeploymentReleasesView (list of releases for 'main', same card style as DeploymentsPane)
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainReleasesList = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);

        $this->assertStringContainsString('#' . $rel2->id() . ' (main · latest)  [succeeded]', $plainReleasesList);
        $this->assertStringContainsString('#' . $rel1->id() . ' (main)  [failed]', $plainReleasesList);
        $this->assertStringContainsString('Commit: 04a54bef59c494670dac37af76384308cf2552b3 · Triggered by: @' . $user->username(), $plainReleasesList);
        $this->assertStringContainsString('Uptime:', $plainReleasesList);
        $this->assertStringContainsString('Output: ==> Deployment succeeded.', $plainReleasesList);
        $this->assertStringContainsString('Output: [error] healthcheck failed', $plainReleasesList);
        $this->assertStringContainsString('04a54be', $plainReleasesList);
        $this->assertStringContainsString('# 1/2', $plainReleasesList);

        // Press Enter on the latest release (#2) to open the full Display view (DeploymentView)
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainDetail = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);

        // Environment metadata, uptime, selected release details, quota, domains, masked env vars, CLI commands & logs
        $this->assertStringContainsString('Deployment Environment · main · Release #' . $rel2->id(), $plainDetail);
        $this->assertStringContainsString('refs/heads/main', $plainDetail);
        $this->assertStringContainsString('running since', $plainDetail);
        $this->assertStringContainsString('04a54be (04a54bef59c494670dac37af76384308cf2552b3)', $plainDetail);
        $this->assertStringContainsString('Selected Release · #' . $rel2->id() . ' (latest)', $plainDetail);
        $this->assertStringContainsString('Resource Quota', $plainDetail);
        $this->assertStringContainsString('512 MB RAM', $plainDetail);
        $this->assertStringContainsString('https://prod.gickers.sh -> web:8080', $plainDetail);
        $this->assertStringContainsString('APP_SECRET_KEY=••••••••', $plainDetail);
        $this->assertStringNotContainsString('super-secret-encrypted-val', $plainDetail);
        $this->assertStringContainsString('repo deploy redeploy ' . $repo->nameString() . ' main', $plainDetail);
        $this->assertStringContainsString('Deployment succeeded.', $plainDetail);

        // Press Esc to return to the Releases list (DeploymentReleasesView)
        $vt->simulateInput("\e");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainBackToReleases = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('#' . $rel2->id() . ' (main · latest)  [succeeded]', $plainBackToReleases);

        // Navigate down with Down Arrow ("\e[B") to select Release #1 in the list, then press Enter to open its Display view
        $vt->simulateInput("\e[B");
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput("\r");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainRel1Detail = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('Deployment Environment · main · Release #' . $rel1->id(), $plainRel1Detail);
        $this->assertStringContainsString('Selected Release · #' . $rel1->id(), $plainRel1Detail);
        $this->assertStringContainsString('healthcheck failed', $plainRel1Detail);

        // Press Esc to return to DeploymentReleasesView, then Esc again to return to DeploymentsPane
        $vt->simulateInput("\e");
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput("\e");
        $output = $this->tickUntilSettled($tui, $vt);
        $plainBack = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $this->assertStringContainsString('staging (branch)', $plainBack);

        $tui->stop();
    }

    public function testWikiShortcutsNavigateToWikiTabAndContextualGuides(): void
    {
        $user = new User('tui-wiki-' . bin2hex(random_bytes(3)), false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $repo = ($this->createRepo)($user, $user->username() . '/wiki-nav-demo');
        GitTestHelper::writeFile($this->gitReader->openRepository($this->repoDirectory->pathFor($repo->name())), 'main', 'README.md', "# Demo\n", 'init');

        // 1. Pressing 'w' on SelectionView jumps straight to the Wiki tab (index 4)
        $vt = new VirtualTerminal(80, 24);
        $app = $this->apps->create($vt, $user, true);
        $selection = $app->views()->selection();
        $app->start($selection);
        $tui = $app->tui();
        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        $vt->simulateInput('w');
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame(4, $selection->activeTab());

        // 2. Opening RepoView on Deployments tab (key '6') and pressing 'w' opens WikiPageView('deploy-guide')
        $repoView = $app->views()->repoByName($repo->nameString());
        $app->navigator()->push($repoView);
        $this->tickUntilSettled($tui, $vt);

        $vt->simulateInput('6');
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame('deploy-guide', $repoView->contextualWikiSlug());

        $vt->simulateInput('w');
        $this->tickUntilSettled($tui, $vt);
        $top = $app->navigator()->top();
        $this->assertInstanceOf(\App\UI\Tui\View\Selection\WikiPageView::class, $top);

        $tui->stop();
    }

    public function testProfileTabRendersHydratedUserWithPublicKeys(): void
    {
        $sshKey = SshKey::parse('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPqZ18s+8t/W3i3k1q629g9Yh7A5s9X55mDqj17e7q81 profile-test@gickers.sh');
        $username = 'tui-profile-' . bin2hex(random_bytes(3));
        $user = new User($username, true, new \DateTimeImmutable());
        $user->addPublicKey($sshKey, new \DateTimeImmutable());
        $this->userStore->save($user);

        // Clear EntityManager and reload so Doctrine hydrates a real PersistentCollection.
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $hydrated = $this->userStore->byUsername($username);
        $this->assertNotNull($hydrated);

        $vt = new VirtualTerminal(100, 24);
        $app = $this->apps->create($vt, $hydrated, true);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Tab: About -> Feed -> My Repositories -> Profile
        $vt->simulateInput("\t");
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput("\t");
        $this->tickUntilSettled($tui, $vt);
        $vt->simulateInput("\t");
        $output = $this->tickUntilSettled($tui, $vt);
        $plain = preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $output) ?? $output;

        $this->assertStringContainsString($username, $plain);
        $this->assertStringContainsString('administrator', $plain);
        $this->assertStringContainsString($sshKey->fingerprint, $plain);
        $this->assertStringContainsString('ssh-ed25519', $plain);

        $tui->stop();
    }

    public function testMouseClickOnSelectionTabsSelectsExactTab(): void
    {
        $username = 'tui-mouse-' . bin2hex(random_bytes(3));
        $user = new User($username, false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(100, 24);
        $app = $this->apps->create($vt, $user, false);
        $selection = $app->views()->selection();
        $app->start($selection);
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        $findLabelCell = static function (string $label) use ($tui): array {
            $refTui = new \ReflectionClass($tui);
            $writer = $refTui->getProperty('screenWriter')->getValue($tui);
            $refWriter = new \ReflectionClass($writer);
            /** @var list<string> $screenLines */
            $screenLines = $refWriter->getProperty('previousLines')->getValue($writer);

            foreach ($screenLines as $rowIdx => $line) {
                $plain = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line);
                $pos = strpos($plain, $label);
                if (false !== $pos) {
                    $col = \App\UI\Tui\Format\Ansi::width(substr($plain, 0, $pos));

                    return ['x' => $col + 1, 'y' => $rowIdx + 1];
                }
            }

            self::fail(sprintf('Label "%s" not found on rendered screen', $label));
        };

        // Click on the middle of "Profile" -> must switch directly to tab 3 (Profile)
        $profileCell = $findLabelCell('Profile');
        $vt->simulateInput(sprintf("\e[<0;%d;%dM", $profileCell['x'] + 3, $profileCell['y']));
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame(3, $selection->activeTab(), 'Clicking on Profile must open the Profile tab');

        // Click on the first character of "Wiki" -> must switch directly to tab 4 (Wiki)
        $wikiCell = $findLabelCell('Wiki');
        $vt->simulateInput(sprintf("\e[<0;%d;%dM", $wikiCell['x'], $wikiCell['y']));
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame(4, $selection->activeTab(), 'Clicking on Wiki must open the Wiki tab');

        // Click on "My Repositories" -> must switch directly to tab 2
        $reposCell = $findLabelCell('My Repositories');
        $vt->simulateInput(sprintf("\e[<0;%d;%dM", $reposCell['x'] + 5, $reposCell['y']));
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame(2, $selection->activeTab(), 'Clicking on My Repositories must open tab 2');

        // Click on "About" -> must switch back to tab 0
        $aboutCell = $findLabelCell('About');
        $vt->simulateInput(sprintf("\e[<0;%d;%dM", $aboutCell['x'], $aboutCell['y']));
        $this->tickUntilSettled($tui, $vt);
        $this->assertSame(0, $selection->activeTab(), 'Clicking on About must open tab 0');

        $tui->stop();
    }

    public function testMouseClickOnWikiLinkInAboutPageOpensWikiPageView(): void
    {
        $username = 'tui-link-' . bin2hex(random_bytes(3));
        $user = new User($username, false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(120, 40);
        $app = $this->apps->create($vt, $user, false);
        $selection = $app->views()->selection();
        $app->start($selection);
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Scroll to the bottom of the About page so the Features cards with wiki links are visible
        $vt->simulateInput('G');
        $this->tickUntilSettled($tui, $vt);

        $refTui = new \ReflectionClass($tui);
        $writer = $refTui->getProperty('screenWriter')->getValue($tui);
        $refWriter = new \ReflectionClass($writer);
        /** @var list<string> $screenLines */
        $screenLines = $refWriter->getProperty('previousLines')->getValue($writer);

        $linkCell = null;
        foreach ($screenLines as $rowIdx => $line) {
            $plain = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line);
            $pos = strpos($plain, 'Deploy Guide');
            if (false !== $pos) {
                $col = \App\UI\Tui\Format\Ansi::width(substr($plain, 0, $pos));
                $linkCell = ['x' => $col + 2, 'y' => $rowIdx + 1];
                break;
            }
        }
        $this->assertNotNull($linkCell, '"Deploy Guide" link must be visible on the About page');

        // Click on "Deploy Guide" (<a href="/wiki/deploy-guide">)
        $vt->simulateInput(sprintf("\e[<0;%d;%dM", $linkCell['x'], $linkCell['y']));
        $this->tickUntilSettled($tui, $vt);

        $this->assertInstanceOf(
            \App\UI\Tui\View\Selection\WikiPageView::class,
            $app->navigator()->top(),
            'Clicking a /wiki/<slug> link in About must navigate to WikiPageView',
        );

        $tui->stop();
    }

    public function testMouseHoverHighlightsLinkAndTabAndTogglesPointerCursor(): void
    {
        $username = 'tui-hover-' . bin2hex(random_bytes(3));
        $user = new User($username, false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(120, 40);
        $app = $this->apps->create($vt, $user, false);
        $selection = $app->views()->selection();
        $app->start($selection);
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        $readScreen = static function () use ($tui): array {
            $refTui = new \ReflectionClass($tui);
            $writer = $refTui->getProperty('screenWriter')->getValue($tui);
            $refWriter = new \ReflectionClass($writer);

            return $refWriter->getProperty('previousLines')->getValue($writer);
        };

        // 1. Hover over "Profile" in the tab bar
        $profileCell = null;
        foreach ($readScreen() as $rowIdx => $line) {
            $plain = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line);
            $pos = strpos($plain, 'Profile');
            if (false !== $pos) {
                $col = \App\UI\Tui\Format\Ansi::width(substr($plain, 0, $pos));
                $profileCell = ['x' => $col + 2, 'y' => $rowIdx + 1, 'rowIdx' => $rowIdx];
                break;
            }
        }
        $this->assertNotNull($profileCell);

        $vt->consumeOutput();
        $vt->simulateInput(sprintf("\e[<35;%d;%dM", $profileCell['x'], $profileCell['y']));
        $tui->tick();
        $hoverTabOutput = $vt->consumeOutput();
        $this->assertStringContainsString("\e]22;pointer\e\\", $hoverTabOutput);
        $this->assertStringContainsString("\e[48;2;59;66;97m", $readScreen()[$profileCell['rowIdx']]);

        // 2. Move off to an empty area -> resets cursor to default and clears tab hover
        $vt->simulateInput("\e[<35;115;2M");
        $tui->tick();
        $leaveOutput = $vt->consumeOutput();
        $this->assertStringContainsString("\e]22;default\e\\", $leaveOutput);
        $this->assertStringNotContainsString("\e[48;2;59;66;97m", $readScreen()[$profileCell['rowIdx']]);

        // 3. Scroll down to Features links and hover over "Deploy Guide"
        $vt->simulateInput('G');
        $this->tickUntilSettled($tui, $vt);

        $linkCell = null;
        foreach ($readScreen() as $rowIdx => $line) {
            $plain = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line);
            $pos = strpos($plain, 'Deploy Guide');
            if (false !== $pos) {
                $col = \App\UI\Tui\Format\Ansi::width(substr($plain, 0, $pos));
                $linkCell = ['x' => $col + 2, 'y' => $rowIdx + 1, 'rowIdx' => $rowIdx];
                break;
            }
        }
        $this->assertNotNull($linkCell);

        $vt->consumeOutput();
        $vt->simulateInput(sprintf("\e[<35;%d;%dM", $linkCell['x'], $linkCell['y']));
        $tui->tick();
        $hoverLinkOutput = $vt->consumeOutput();
        $this->assertStringContainsString("\e]22;pointer\e\\", $hoverLinkOutput);
        $this->assertStringContainsString("\e[48;2;59;66;97m", $readScreen()[$linkCell['rowIdx']]);

        // Advance hover animation until card border finishes sweeping
        for ($step = 0; $step < 8; ++$step) {
            usleep(35000);
            $tui->tick();
        }
        $screenAfterCardAnim = implode("\n", $readScreen());
        $this->assertStringContainsString("\e[38;2;", $screenAfterCardAnim);

        $tui->stop();
    }

    public function testMouseHoverCodeBlockAnimatesTopRightBottomBorders(): void
    {
        $username = 'tui-codehover-' . bin2hex(random_bytes(3));
        $user = new User($username, false, new \DateTimeImmutable());
        $this->userStore->save($user);

        $vt = new VirtualTerminal(120, 45);
        $app = $this->apps->create($vt, $user, false);
        $app->start($app->views()->selection());
        $tui = $app->tui();

        $tui->start();
        $this->tickUntilSettled($tui, $vt);

        // Scroll down half a page so the Quick Start code block is in view
        $vt->simulateInput('d');
        $this->tickUntilSettled($tui, $vt);

        $readScreen = static function () use ($tui): array {
            $refTui = new \ReflectionClass($tui);
            $writer = $refTui->getProperty('screenWriter')->getValue($tui);
            $refWriter = new \ReflectionClass($writer);

            return $refWriter->getProperty('previousLines')->getValue($writer);
        };

        $codeCell = null;
        foreach ($readScreen() as $rowIdx => $line) {
            $plain = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($line);
            $pos = strpos($plain, 'signup | bash');
            if (false !== $pos) {
                $col = \App\UI\Tui\Format\Ansi::width(substr($plain, 0, $pos));
                $codeCell = ['x' => $col + 2, 'y' => $rowIdx + 1, 'rowIdx' => $rowIdx];
                break;
            }
        }
        $this->assertNotNull($codeCell);

        $vt->simulateInput(sprintf("\e[<35;%d;%dM", $codeCell['x'], $codeCell['y']));
        $tui->tick();
        for ($step = 0; $step < 16; ++$step) {
            usleep(18000);
            $tui->tick();
        }

        $screenText = implode("\n", $readScreen());
        $this->assertStringContainsString('i=' . \App\UI\Tui\Format\HoverBlock::KITTY_ID_TOP_CORNER, $screenText, 'Hovered code block should draw Kitty top-left corner PNG');
        $this->assertStringContainsString('i=' . \App\UI\Tui\Format\HoverBlock::KITTY_ID_TOP_BAR, $screenText, 'Hovered code block should draw Kitty 3px top bar PNG');
        $this->assertStringContainsString('i=' . \App\UI\Tui\Format\HoverBlock::KITTY_ID_RIGHT_BAR_BASE, $screenText, 'Hovered code block should draw Kitty 3px right bar PNG');
        $this->assertStringContainsString('i=' . \App\UI\Tui\Format\HoverBlock::KITTY_ID_BOT_BAR, $screenText, 'Hovered code block should draw Kitty 3px bottom bar PNG');

        // Leaving code block must emit Kitty delete-range sequence for hover IDs
        $vt->consumeOutput();
        $vt->simulateInput("\e[<35;115;2M");
        $tui->tick();
        $leaveCodeOutput = $vt->consumeOutput();
        $this->assertStringContainsString(\App\UI\Tui\Format\HoverBlock::kittyClearSequence(), $leaveCodeOutput);

        $tui->stop();
    }
}
