<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Console;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\Gate;
use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\Review;
use KramKit\StoreHealth\Model\ScanFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    public function __construct(
        private readonly ScanFactory $scans,
        private readonly History $history,
        private readonly Config $config
    ) {
        parent::__construct('kramkit:health:check');
    }

    protected function configure(): void
    {
        $this->setDescription('Inspect store health or verify the scheduled monitoring heartbeat.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print machine-readable results.')
            ->addOption('prometheus', null, InputOption::VALUE_NONE, 'Print Prometheus text exposition for a local collector.')
            ->addOption('regressions-only', null, InputOption::VALUE_NONE, 'Gate on worsening checks and lost coverage. Requires --compare.')
            ->addOption('max-slowdown', null, InputOption::VALUE_REQUIRED, 'Fail at a relative latency increase of 1–1000 percent and at least 50 ms. Requires --compare.')
            ->addOption('no-save', null, InputOption::VALUE_NONE, 'Run a fresh scan without saving history.')
            ->addOption('latest', null, InputOption::VALUE_NONE, 'Read the newest scheduled scan, ignoring manual runs.')
            ->addOption('max-age', null, InputOption::VALUE_REQUIRED, 'Maximum scheduled report age in minutes. Defaults to three scan intervals.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Show one store ID plus global checks. Use 0 for global only.')
            ->addOption('compare', null, InputOption::VALUE_REQUIRED, 'Compare with this saved scan ID.')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'critical, warning or unknown (cumulative).', 'critical');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool)$input->getOption('json');
        try {
            $latest = $input->getOption('latest');
            $metrics = (bool)$input->getOption('prometheus');
            $regressions = (bool)$input->getOption('regressions-only');
            $fail = $input->getOption('fail-on');
            $store = $input->getOption('store');
            $age = $input->getOption('max-age') ?? (string)(3 * $this->config->interval());
            $compare = $input->getOption('compare');
            $budget = $input->getOption('max-slowdown');
            if (!in_array($fail, ['critical', 'warning', 'unknown'], true)
                || ($budget !== null && (!$compare || !ctype_digit($budget) || (int)$budget < 1 || (int)$budget > 1000))
                || ($json && $metrics) || ($regressions && !$compare)
                || ($latest && $input->getOption('no-save'))
                || ($store !== null && !ctype_digit($store))
                || !ctype_digit($age) || (int)$age < 1
                || ($compare !== null && (!ctype_digit($compare) || (int)$compare < 1))
            ) {
                return $this->error($output, $json, 'Invalid options. See kramkit:health:check --help.');
            }
            $before = $compare ? $this->history->get((int)$compare) : null;
            if ($compare && !$before) {
                return $this->error($output, $json, 'The comparison scan is unavailable.');
            }
            $report = $latest ? $this->history->get(0, true)
                : $this->scans->create()->run('cli', !$input->getOption('no-save'));
            if (!$report) {
                return $this->error($output, $json, 'No scheduled scan is available.');
            }
            if (($regressions || $budget !== null) && $latest && $before['scan_id'] >= $report['scan_id']) {
                return $this->error($output, $json, 'The regression baseline must precede the scheduled scan.');
            }
            $report['stale'] = $latest && time() - strtotime($report['created_at'] . ' UTC') > (int)$age * 60;
            if ($store !== null) {
                if (!in_array((int)$store, array_column($report['checks'], 'store'), true)) {
                    return $this->error($output, $json, 'The selected store is absent from the report.');
                }
                $report = $this->filter($report, (int)$store);
                if ($before) {
                    $before = $this->filter($before, (int)$store);
                }
            }
            $report['leads'] = Review::leads($report['checks']);
            $report += Review::compare($report, $before);
            unset($report['inventory']['modules'], $report['inventory']['packages']);
            $report['gate'] = Gate::evaluate($report['checks'], $fail, $regressions ? $before['checks'] : null);
            if ($before) {
                $timings = Review::timings($report['checks'], $before['checks'], (int)($budget ?? 30));
                $report['timings'] = $timings;
                if ($budget !== null) {
                    if (!$timings['compared'] && !$timings['missing']) {
                        return $this->error($output, $json, 'The baseline has no comparable timing measurements.');
                    }
                    $gate = $report['gate'];
                    $report['gate'] = [
                        'blocked' => array_values(array_unique(array_merge($gate['blocked'], array_keys($timings['slower'])))),
                        'lost_coverage' => array_values(array_unique(array_merge($gate['lost_coverage'], $timings['missing'])))
                    ];
                }
            }
            if ($metrics) {
                $output->writeln(Gate::metrics($report), OutputInterface::OUTPUT_RAW);
            } elseif ($json) {
                $output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
            } else {
                $output->writeln(sprintf(
                    'Scan #%d • %s UTC • %s • %d ms%s',
                    $report['scan_id'], $report['created_at'], $report['origin'], $report['duration_ms'],
                    $report['stale'] ? ' • STALE' : ''
                ));
                foreach ($report['checks'] as $id => $check) {
                    $change = $report['changes'][$id] ?? '';
                    $output->writeln(sprintf(
                        '[%s] %s %s — %s %s', strtoupper($check['status']), $id, $check['title'], $check['evidence'], $change
                    ), OutputInterface::OUTPUT_RAW);
                    if ($check['status'] !== 'pass') {
                        $output->writeln('  ' . $check['action'], OutputInterface::OUTPUT_RAW);
                    }
                }
                foreach ($report['leads'] as $lead) {
                    $output->writeln('  ' . $lead, OutputInterface::OUTPUT_RAW);
                }
                if ($report['gate']['lost_coverage']) {
                    $output->writeln('Lost coverage — ' . implode(', ', $report['gate']['lost_coverage']), OutputInterface::OUTPUT_RAW);
                }
                foreach ($report['timings']['slower'] ?? [] as $id => $values) {
                    $output->writeln(sprintf('Slower — %s, %s → %s ms (+%s%%)', $id, $values['from'], $values['to'], $values['percent']));
                }
                if ($report['settings']) {
                    $output->writeln('Changed settings — ' . implode(', ', array_keys($report['settings'])), OutputInterface::OUTPUT_RAW);
                }
                $output->writeln(sprintf('%d critical, %d warnings, %d unknown, %d passed.',
                    $report['critical'], $report['warning'], $report['unknown'], $report['passed']));
            }
            if ($report['stale'] || $report['gate']['lost_coverage']) {
                return 2;
            }
            return $report['gate']['blocked'] ? 1 : 0;
        } catch (\Throwable) {
            return $this->error($output, $json, 'Unable to complete diagnostics. Check the scan lock, module setup and database.');
        }
    }

    private function filter(array $report, int $store): array
    {
        $report['checks'] = array_filter($report['checks'], static fn($c) => !$c['store'] || $c['store'] === $store);
        $report['inventory'] = array_filter($report['inventory'], static fn($key) =>
            !str_starts_with($key, 'store_') || str_starts_with($key, 'store_0.') || str_starts_with($key, "store_$store."),
            ARRAY_FILTER_USE_KEY
        );
        return Review::counts($report['checks']) + $report;
    }

    private function error(OutputInterface $output, bool $json, string $message): int
    {
        $output->writeln($json ? json_encode(['error' => $message], JSON_THROW_ON_ERROR) : $message);
        return 2;
    }
}
