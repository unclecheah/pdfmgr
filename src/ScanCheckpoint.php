<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class ScanPending extends RuntimeException {}

/** Bound the work in a single hosting request without publishing an incomplete index. */
final class ScanCheckpoint
{
	private array $done = [];
	private int $bytes = 0;
	private readonly float $deadline;

	public function __construct(private readonly string $path, bool $resume)
	{
		$this->deadline = microtime(true) + 8;
		if ($resume) {
			$this->done = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		}
	}

	public function cached(array $entry): ?string
	{
		$old = $this->done[$entry['path']] ?? null;
		if ($old && $old[0] === $entry['size'] && $old[1] === $entry['mtime']) {
			return $old[2];
		}
		if ($this->bytes >= 67108864 || ($this->bytes > 0 && microtime(true) >= $this->deadline)) {
			$json = json_encode($this->done, JSON_THROW_ON_ERROR);
			if (file_put_contents($this->path, $json, LOCK_EX) !== strlen($json)) {
				throw new RuntimeException('Cannot checkpoint remote scan.');
			}
			throw new ScanPending();
		}
		return null;
	}

	public function record(array $entry): void
	{
		$row = [$entry['size'], $entry['mtime'], $entry['sha256']];
		if (($this->done[$entry['path']] ?? null) !== $row) {
			$this->bytes += $entry['size'];
			$this->done[$entry['path']] = $row;
		}
	}
}
