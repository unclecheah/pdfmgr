<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class IndexBuilder
{
	public function __construct(private readonly CollectionScanner $scanner, private readonly ?ScanCheckpoint $checkpoint = null) {}

	public function build(string $node, array $previous, bool $full, bool $verbose, ?callable $progress): array
	{
		$entries = iterator_to_array($this->scanner->entries(), false);
		$total = count($entries);
		$stats = [
			'node' => $node, 'mode' => $full ? 'full' : 'incremental',
			'files' => 0, 'directories' => 0, 'bytes' => 0,
			'hashed' => 0, 'reused' => 0, 'added' => 0, 'changed' => 0,
			'skippedLinks' => $this->scanner->skippedLinks,
		];
		$changes = [];
		foreach ($entries as $i => &$entry) {
			$path = $entry['path'];
			$absolute = $entry['absolute'];
			unset($entry['absolute']);
			if ($entry['type'] === 'directory') {
				$stats['directories']++;
				$entry['sha256'] = null;
			} else {
				$old = $previous[$path] ?? null;
				unset($previous[$path]);
				$stats['files']++;
				$stats['bytes'] += $entry['size'];
				if (!$full && $old && $old['size'] === $entry['size'] && $old['mtime'] === $entry['mtime']) {
					$entry['sha256'] = $old['sha256'];
					$stats['reused']++;
				} else {
					$entry['sha256'] = $this->checkpoint?->cached($entry) ?? self::hashFile($absolute, $entry);
					$this->checkpoint?->record($entry);
					$stats['hashed']++;
				}
				if (!$old || $old['sha256'] !== $entry['sha256']) {
					$action = $old ? 'changed' : 'added';
					$stats[$action]++;
					if ($verbose) {
						$changes[] = [$action, $path];
					}
				}
			}
			if ($progress !== null) {
				$progress($i + 1, $total, $stats['files'], $stats['bytes']);
			}
		}
		unset($entry);
		$stats['removed'] = count($previous);
		if ($verbose) {
			foreach ($previous as $old) {
				$changes[] = ['removed', $old['path']];
			}
			$stats['changes'] = $changes;
		}
		$stats['generated_at'] = gmdate('c');
		return [$stats, $entries];
	}

	private static function hashFile(string $absolute, array $entry): string
	{
		$stream = @fopen($absolute, 'rb');
		if (!$stream) {
			throw new RuntimeException('Cannot open ' . $entry['path'] . '. Index unchanged.');
		}
		try {
			$ctx = hash_init('sha256');
			$count = @hash_update_stream($ctx, $stream);
			$stat = @fstat($stream);
			if ($count !== $entry['size'] || !feof($stream) || !$stat
				|| $stat['size'] !== $entry['size'] || $stat['mtime'] !== $entry['mtime']) {
				throw new RuntimeException('File changed or could not be fully read: ' . $entry['path'] . '. Retry indexing.');
			}
			return hash_final($ctx);
		} finally {
			fclose($stream);
		}
	}
}
