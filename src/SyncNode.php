<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use RuntimeException;

final class SyncNode
{
	public readonly PathFilter $filter;
	public readonly ?string $root;
	public readonly ?string $warning;
	public readonly ?RemoteNode $remote;
	public string $generation = '';
	private readonly ?string $remoteRoot;
	private readonly IndexStore $store;
	private readonly IndexBuilder $builder;

	public function __construct(
		public readonly string $name, Config $config, NodeResolver $resolver,
		private readonly string $cache, bool $cached
	) {
		$node = $config->nodes[$name] ?? null;
		if (!$node) {
			throw new InvalidArgumentException("Unknown node $name. Run php pdfmgr.php nodes.");
		}
		$this->remote = !$cached && $node['type'] !== 'local'
			? new RemoteNode($name, $node, $config->filters, $cache) : null;
		$this->remoteRoot = $node['type'] !== 'local' ? $node['rootDir'] : null;
		$this->filter = new PathFilter($config->filters, $node);
		$resolved = $resolver->resolve($name, $node);
		$this->warning = $resolved['warning'] ?? null;
		if ($cached || $this->remote) {
			$this->root = null;
			return;
		}
		$root = realpath($resolved['path']);
		if (!$root || !is_dir($root)) {
			throw new RuntimeException("Cannot access $name at " . $resolved['path'] . '.');
		}
		$this->root = $root;
		$this->store = new IndexStore($root, $cache, $name);
		$this->builder = new IndexBuilder(new CollectionScanner($root, $this->filter, $config->filters['followLinks']));
	}

	public function lock()
	{
		if ($this->remote) {
			$this->remote->acquire();
			return $this->remote;
		}
		return $this->store->lock();
	}

	public function snapshot(array $invalidate = []): array
	{
		if ($this->remote) {
			[$summary, $entries] = $this->remote->scan(null, invalidate: $invalidate);
			$this->generation = $summary['generation'] ?? '';
			return $entries;
		}
		if ($this->root === null) {
			$path = "$this->cache/$this->name.sqlite";
			if (!is_file($path)) {
				throw new RuntimeException("No cached index for $this->name. Run a live preview first.");
			}
			$entries = IndexDatabase::entries($path, $this->name, $summary);
			if (isset($summary['remote_root']) && $summary['remote_root'] !== $this->remoteRoot) {
				throw new RuntimeException("Cached root changed. Run php pdfmgr.php init $this->name.");
			}
			$this->generation = $summary['generation'] ?? '';
			return $entries;
		}
		[, $entries] = $this->store->refreshLocked($this->builder, null, invalidate: $invalidate);
		return array_column($entries, null, 'path');
	}
}
