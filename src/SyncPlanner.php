<?php
declare(strict_types=1);

namespace PdfMgr;

final class SyncPlanner
{
	public function __construct(private readonly bool $force) {}

	/** All decisions are made from snapshots, including for offline previews. */
	public function plan(array $source, array $destination, array $base): array
	{
		$paths = $source + $destination;
		ksort($paths, SORT_STRING);
		$blocked = [];
		$seen = [];
		foreach ($paths as $row) {
			$path = $row['path'];
			SyncPath::validate($path);
			$key = function_exists('mb_strtolower') ? mb_strtolower($path, 'UTF-8') : strtolower($path);
			if (isset($seen[$key]) && $seen[$key] !== $path) {
				$blocked[$path] = $blocked[$seen[$key]] = 'Case-only rename or name collision';
			}
			$seen[$key] = $path;
			if (isset($source[$path], $destination[$path]) && $source[$path]['type'] !== $destination[$path]['type']) {
				$blocked[$path] = 'File and directory occupy the same path';
			}
		}
		$this->blockChildren($paths, $blocked);
		[$renames, $afterCopy] = RenameDetector::detect($source, $destination, $base, $blocked, $this->force);
		$oldNames = array_flip($renames);
		$plan = $removeEdited = $removeDirs = [];
		foreach ($paths as $row) {
			$path = $row['path'];
			$s = $source[$path] ?? null;
			$d = $destination[$path] ?? null;
			if (isset($blocked[$path])) {
				$action = ['action' => 'warning', 'reason' => $blocked[$path]];
			} elseif (isset($renames[$path])) {
				$action = ['action' => 'rename', 'from' => $renames[$path]];
			} elseif (isset($oldNames[$path])) {
				continue;
			} elseif (isset($afterCopy[$path])) {
				$removeEdited[] = ['action' => 'delete', 'path' => $path, 'afterCopy' => $afterCopy[$path]];
				continue;
			} elseif ($row['type'] === 'directory') {
				if (!$s && $this->force) {
					$removeDirs[] = ['action' => 'rmdir', 'path' => $path];
					continue;
				}
				$action = ['action' => !$s ? 'keep' : (!$d ? 'mkdir' : 'same')];
			} else {
				$action = $this->file($s, $d, $base[$path]['sha256'] ?? null);
			}
			$plan[] = $action + ['path' => $path];
		}
		return array_merge($plan, $removeEdited, array_reverse($removeDirs));
	}

	private function blockChildren(array $paths, array &$blocked): void
	{
		foreach ($paths as $row) {
			$path = $row['path'];
			for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
				if (isset($blocked[$dir])) {
					$blocked[$path] = $blocked[$dir];
					break;
				}
			}
		}
	}

	private function file(?array $s, ?array $d, ?string $base): array
	{
		if (!$s) {
			if ($this->force) {
				return ['action' => 'delete'];
			}
			if ($base !== null && $base !== $d['sha256']) {
				return ['action' => 'conflict', 'reason' => 'Deleted at source and changed at destination'];
			}
			return ['action' => 'keep', 'reason' => 'Destination only'];
		}
		if (!$d) {
			if ($this->force || $base === null) {
				return ['action' => 'copy'];
			}
			return ['action' => 'conflict', 'reason' => 'Deleted at destination'];
		}
		if ($s['sha256'] === $d['sha256']) {
			return ['action' => 'same'];
		}
		if ($this->force || $base === $d['sha256'] || ($base === null && $s['mtime'] > $d['mtime'])) {
			return ['action' => 'replace'];
		}
		$reason = match (true) {
			$base === $s['sha256'] => 'Destination changed',
			$base !== null => 'Both files changed',
			$s['mtime'] === $d['mtime'] => 'Equal timestamps with different contents',
			default => 'Destination is newer',
		};
		return ['action' => 'conflict', 'reason' => $reason];
	}
}
