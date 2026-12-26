<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class Logger
{
	public function __construct(private readonly string $directory) {}

	/** Record command metadata only. Never write raw arguments or node settings. */
	public function record(string $command, int $nodeCount, int $retentionDays, array $result = []): void
	{
		if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
			throw new RuntimeException('Cannot create the log directory.');
		}
		$today = gmdate('Y-m-d');
		$file = $this->directory . "/pdfmgr-$today.log";
		$record = [
			'time' => gmdate('c'),
			'command' => $command,
			'nodes' => $nodeCount,
		];
		if ($command === 'sync') {
			$record += array_intersect_key($result, array_flip([
				'source', 'destination', 'execute', 'force', 'cached', 'counts', 'applied', 'failed', 'bytes', 'resumed',
			]));
		}
		$line = json_encode($record, JSON_THROW_ON_ERROR) . PHP_EOL;
		if (is_link($file) || @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
			throw new RuntimeException('Cannot write the daily pdfmgr log.');
		}

		$cutoff = gmdate('Y-m-d', time() - (min($retentionDays, 365000) - 1) * 86400);
		foreach (new \DirectoryIterator($this->directory) as $entry) {
			if (!preg_match('/^pdfmgr-((\d{4})-(\d{2})-(\d{2}))\.log$/D', $entry->getFilename(), $match)) {
				continue;
			}
			if ($match[1] < $cutoff && checkdate((int) $match[3], (int) $match[4], (int) $match[2])
				&& !$entry->isLink() && $entry->isFile() && !@unlink($entry->getPathname())) {
				throw new RuntimeException('Cannot remove an expired pdfmgr log.');
			}
		}
	}
}
