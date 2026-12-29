<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use RuntimeException;

final class SyncCommand
{
	private readonly string $cache;

	public function __construct(string $app)
	{
		$this->cache = $app . '/cache';
	}

	public function execute(Arguments $args, Config $config, string $host): array
	{
		[$from, $to] = $args->operands;
		if ($from === $to) {
			throw new InvalidArgumentException('Choose two different nodes.');
		}
		if (!extension_loaded('pdo_sqlite')) {
			throw new RuntimeException('Sync requires the pdo_sqlite extension.');
		}
		$cached = isset($args->flags['--cached']);
		$resolver = new NodeResolver($host);
		$a = new SyncNode($from, $config, $resolver, $this->cache, $cached);
		$b = new SyncNode($to, $config, $resolver, $this->cache, $cached);
		$locks = [];
		try {
			if (!$cached) {
				if ($a->root && $b->root && self::overlap($a->root, $b->root)) {
					throw new InvalidArgumentException('Sync requires distinct, non-overlapping roots.');
				}
				$locks[] = $a->lock();
				$locks[] = $b->lock();
				if ($a->remote && $b->remote && $a->remote->host === $b->remote->host
					&& self::overlap($a->remote->serverRoot, $b->remote->serverRoot)) {
					throw new InvalidArgumentException('Remote sync requires distinct, non-overlapping roots.');
				}
			}
			$source = $a->snapshot();
			$destination = $b->snapshot();
			$history = new PairHistory($a, $b, $this->cache);
			$base = $history->load();
			// Never interpret a file excluded by either node as an addition or deletion.
			foreach ($source + $destination as $path => $row) {
				$directory = $row['type'] === 'directory';
				if (!$a->filter->allows($row['path'], $directory) || !$b->filter->allows($row['path'], $directory)) {
					unset($source[$path], $destination[$path]);
				}
			}
			$plan = (new SyncPlanner(isset($args->flags['-f'])))->plan($source, $destination, $base);
			$report = new SyncReport($args, $a, $b);
			if (isset($args->flags['-x'])) {
				$history->prepare();
				$executor = new SyncExecutor($a, $b, $config->filters['followLinks'], $this->cache);
				$changed = [];
				$report->start($plan, $source);
				foreach ($plan as &$step) {
					$path = $step['path'];
					if ($step['action'] === 'same') {
						if ($source[$path]['type'] === 'file') {
							$base[$path] = $source[$path];
						}
						continue;
					}
					if (in_array($step['action'], ['warning', 'conflict', 'keep'], true)) {
						continue;
					}
					if (isset($step['afterCopy']) && !isset($changed[$step['afterCopy']])) {
						$step += ['result' => 'skipped', 'reason' => 'The moved file was not copied successfully.'];
						continue;
					}
					try {
						$step += $executor->apply($step, $source, $destination, $report->progress());
						if ($step['result'] === 'applied') {
							$changed[$path] = true;
							if (isset($step['from'])) {
								unset($base[$step['from']]);
							}
							if (($source[$path]['type'] ?? null) === 'file') {
								$base[$path] = $source[$path];
							} else {
								unset($base[$path]);
							}
						}
					} catch (RuntimeException $error) {
						$step += ['result' => 'failed', 'reason' => $error->getMessage()];
					}
					$report->advance($step);
				}
				unset($step);
				$report->finish();
				if ($changed) {
					$b->snapshot($changed);
				}
				foreach (array_diff_key($base, $source, $destination) as $path => $row) {
					if ($a->filter->allows($row['path'], false) && $b->filter->allows($row['path'], false)) {
						unset($base[$path]);
					}
				}
				$history->save($base);
			}
			return $report->format($plan);
		} finally {
			foreach ($locks as $lock) {
				if ($lock instanceof RemoteNode) {
					$lock->release();
				} else {
					fclose($lock);
				}
			}
		}
	}

	private static function overlap(string $a, string $b): bool
	{
		return BackupStore::relativePath($a, $b) !== null || BackupStore::relativePath($b, $a) !== null;
	}
}
