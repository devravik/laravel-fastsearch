<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Installation\RequirementChecker;
use DevRavik\FastSearch\Installation\RequirementResult;
use Illuminate\Console\Command;

final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:doctor
        {--json : Output diagnostic results as JSON}';

    /** @var string */
    protected $description = 'Run FastSearch installation and environment diagnostics';

    public function handle(FastSearchManager $manager, RequirementChecker $checker): int
    {
        $report = $checker->run($manager, true);

        if ((bool) $this->option('json')) {
            $payload = [
                'status' => $report['status'],
                'summary' => [
                    'passes' => $report['passes'],
                    'warnings' => $report['warnings'],
                    'failures' => $report['failures'],
                    'blocking_failures' => $report['blocking_failures'],
                ],
                'platform' => $report['platform'],
                'checks' => array_map(
                    static fn (RequirementResult $result): array => $result->toArray(),
                    $report['checks'],
                ),
            ];

            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $this->line(is_string($encoded) ? $encoded : '{}');

            return $report['blocking_failures'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->line('Laravel FastSearch Diagnostics');
        $this->line(str_repeat('-', 40));

        foreach ($report['checks'] as $check) {
            $tag = match ($check->status) {
                RequirementResult::STATUS_PASS => '<fg=green>PASS</>',
                RequirementResult::STATUS_WARN => '<fg=yellow>WARN</>',
                default => '<fg=red>FAIL</>',
            };

            $this->line(sprintf('  %s  %s: %s', $tag, $check->label, $check->summary));
        }

        $remediations = array_values(array_filter(
            $report['checks'],
            static fn (RequirementResult $check): bool => ! $check->isPass() && $check->remediation !== null && $check->remediation !== '',
        ));

        if ($remediations !== []) {
            $this->newLine();
            $this->line('Remediation:');
            foreach ($remediations as $item) {
                $this->line(sprintf('  [%s] %s: %s', $item->status, $item->label, (string) $item->remediation));
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Summary: %d passed, %d warnings, %d failed',
            $report['passes'],
            $report['warnings'],
            $report['failures'],
        ));

        return $report['blocking_failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
