<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** Both directions share a single snapshot of files last known to agree. */
final class PairHistory
{
	private readonly string $pair;
	private readonly string $local;
	private array $peers = [];
	private array $remote = [];

	public function __construct(SyncNode $a, SyncNode $b, string $cache)
	{
		$names = [$a->name, $b->name];
		sort($names, SORT_STRING);
		$this->pair = implode('|', $names);
		$this->local = "$cache/history/" . hash('sha256', $this->pair) . '.sqlite';
		foreach ([[$a, $b], [$b, $a]] as [$node, $peer]) {
			if ($node->remote) {
				$this->remote[] = [$node->remote->helper, $peer->name];
			} elseif ($node->root !== null) {
				$this->peers[] = "$node->root/.pdfmgr/history/$peer->name.sqlite";
			}
		}
	}

	public function load(): array
	{
		if (!$this->peers && !$this->remote) {
			return is_file($this->local) ? IndexDatabase::files($this->local, $this->pair) : [];
		}
		$copies = [];
		foreach ($this->remote as [$helper, $peer]) {
			$response = $helper->request('history', compact('peer'));
			if ($response === []) {
				continue;
			}
			$bytes = base64_decode($response['data'] ?? '', true);
			if (!$bytes || hash('sha256', $bytes) !== ($response['digest'] ?? null)) {
				throw new RuntimeException('Invalid remote history snapshot.');
			}
			$copies[$response['digest']] = ['bytes' => $bytes];
		}
		foreach ($this->peers as $path) {
			if (file_exists(dirname($path))) {
				IndexStore::directory(dirname($path));
			}
			IndexStore::checkFile($path);
			if (is_file($path)) {
				$digest = @hash_file('sha256', $path);
				if (!$digest) {
					throw new RuntimeException("Cannot read history $path.");
				}
				$copies[$digest] = $path;
			}
		}
		if (count($copies) > 1) {
			throw new RuntimeException('Pair histories disagree. Review the two .pdfmgr/history copies before syncing.');
		}
		if (!$copies) {
			// A previous configuration may have used these same node names.
			if (is_file($this->local) && !@unlink($this->local)) {
				throw new RuntimeException('Cannot invalidate stale cached history.');
			}
			return [];
		}
		IndexStore::directory(dirname($this->local));
		$temp = dirname($this->local) . '/.' . bin2hex(random_bytes(10)) . '.tmp';
		try {
			$copy = reset($copies);
			if (is_array($copy)) {
				if (@file_put_contents($temp, $copy['bytes']) !== strlen($copy['bytes'])) {
					throw new RuntimeException('Cannot cache remote history.');
				}
			} else {
				IndexStore::copySnapshot($copy, $temp);
			}
			$files = IndexDatabase::files($temp, $this->pair);
			$this->publish($temp, $this->local);
			return $files;
		} finally {
			@unlink($temp);
		}
	}

	public function prepare(): void
	{
		foreach ([$this->local, ...$this->peers] as $path) {
			IndexStore::directory(dirname($path));
			IndexStore::checkFile($path);
		}
	}

	public function save(array $files): void
	{
		IndexStore::directory(dirname($this->local));
		$suffix = '.' . bin2hex(random_bytes(10)) . '.tmp';
		$temp = dirname($this->local) . '/' . $suffix;
		$staged = [];
		try {
			IndexDatabase::write($temp, [
				'node' => $this->pair, 'generated_at' => gmdate('c'),
				'files' => count($files), 'directories' => 0, 'bytes' => array_sum(array_column($files, 'size')),
			], $files);
			foreach ($this->peers as $path) {
				IndexStore::directory(dirname($path));
				IndexStore::checkFile($path);
				$staged[$path] = $path . $suffix;
				IndexStore::copySnapshot($temp, $staged[$path]);
			}
			foreach ($this->remote as [$helper, $peer]) {
				$helper->request('history', ['peer' => $peer, 'data' => base64_encode(file_get_contents($temp)),
					'digest' => hash_file('sha256', $temp)]);
			}
			foreach ($staged as $path => $stage) {
				$this->publish($stage, $path);
			}
			$this->publish($temp, $this->local);
		} finally {
			foreach ([$temp, ...array_values($staged)] as $file) {
				@unlink($file);
			}
		}
	}

	private function publish(string $temp, string $path): void
	{
		if (!@rename($temp, $path)) {
			throw new RuntimeException("Cannot publish pair history $path.");
		}
	}
}
