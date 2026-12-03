<?php

declare(strict_types=1);

namespace App\UI\Ssh;

use App\Shared\Domain\Exception\DomainException;
use App\UI\Tui\Render\Theme;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleExceptionInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class ExceptionRenderer
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function render(\Throwable $exception, OutputInterface $output): int
    {
        $errOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if ($exception instanceof DomainException || $exception instanceof ConsoleExceptionInterface) {
            $this->writeError($errOutput, $exception->getMessage());

            return 1;
        }

        $this->logger?->error(sprintf('Unhandled SSH error: %s', $exception->getMessage()), [
            'exception' => $exception,
        ]);

        // Always emit to stderr so `docker compose logs -f` captures unhandled SSH errors.
        @file_put_contents('php://stderr', sprintf(
            "[SSH ERROR] %s: %s in %s:%d\n%s\n",
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString(),
        ));

        if ($this->isDebug()) {
            $this->writeError($errOutput, sprintf(
                "%s: %s in %s:%d\n\n%s",
                $exception::class,
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine(),
                $exception->getTraceAsString(),
            ));
        } else {
            $this->writeError($errOutput, 'An internal server error occurred.');
        }

        return 1;
    }

    private function isDebug(): bool
    {
        $env = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'prod';
        $debug = $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: '0';

        return 'dev' === $env || \in_array(strtolower((string) $debug), ['1', 'true', 'yes', 'on'], true);
    }

    private function writeError(OutputInterface $errOutput, string $message): void
    {
        if ($errOutput->isDecorated()) {
            $prefix = Theme::style('Error:', Theme::SELECTOR, bold: true);
            $errOutput->writeln(sprintf('%s %s', $prefix, Theme::style($message, Theme::FG)), OutputInterface::OUTPUT_RAW);
        } else {
            $errOutput->writeln(sprintf('Error: %s', $message), OutputInterface::OUTPUT_RAW);
        }
    }
}
