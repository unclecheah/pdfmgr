<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use RuntimeException;

final class IndexCommand
{
	public function __construct(private readonly string $app) {}

	public function execute(Arguments $args, Config $config, string $host): array
	{
		$name = $args->operands[0];
		$node = $config->nodes[$name] ?? null;
		if (!$node) {
			throw new InvalidArgumentException("Unknown node $name. Run php pdfmgr.php nodes.");
		}
		if ($node['type'] !== 'local') {
			$remote = new RemoteNode($name, $node, $config->filters, $this->app . '/cache');
			$verbose = isset($args->flags['-v']);
			$remote->acquire($args->command === 'init');
			try {
				[$stats] = $remote->scan($args->command === 'init', isset($args->flags['--full']), $verbose);
				return $this->format($stats, $verbose, $stats['warning'] ?? null);
			} finally {
				$remote->release();
			}
		}
		if (!extension_loaded('pdo_sqlite')) {
			throw new RuntimeException('Indexing requires the pdo_sqlite extension.');
		}
		$resolved = (new NodeResolver($host))->resolve($name, $node);
		$root = realpath($resolved['path']);
		if ($root === false || !is_dir($root)) {
			throw new RuntimeException("Cannot access $name at " . $resolved['path'] . '. Check the root and share connection.');
		}

		$filter = new PathFilter($config->filters, $node);
		$scanner = new CollectionScanner($root, $filter, $config->filters['followLinks']);
		$store = new IndexStore($root, $this->app . '/cache', $name);
		$verbose = isset($args->flags['-v']);
		$interactive = !isset($args->flags['-q']) && !isset($args->flags['--json']) && stream_isatty(STDERR);
		$last = 0.0;
		$progress = static function (int $done, int $total, int $files, int $bytes) use (&$last): void {
			if ($done === $total || microtime(true) - $last >= 0.2) {
				fprintf(STDERR, "\rIndexing %3d%%   %d files   %d bytes", $done * 100 / $total, $files, $bytes);
				$last = microtime(true);
			}
		};
		try {
			$stats = $store->refresh(new IndexBuilder($scanner), $args->command === 'init',
				isset($args->flags['--full']), $verbose, $interactive ? $progress : null);
		} finally {
			if ($last > 0) {
				fwrite(STDERR, PHP_EOL);
			}
		}
		$stats['via'] = $resolved['via'];
		return $this->format($stats, $verbose, $resolved['warning'] ?? null);
	}

	private function format(array $stats, bool $verbose, ?string $warning = null): array
	{
		$name = $stats['node'];
		$lines = [];
		if ($warning) {
			$stats['warning'] = $warning;
			$lines[] = 'WARNING: ' . $warning;
		}
		$lines[] = sprintf('%s (%s): %d files, %d directories, %d bytes',
			$name, $stats['mode'], $stats['files'], $stats['directories'], $stats['bytes']);
		$lines[] = sprintf('%d hashed, %d reused, %d added, %d changed, %d removed, %d links skipped',
			$stats['hashed'], $stats['reused'], $stats['added'], $stats['changed'], $stats['removed'], $stats['skippedLinks']);
		if ($verbose) {
			$lines[] = 'Index: ' . $stats['index'];
			$lines[] = 'Cache: ' . $stats['cache'];
			foreach ($stats['changes'] as [$action, $path]) {
				$lines[] = "$action  $path";
			}
		}
		return [$stats, implode(PHP_EOL, $lines)];
	}
}
