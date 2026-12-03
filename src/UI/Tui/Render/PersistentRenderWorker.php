<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use App\Shared\Infrastructure\Process\PhpBinary;
use App\UI\Tui\AsyncLoader;
use Revolt\EventLoop;

/**
 * Keeps a single long-lived PHP worker process alive per TUI session so
 * heavy Termstrap CSS parsing/DOM layout and Tempest highlighting reuse
 * in-memory caches (`CssMatcher::$builtInMatcherCache`, `Highlighter`) without
 * paying PHP CLI + autoloader cold-start on every README or file open.
 */
final class PersistentRenderWorker
{
    /** @var resource|null */
    private $process;
    /** @var resource|null */
    private $stdin;
    /** @var resource|null */
    private $stdout;
    /** @var resource|null */
    private $stderr;

    private ?string $readWatcherId = null;
    private string $readBuffer = '';
    private int $nextId = 1;
    private ?AsyncLoader $activeAsync = null;

    /** @var array<int, array{owner: object, callback: \Closure(array<string, mixed>): void}> */
    private array $pending = [];

    public function __construct(
        private readonly ?string $workerScript = null,
    ) {
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    /**
     * Queue a Termstrap document render on the persistent worker.
     *
     * @param array<string, mixed>                             $options
     * @param \Closure(bool $ok, string $output): void         $onDone
     */
    public function requestDocument(
        object $owner,
        AsyncLoader $async,
        string $filename,
        string $content,
        int $width,
        array $options,
        \Closure $onDone,
    ): int {
        return $this->sendRequest(
            $owner,
            $async,
            [
                'op' => 'doc',
                'filename' => $filename,
                'content' => $content,
                'width' => $width,
                'options' => $options,
            ],
            static function (array $resp) use ($onDone): void {
                $ok = (bool) ($resp['ok'] ?? false);
                $output = \is_string($resp['output'] ?? null) ? $resp['output'] : '';
                $onDone($ok, $output);
            },
        );
    }

    /**
     * Queue a Tempest syntax-highlight job on the persistent worker.
     *
     * @param \Closure(bool $ok, ?list<string> $lines): void $onDone
     */
    public function requestHighlight(
        object $owner,
        AsyncLoader $async,
        string $path,
        string $content,
        \Closure $onDone,
    ): int {
        return $this->sendRequest(
            $owner,
            $async,
            [
                'op' => 'highlight',
                'path' => $path,
                'content' => $content,
            ],
            static function (array $resp) use ($onDone): void {
                $ok = (bool) ($resp['ok'] ?? false);
                $rawLines = $resp['lines'] ?? null;
                /** @var list<string>|null $lines */
                $lines = \is_array($rawLines)
                    ? array_values(array_filter($rawLines, static fn (mixed $l): bool => \is_string($l)))
                    : null;
                $onDone($ok, $lines);
            },
        );
    }

    public function cancelOwner(object $owner): void
    {
        foreach ($this->pending as $id => $entry) {
            if ($entry['owner'] === $owner) {
                unset($this->pending[$id]);
            }
        }
    }

    /**
     * Drain ready NDJSON responses without blocking. Returns true while jobs remain pending.
     */
    public function poll(): bool
    {
        if (null === $this->stdout || !\is_resource($this->stdout)) {
            $this->failAllPending();

            return false;
        }

        if (\is_resource($this->stderr)) {
            @fread($this->stderr, 65536);
        }

        while (true) {
            $chunk = @fread($this->stdout, 65536);
            if (false === $chunk || '' === $chunk) {
                break;
            }
            $this->readBuffer .= $chunk;
        }

        $dispatched = 0;
        while (false !== ($nlPos = strpos($this->readBuffer, "\n"))) {
            $line = substr($this->readBuffer, 0, $nlPos);
            $this->readBuffer = substr($this->readBuffer, $nlPos + 1);
            $line = trim($line);
            if ('' === $line) {
                continue;
            }

            /** @var mixed $decoded */
            $decoded = json_decode($line, true);
            if (!\is_array($decoded) || !\is_int($decoded['id'] ?? null)) {
                continue;
            }
            $id = $decoded['id'];
            if (!isset($this->pending[$id])) {
                continue;
            }

            $entry = $this->pending[$id];
            unset($this->pending[$id]);
            ++$dispatched;
            /** @var array<string, mixed> $decoded */
            ($entry['callback'])($decoded);
        }

        if ($dispatched > 0) {
            $this->activeAsync?->requestRender();
        }

        if (!\is_resource($this->stdout) || @feof($this->stdout)) {
            $this->closeProcess();
            $this->failAllPending();

            return false;
        }

        return [] !== $this->pending;
    }

    public function shutdown(): void
    {
        $this->pending = [];
        $this->activeAsync?->removeTicker($this);
        $this->activeAsync = null;
        $this->closeProcess();
    }

    /**
     * @param array<string, mixed>                 $payload
     * @param \Closure(array<string, mixed>): void $onResponse
     */
    private function sendRequest(object $owner, AsyncLoader $async, array $payload, \Closure $onResponse): int
    {
        $this->ensureStarted();
        $id = $this->nextId++;
        $payload['id'] = $id;
        $line = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) . "\n";

        if (!\is_resource($this->stdin)) {
            throw new \RuntimeException('Persistent render worker stdin is unavailable');
        }

        $this->pending[$id] = ['owner' => $owner, 'callback' => $onResponse];
        $this->activeAsync = $async;
        $async->addTicker($this, fn (): bool => $this->poll());

        if (!$this->writeAllAndDrain($line)) {
            unset($this->pending[$id]);
            $this->closeProcess();
            throw new \RuntimeException('Failed to write request to persistent render worker');
        }

        return $id;
    }

