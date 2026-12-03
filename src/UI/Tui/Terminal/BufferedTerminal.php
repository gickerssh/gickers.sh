<?php

declare(strict_types=1);

namespace App\UI\Tui\Terminal;

use App\UI\Tui\Render\TerminalEnhancer;
use Symfony\Component\Tui\Terminal\TerminalInterface;

/**
 * Buffers DEC Mode 2026 synchronized frames so a complete UI frame (including
 * its closing `\x1b[?2026l` delimiter) is flushed to the underlying PTY/SSH
 * stream in a single write syscall instead of multiple small SSH packets.
 */
final class BufferedTerminal implements TerminalInterface
{
    private const MAX_BUFFER_BYTES = 1_048_576;

    private string $buffer = '';
    private bool $inSyncFrame = false;

    public function __construct(
        private readonly TerminalInterface $inner,
    ) {
    }

    public function start(callable $onInput, callable $onResize, callable $onKittyProtocolActivated): void
    {
        $this->inner->start($onInput, $onResize, $onKittyProtocolActivated);
    }

    public function stop(): void
    {
        $this->flush();
        $this->inner->stop();
    }

    public function write(string $data): void
    {
        if ('' === $data) {
            return;
        }

        if (!$this->inSyncFrame) {
            $beginPos = strrpos($data, TerminalEnhancer::SYNC_BEGIN);
            if (false === $beginPos) {
                $this->inner->write($data);

                return;
            }

            $endPos = strrpos($data, TerminalEnhancer::SYNC_END);
            if (false !== $endPos && $endPos > $beginPos && str_ends_with($data, TerminalEnhancer::SYNC_END)) {
                $this->inner->write($data);

                return;
            }

            $this->inSyncFrame = true;
            $this->buffer = $data;

            return;
        }

        $this->buffer .= $data;

        if (\strlen($this->buffer) >= self::MAX_BUFFER_BYTES || str_ends_with($data, TerminalEnhancer::SYNC_END)) {
            $this->flush();

            return;
        }

        $beginPos = strrpos($this->buffer, TerminalEnhancer::SYNC_BEGIN);
        $endPos = strrpos($this->buffer, TerminalEnhancer::SYNC_END);
        if (false !== $endPos && (false === $beginPos || $endPos > $beginPos)) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->inSyncFrame = false;
        if ('' === $this->buffer) {
            return;
        }

        $out = $this->buffer;
        $this->buffer = '';
        $this->inner->write($out);
    }

    public function getColumns(): int
    {
        return $this->inner->getColumns();
    }

    public function getRows(): int
    {
        return $this->inner->getRows();
    }

    public function isKittyProtocolActive(): bool
    {
        return $this->inner->isKittyProtocolActive();
    }

    public function moveBy(int $lines): void
    {
        $this->inner->moveBy($lines);
    }

    public function hideCursor(): void
    {
        $this->inner->hideCursor();
    }

    public function showCursor(): void
    {
        $this->inner->showCursor();
    }

    public function clearLine(): void
    {
        $this->inner->clearLine();
    }

    public function clearFromCursor(): void
    {
        $this->inner->clearFromCursor();
    }

    public function clearScreen(): void
    {
        $this->inner->clearScreen();
    }

    public function setTitle(string $title): void
    {
        $this->inner->setTitle($title);
    }

    public function bell(): void
    {
        $this->inner->bell();
    }

    public function isVirtual(): bool
    {
        return $this->inner->isVirtual();
    }
}
