<?php
declare(strict_types=1);

namespace PdfMgr;

use Generator;
use InvalidArgumentException;
use RuntimeException;

final class PdfTarget
{
	private function __construct(
		public readonly string $root,
		private readonly string $path,
		private readonly array $node,
		public readonly ?string $warning
	) {}

	public static function resolve(string $target, Config $config, string $host): self
	{
		$resolver = new NodeResolver($host);
		$node = $config->nodes[$target] ?? null;
		if ($node !== null) {
			if ($node['type'] !== 'local') {
				throw new InvalidArgumentException('FPDI supports local and mounted SMB nodes only.');
			}
			$resolved = $resolver->resolve($target, $node);
			$root = self::path($resolved['path']);
			if (!is_dir($root)) {
				throw new RuntimeException('The configured PDF collection must be a directory.');
			}
			return new self($root, $root, $node, $resolved['warning'] ?? null);
		}
		$path = self::path($target);
		if (!is_dir($path) && (!is_file($path) || strcasecmp(pathinfo($path, PATHINFO_EXTENSION), 'pdf') !== 0)) {
			throw new InvalidArgumentException('Specify a node, directory or individual PDF file.');
		}

		// Direct paths inside a collection retain its root-relative filters and backup layout.
		$best = null;
		foreach ($config->nodes as $name => $settings) {
			if ($settings['type'] !== 'local') {
				continue;
			}
			$resolved = $resolver->resolve((string) $name, $settings);
			$root = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolved['path']);
			if (preg_match('~^(?:[A-Za-z]:)?[\\\\/]~', $root) && BackupStore::relativePath($root, $path) === null) {
				continue;
			}
			$root = realpath($root);
			if ($root && BackupStore::relativePath($root, $path) !== null && (!$best || strlen($root) > strlen($best->root))) {
				$best = new self($root, $path, $settings, $resolved['warning'] ?? null);
			}
		}
		return $best ?? new self(is_dir($path) ? $path : dirname($path), $path, [], null);
	}

	private static function path(string $path): string
	{
		if (str_contains($path, '://')) {
			throw new InvalidArgumentException('Use a local or mounted SMB path.');
		}
		$real = realpath($path);
		if ($real === false) {
			throw new InvalidArgumentException("Unknown node or unavailable PDF path: $path");
		}
		foreach ([$path, $real] as $part) {
			if (preg_match('~(?:^|[\\\\/])\.pdfmgr(?:[\\\\/]|$)~i', $part)) {
				throw new InvalidArgumentException('Application metadata and backups are excluded from PDF processing.');
			}
		}
		return $real;
	}

	public function files(array $filters): Generator
	{
		$relative = BackupStore::relativePath($this->root, $this->path);
		if (is_file($this->path)) {
			yield $relative => $this->path;
			return;
		}
		$scanner = new CollectionScanner($this->root, new PathFilter($filters, $this->node), $filters['followLinks']);
		$seen = [];
		foreach ($scanner->entries($relative) as $entry) {
			if ($entry['type'] !== 'file' || !str_ends_with(strtolower($entry['path']), '.pdf')) {
				continue;
			}
			$path = $entry['absolute'];
			if (!isset($seen[$path])) {
				$seen[$path] = true;
				yield $entry['path'] => $path;
			}
		}
	}
}
