<?php

declare(strict_types=1);

namespace App\UI\Console\Command\Dev;

use App\UI\Tui\Format\HoverBlock;
use App\UI\Tui\Render\TwigTuiRenderer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Tui\Ansi\AnsiUtils;

#[AsCommand(
    name: 'dev:tui:inspect',
    description: 'Headless TUI template renderer and hover/animation inspector for agentic debugging.',
)]
final class TuiInspectCommand extends Command
{
    public function __construct(
        private readonly TwigTuiRenderer $twigTui,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('template', 't', InputOption::VALUE_REQUIRED, 'TUI Twig template (e.g. pages/about/index.html.twig)', 'pages/about/index.html.twig')
            ->addOption('width', 'w', InputOption::VALUE_REQUIRED, 'Terminal width in columns', '120')
            ->addOption('hover', null, InputOption::VALUE_REQUIRED, 'Simulate hover at col,line (0-based, e.g. 70,15)')
            ->addOption('hover-text', null, InputOption::VALUE_REQUIRED, 'Simulate hover on the first line containing this text')
            ->addOption('scan-cards', null, InputOption::VALUE_NONE, 'Scan the entire rendered output for all detectable HoverBlocks')
            ->addOption('dump', null, InputOption::VALUE_REQUIRED, 'Dump plain lines in range start..end (e.g. 84..91)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output structured JSON for agentic inspection');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $template = (string) $input->getOption('template');
        if (!str_starts_with($template, '@tui/')) {
            $template = '@tui/' . ltrim($template, '/');
        }
        $width = max(20, (int) $input->getOption('width'));

        $rawLines = $this->twigTui->renderLines($template, ['terminal_width' => $width], $width);
        [$lines, $markers] = HoverBlock::extractAndStripMarkers($rawLines);

        $result = [
            'template' => $template,
            'width' => $width,
            'lineCount' => \count($lines),
            'markerCount' => array_sum(array_map('count', $markers)),
        ];

        $hoverOpt = $input->getOption('hover');
        $hoverText = $input->getOption('hover-text');

        if (\is_string($hoverOpt) && '' !== $hoverOpt) {
            [$colStr, $lineStr] = array_pad(explode(',', $hoverOpt, 2), 2, '0');
            $col = (int) trim($colStr);
            $line = (int) trim($lineStr);
            $result['hover'] = [
                'line' => $line,
                'col' => $col,
                'block' => HoverBlock::detectAt($lines, $line, $col, $markers, true),
            ];
        } elseif (\is_string($hoverText) && '' !== $hoverText) {
            foreach ($lines as $i => $l) {
                $plain = AnsiUtils::stripAnsiCodes($l);
                $pos = mb_strpos($plain, $hoverText);
                if (false !== $pos) {
                    $col = mb_strwidth(mb_substr($plain, 0, $pos), 'UTF-8');
                    $result['hover'] = [
                        'matchedText' => $hoverText,
                        'line' => $i,
                        'col' => $col,
                        'block' => HoverBlock::detectAt($lines, $i, $col, $markers, true),
                    ];
                    break;
                }
            }
        }

        if ($input->getOption('scan-cards')) {
            $result['blocks'] = $this->scanAllBlocks($lines, $markers, $width);
        }

        $dumpOpt = $input->getOption('dump');
        if (\is_string($dumpOpt) && '' !== $dumpOpt) {
            [$s, $e] = array_pad(explode('..', $dumpOpt, 2), 2, $dumpOpt);
            $dump = [];
            for ($i = max(0, (int) $s); $i <= min(\count($lines) - 1, (int) $e); ++$i) {
                $dump[$i] = AnsiUtils::stripAnsiCodes($lines[$i]);
            }
            $result['dump'] = $dump;
        }

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($result, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }

        $output->writeln(\sprintf('<info>Template:</info> %s (width=%d, lines=%d, markers=%d)', $template, $width, $result['lineCount'], $result['markerCount']));
        if (isset($result['hover'])) {
            $output->writeln('<info>Hover:</info> ' . json_encode($result['hover'], \JSON_UNESCAPED_SLASHES));
        }
        if (isset($result['blocks'])) {
            $output->writeln(\sprintf('<info>Detected blocks (%d):</info>', \count($result['blocks'])));
            foreach ($result['blocks'] as $b) {
                $output->writeln(\sprintf(
                    '  - [%s] lines %d..%d cols %d..%d color=rgb(%d,%d,%d)',
                    $b['type'],
                    $b['startLine'],
                    $b['endLine'],
                    $b['leftCol'],
                    $b['rightCol'],
                    $b['color'][0],
                    $b['color'][1],
                    $b['color'][2],
                ));
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string>                                                             $lines
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markers
     *
     * @return list<array<string, mixed>>
     */
    private function scanAllBlocks(array $lines, array $markers, int $width): array
    {
        $seen = [];
        $blocks = [];
        $stepCol = max(4, (int) floor($width / 8));

        foreach ($lines as $i => $_line) {
            for ($col = 2; $col < $width; $col += $stepCol) {
                $block = HoverBlock::detectAt($lines, $i, $col, $markers, true);
                if (null === $block) {
                    continue;
                }
                $key = $block['type'] . ':' . $block['startLine'] . ':' . $block['leftCol'];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }
}
