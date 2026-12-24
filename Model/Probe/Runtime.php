<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\LogSummary;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Filesystem\DirectoryList;
use Throwable;

class Runtime implements ProbeInterface
{
    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId > 0) {
            return [];
        }
        $findings = [];
        try {
            $path = $this->directories->getPath(DirectoryList::VAR_DIR);
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            if ($total === false || $free === false || $total <= 0) {
                throw new \RuntimeException();
            }
            $percent = round($free / $total * 100, 1);
            $findings[] = new Finding(
                'disk_free_percent',
                'runtime',
                $percent < $scope->threshold('disk_free_percent') / 2 ? 'critical' : ($percent < $scope->threshold('disk_free_percent') ? 'warning' : 'pass'),
                (string)__('Disk headroom'),
                (string)__('%1% free on the filesystem containing var. %2 GiB available. Warning below %3%.', $percent, round($free / 1073741824, 1), $scope->threshold('disk_free_percent')),
                (string)__('Add disk capacity or remove unneeded files if free space is low.'),
                $percent,
                '%'
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'disk_free_percent',
                'runtime',
                'unknown',
                (string)__('Disk headroom'),
                (string)__('Free space for the var filesystem could not be measured.'),
                (string)__('Check filesystem access and available disk capacity.')
            );
        }
        try {
            $writable = is_writable($this->directories->getPath(DirectoryList::VAR_DIR));
            $findings[] = new Finding(
                'var_writable',
                'runtime',
                $writable ? 'pass' : 'warning',
                (string)__('Runtime directory access'),
                $writable ? (string)__('The var directory is writable by this PHP process.') : (string)__('The var directory is not writable by this PHP process.'),
                (string)__('Check ownership and permissions for the process running this check.')
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'var_writable',
                'runtime',
                'unknown',
                (string)__('Runtime directory access'),
                (string)__('The var directory could not be checked.'),
                (string)__('Check the runtime directory configuration and permissions.')
            );
        }
        $limit = (string)ini_get('memory_limit');
        $findings[] = new Finding(
            'php_memory_limit',
            'runtime',
            $limit === '' ? 'unknown' : 'pass',
            (string)__('PHP memory limit'),
            $limit === '' ? (string)__('The PHP memory limit is unavailable.') : (string)__('The current PHP process reports a memory limit of %1.', $limit),
            (string)__('Review memory limits for both web and command-line PHP processes.')
        );
        $cli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
        $enabled = extension_loaded('Zend OPcache') && (bool)ini_get('opcache.enable') && (!$cli || (bool)ini_get('opcache.enable_cli'));
        $findings[] = new Finding(
            'php_opcache',
            'runtime',
            $enabled ? 'pass' : ($cli ? 'unknown' : 'warning'),
            (string)__('PHP OPcache'),
            $enabled ? (string)__('OPcache is enabled for this PHP process.') : ($cli ? (string)__('OPcache is not enabled for this command-line process. Web PHP may differ.') : (string)__('OPcache is not enabled for this PHP process.')),
            (string)__('Check OPcache settings for the PHP processes serving the storefront.')
        );
        foreach (['system', 'exception'] as $name) {
            array_push($findings, ...$this->inspectLog($name));
        }
        return $findings;
    }

    private function inspectLog(string $name): array
    {
        $sizeKey = $name . '_log_size';
        $severityKey = $name . '_log_severity';
        $title = $name === 'system' ? (string)__('System log') : (string)__('Exception log');
        try {
            $path = $this->directories->getPath(DirectoryList::LOG) . DIRECTORY_SEPARATOR . $name . '.log';
            if (is_link($path) || !is_file($path) || !is_readable($path)) {
                throw new \RuntimeException();
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                throw new \RuntimeException();
            }
            try {
                $stat = fstat($handle);
                if ($stat === false) {
                    throw new \RuntimeException();
                }
                $size = $stat['size'];
                $offset = max(0, $size - 131072);
                if (fseek($handle, $offset) !== 0) {
                    throw new \RuntimeException();
                }
                $sample = stream_get_contents($handle, 131072);
                if ($sample === false || strlen($sample) !== $size - $offset) {
                    throw new \RuntimeException();
                }
            } finally {
                fclose($handle);
            }
            $sizeFinding = new Finding(
                $sizeKey, 'runtime', $size >= 536870912 ? 'warning' : 'pass', (string)__('%1 size', $title),
                (string)__('The log size is %1 MiB.', round($size / 1048576, 2)),
                (string)__('Review log rotation and retention. The warning threshold is 512 MiB.'),
                round($size / 1048576, 2), 'MiB'
            );
            if ($offset > 0) {
                $newline = strpos($sample, "\n");
                $sample = $newline === false ? '' : substr($sample, $newline + 1);
            }
            $completeEnd = $sample === '' || str_ends_with($sample, "\n");
            if (!$completeEnd) {
                $newline = strrpos($sample, "\n");
                $sample = $newline === false ? '' : substr($sample, 0, $newline + 1);
            }
            $summary = (new LogSummary())->summarize($sample, time());
            $count = $summary['count'];
            $status = $count > 0 ? 'warning' : (($offset > 0 || !$completeEnd || $summary['unrecognized'] || ($size > 0 && $summary['recognized'] === 0)) ? 'unknown' : 'pass');
            $evidence = (string)__('The last 128 KiB contains %1 recognized records at ERROR level or above from the last 24 hours. An incomplete or unrecognized sample cannot establish a clean result.', $count);
            $action = (string)__('Review application logs and investigate recurring errors.');
            if ($count > 0) {
                $categories = [
                    'database' => [(string)__('Database and locks'), (string)__('Check database connectivity, slow queries and lock contention.')],
                    'search' => [(string)__('Search'), (string)__('Check search service health, connectivity and indexes.')],
                    'payment' => [(string)__('Payment'), (string)__('Check payment provider connectivity and transaction configuration.')],
                    'cache' => [(string)__('Cache'), (string)__('Check cache service health, connectivity and capacity.')],
                    'email' => [(string)__('Outbound email'), (string)__('Check mail transport configuration and delivery service health.')],
                    'filesystem' => [(string)__('Filesystem'), (string)__('Check available space and application file permissions.')],
                    'php' => [(string)__('PHP'), (string)__('Check PHP process health, resource limits and application configuration.')],
                    'other' => [(string)__('Other'), (string)__('Review application logs and investigate recurring errors.')],
                ];
                [$label, $action] = $categories[$summary['category']];
                $evidence .= ' ' . (string)__('Most common category — %1 (%2 records).', $label, $summary['category_count']);
                if ($summary['burst'] >= 5) {
                    $evidence .= ' ' . (string)__('A recent burst contains %1 records in the last 10 minutes.', $summary['burst']);
                }
                if ($summary['category_count'] >= 3) {
                    $evidence .= ' ' . (string)__('The most common category is repeated.');
                }
            }
            return [$sizeFinding, new Finding(
                $severityKey, 'runtime', $status, (string)__('%1 errors', $title),
                $evidence,
                $action,
                (float)$count, 'records'
            )];
        } catch (Throwable $e) {
            return [
                new Finding(
                    $sizeKey, 'runtime', 'unknown', (string)__('%1 size', $title),
                    (string)__('The log size could not be measured. The file may be absent, unreadable or a symbolic link.'),
                    (string)__('Check the log file and logging configuration.')
                ),
                new Finding(
                    $severityKey, 'runtime', 'unknown', (string)__('%1 errors', $title),
                    (string)__('The log sample could not be read.'),
                    (string)__('Check the log file and logging configuration.')
                ),
            ];
        }
    }
}
