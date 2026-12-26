<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class SyncExecutor
{
	private readonly LocalFiles|RemoteNode $source;
	private readonly LocalFiles|RemoteNode $destination;

	public function __construct(
		private readonly SyncNode $from, private readonly SyncNode $to, bool $followLinks, private readonly string $cache
	) {
		$this->source = $from->remote ?? new LocalFiles($from->root, $followLinks);
		$this->destination = $to->remote ?? new LocalFiles($to->root);
	}

	public function apply(array $step, array $source, array $destination, ?callable $progress): array
	{
		$path = $step['path'];
		$entry = $source[$path] ?? null;
		$expected = $destination[$step['from'] ?? $path]['sha256'] ?? null;
		clearstatcache(true);
		foreach ([$this->from, $this->to] as $node) {
			if ($node->root && !is_file("$node->root/.pdfmgr/index.sqlite")) {
				throw new RuntimeException('Index no longer accessible. Check the node connections.');
			}
		}
		if (!in_array($step['action'], ['copy', 'replace'], true)) {
			$this->source->check($step, $entry);
			return $this->destination->apply($step, $expected, null);
		}

		// Relay only changed files between servers. A failed second leg can reuse the first.
		$relay = $this->from->remote && $this->to->remote;
		if ($this->from->remote) {
			$dir = $relay ? $this->cache . '/relay-' . substr(hash('sha256', $this->from->name . '|' . $this->to->name), 0, 16)
				: $this->to->root . '/.pdfmgr/transfers';
			$transfer = (new RemoteTransfer($this->from->remote))->download($dir, $entry, $relay ? null : $progress);
			$input = $transfer['stage'];
		} else {
			$input = $this->source->source($path);
		}
		if ($this->to->remote) {
			$transfer = (new RemoteTransfer($this->to->remote))->upload($input, $entry, $progress);
			$result = $this->destination->apply($step, $expected, $entry);
			if ($relay) {
				@unlink($input);
			}
		} else {
			$transfer ??= (new ResumableTransfer($this->to->root))->stage($input, $entry, $progress);
			$result = $this->destination->apply($step, $expected, $transfer['stage']);
			unset($transfer['stage']);
		}
		return $result + ['bytes' => $entry['size'] - $transfer['resumed']] + $transfer;
	}
}
