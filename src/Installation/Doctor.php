<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Illuminate\Console\Command;
use Symfony\Component\Console\Helper\OutputWrapper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

/** @internal */
final class Doctor extends Command
{
    protected $signature = 'correlateops:doctor {--json : Print a redacted report for deployment checks}
        {--queue : Inspect the reserved local queue even after switching to synchronous storage}';

    protected $description = 'Check monitoring setup without recording an event or contacting a notification destination';

    public function handle(Diagnostics $diagnostics): int
    {
        $report = $diagnostics->inspect(inspectQueue: $this->option('queue'));
        if ($this->option('json')) {
            $this->output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } else {
            $this->display($report);
        }

        return $report->ok() ? self::SUCCESS : self::FAILURE;
    }

    private function display(DiagnosticReport $report): void
    {
        $width = max(36, min(120, (new Terminal)->getWidth()));
        $wrapper = new OutputWrapper;
        $required = array_filter($report->checks, static fn ($check) => $check['required']);
        $this->line(match (true) {
            ! $required => '<fg=cyan;options=bold>SKIP</>  No required checks enabled',
            $report->ok() => '<fg=green;options=bold>PASS</>  Required checks passed',
            default => '<fg=red;options=bold>FAIL</>  Review required checks',
        });
        foreach ($report->scopeLines() as $line) {
            $this->output->writeln($wrapper->wrap($line, $width), OutputInterface::OUTPUT_RAW);
        }

        $fixes = $tips = [];
        $optional = array_diff_key($report->checks, $required);
        $details = max(array_map('mb_strwidth', array_column($report->checks, 'message')));
        foreach (['Required checks' => $required, 'Optional checks' => $optional] as $title => $checks) {
            if (! $checks) {
                continue;
            }
            $rows = [];
            foreach ($checks as $check) {
                $rows[] = [$check['label'], $this->status($check['status'], $check['required']), $check['message']];
                if ($check['action'] === '') {
                    continue;
                }
                $action = $check['label'].' · '.$check['action'];
                if ($check['status'] === 'unavailable') {
                    $fixes[] = $action;
                } else {
                    $tips[] = $action;
                }
            }
            $this->newLine();
            if ($width < 72) {
                $this->line("<options=bold>{$title}</>");
                foreach ($rows as [$label, $status, $message]) {
                    $this->line("  {$label}  {$status}");
                    $this->line('    '.$wrapper->wrap($message, $width - 4, "\n    "));
                }
            } else {
                // Reserve 21 columns for labels, 11 for status and 10 for table padding.
                $column = min($details, $width - 42);
                (new Table($this->output))->setStyle('symfony-style-guide')
                    ->setHeaders([$title, 'Status', 'Details'])->setRows($rows)
                    ->setColumnWidths([21, 11, $column])->setColumnMaxWidth(2, $column)->render();
            }
        }

        if ($fixes || $tips) {
            $this->newLine();
            $this->line('<options=bold>Next steps</>');
            foreach ([...$fixes, ...$tips] as $action) {
                $this->output->writeln('  - '.$wrapper->wrap($action, $width - 4, "\n    "), OutputInterface::OUTPUT_RAW);
            }
        }
    }

    private function status(string $status, bool $required): string
    {
        $color = match ($status) {
            'ready' => 'green',
            'configured' => 'cyan',
            'disabled' => 'gray',
            'unavailable' => $required ? 'red' : 'yellow',
            default => 'yellow',
        };

        return "<fg={$color}>".ucfirst($status).'</>';
    }
}
