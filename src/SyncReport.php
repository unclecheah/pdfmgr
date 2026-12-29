<?php
declare(strict_types=1);

namespace PdfMgr;

final class SyncReport
{
	private readonly bool $interactive;
	private int $files = 0;
	private int $done = 0;
	private int $totalBytes = 0;
	private int $processed = 0;
	private int $written = 0;
	private float $last = 0;

	public function __construct(
		private readonly Arguments $args, private readonly SyncNode $a, private readonly SyncNode $b
	) {
		$this->interactive = !isset($args->flags['--json']) && !isset($args->flags['-q']) && stream_isatty(STDERR);
	}

	public function start(array $plan, array $source): void
	{
		foreach ($plan as $step) {
			if (in_array($step['action'], ['copy', 'replace'], true)) {
				$this->files++;
				$this->totalBytes += $source[$step['path']]['size'];
			}
		}
	}

	public function progress(): ?callable
	{
		if (!$this->interactive) {
			return null;
		}
		return function (int $current, int $resumed): void {
			if (microtime(true) - $this->last >= 0.2) {
				$percent = 100 * ($this->processed + $current) / max(1, $this->totalBytes);
				fprintf(STDERR, "\rTransferring %d/%d   %3d%%   %d bytes", $this->done + 1, $this->files,
					$percent, $this->written + $current - $resumed);
				$this->last = microtime(true);
			}
		};
	}

	public function advance(array $step): void
	{
		if (isset($step['bytes'])) {
			$this->done++;
			$this->written += $step['bytes'];
			$this->processed += $step['bytes'] + $step['resumed'];
		}
	}

	public function finish(): void
	{
		if ($this->interactive && $this->files) {
			fprintf(STDERR, "\rTransferred %d/%d   %3d%%   %d bytes\n", $this->done, $this->files,
				$this->totalBytes ? 100 * $this->processed / $this->totalBytes : 100 * $this->done / $this->files, $this->written);
		}
	}

	public function format(array $plan): array
	{
		$execute = isset($this->args->flags['-x']);
		$force = isset($this->args->flags['-f']);
		$cached = isset($this->args->flags['--cached']);
		$verbose = isset($this->args->flags['-v']);
		$warnings = [];
		if ($cached) {
			$warnings[] = 'Cached preview only. Indexes and pair history may be stale.';
		}
		if (!$force) {
			foreach ([$this->a, $this->b] as $node) {
				if ($node->warning) {
					$warnings[] = "$node->name: $node->warning";
				}
			}
		}
		$title = ($execute ? 'Sync' : 'Preview') . ($force ? ' (forced)' : '');
		$lines = ["$title  " . $this->a->name . ' -> ' . $this->b->name];
		foreach ($warnings as $warning) {
			$lines[] = "WARNING: $warning";
		}
		$counts = array_fill_keys(['copy', 'replace', 'rename', 'delete', 'mkdir', 'rmdir', 'same', 'keep', 'conflict', 'warning'], 0);
		$actions = [];
		$applied = $failed = $resumed = 0;
		foreach ($plan as $step) {
			$action = $step['action'];
			$counts[$action]++;
			$skip = in_array($action, ['same', 'keep', 'conflict', 'warning'], true);
			$step['result'] ??= $skip ? 'skipped' : 'planned';
			$applied += (int) ($step['result'] === 'applied');
			$failed += (int) ($step['result'] === 'failed');
			$resumed += $step['resumed'] ?? 0;
			if ($action === 'same' && !$verbose) {
				continue;
			}
			$actions[] = $step;
			$prefix = $execute && !$skip ? $step['result'] . ' ' : '';
			$line = $prefix . $action . '  ' . (isset($step['from']) ? $step['from'] . ' -> ' : '') . $step['path'];
			if (isset($step['afterCopy']) && !$execute) {
				$line .= '  after copying ' . $step['afterCopy'];
			}
			if (isset($step['reason'])) {
				$line .= '  ' . $step['reason'];
			}
			if ($verbose && isset($step['backup'])) {
				$line .= '  Backup: ' . $step['backup'];
			}
			$lines[] = $line;
		}
		$summary = [];
		foreach ($counts as $kind => $count) {
			if ($count) {
				$summary[] = "$kind $count";
			}
		}
		$lines[] = $summary ? implode(', ', $summary) : 'Both selections are empty.';
		if ($execute) {
			$lines[] = "$applied applied, $failed failed, $this->written bytes transferred, $resumed bytes resumed";
		}
		return [[
			'source' => $this->a->name, 'destination' => $this->b->name, 'execute' => $execute,
			'force' => $force, 'cached' => $cached, 'warnings' => $warnings, 'counts' => $counts,
			'applied' => $applied, 'failed' => $failed, 'bytes' => $this->written, 'resumed' => $resumed, 'actions' => $actions,
		], implode(PHP_EOL, $lines)];
	}
}