    private function writeAllAndDrain(string $data): bool
    {
        if (!\is_resource($this->stdin)) {
            return false;
        }

        $len = \strlen($data);
        $offset = 0;
        $attempts = 0;

        while ($offset < $len) {
            $written = @fwrite($this->stdin, substr($data, $offset));
            if (false === $written) {
                return false;
            }
            if (0 === $written) {
                $this->poll();
                if (++$attempts > 200) {
                    return false;
                }
                usleep(500);
                continue;
            }
            $offset += $written;
        }

        @fflush($this->stdin);

        return true;
    }

    private function ensureStarted(): void
    {
        if (\is_resource($this->process) && \is_resource($this->stdin) && \is_resource($this->stdout)) {
            $status = @proc_get_status($this->process);
            if ($status['running']) {
                return;
            }
        }

        $this->closeProcess();
        $this->readBuffer = '';

        $script = $this->workerScript ?? (\dirname(__DIR__, 4) . '/bin/tui-render-worker.php');
        if (!is_file($script)) {
            throw new \RuntimeException('Render worker script missing: ' . $script);
        }

        $pipes = [];
        $proc = @proc_open(
            [PhpBinary::find(), $script],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (!\is_resource($proc) || !isset($pipes[0], $pipes[1], $pipes[2])) {
            throw new \RuntimeException('Unable to spawn persistent TUI render worker');
        }

        $this->process = $proc;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];

        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);

        try {
            $this->readWatcherId = EventLoop::onReadable($this->stdout, function (): void {
                if (!$this->poll()) {
                    $this->activeAsync?->removeTicker($this);
                }
            });
        } catch (\Throwable) {
            $this->readWatcherId = null;
        }
    }

    private function failAllPending(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $entry) {
            ($entry['callback'])(['id' => 0, 'ok' => false, 'error' => 'worker_exited']);
        }
    }

    private function closeProcess(): void
    {
        if (null !== $this->readWatcherId) {
            try {
                EventLoop::cancel($this->readWatcherId);
            } catch (\Throwable) {
            }
            $this->readWatcherId = null;
        }

        foreach ([$this->stdin, $this->stdout, $this->stderr] as $pipe) {
            if (\is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $this->stdin = null;
        $this->stdout = null;
        $this->stderr = null;

        if (\is_resource($this->process)) {
            $status = @proc_get_status($this->process);
            if ($status['running']) {
                @proc_terminate($this->process);
            }
            @proc_close($this->process);
        }
        $this->process = null;
    }
}
