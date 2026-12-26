<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** The same guarded filesystem operations run on a workstation or on the hosting server. */
final class LocalFiles
{
	private readonly SyncPath $reader;
	private readonly SyncPath $writer;
	private ?BackupStore $backups = null;

	public function __construct(
		private readonly string $root, bool $followLinks = false,
		private readonly ?string $private = null, private readonly ?string $batch = null
	) {
		$this->reader = new SyncPath($root, $followLinks);
		$this->writer = new SyncPath($root);
	}

	public function source(string $path): string
	{
		$file = $this->reader->resolve($path);
		if (!is_file($file)) {
			throw new RuntimeException('Source file is no longer available.');
		}
		return $file;
	}

	public function check(array $step, ?array $source): void
	{
		$path = $step['path'];
		switch ($step['action']) {
			case 'mkdir':
				if (!is_dir($this->reader->resolve($path))) {
					throw new RuntimeException('Source directory disappeared.');
				}
				break;
			case 'rename':
				$this->reader->requireAbsent($step['from']);
				$this->reader->verify($path, $source['sha256']);
				break;
			case 'delete':
			case 'rmdir':
				$this->reader->requireAbsent($path);
				break;
			default:
				throw new RuntimeException('Unexpected source check.');
		}
	}

	public function apply(array $step, ?string $expected, ?string $stage = null): array
	{
		$path = $step['path'];
		switch ($step['action']) {
			case 'mkdir':
				IndexStore::directory($this->writer->resolve($path, true));
				break;
			case 'rmdir':
				$folder = $this->writer->resolve($path);
				$children = @scandir($folder);
				if ($children !== false && array_diff($children, ['.', '..'])) {
					return ['result' => 'skipped', 'reason' => 'Directory still contains protected or unprocessed entries'];
				}
				if (!@rmdir($folder)) {
					throw new RuntimeException('Cannot remove empty directory.');
				}
				break;
			case 'rename':
				if (dirname($step['from']) !== dirname($path)) {
					throw new RuntimeException('Manual review required for a folder move.');
				}
				$current = $this->writer->verify($step['from'], $expected);
				$next = $this->writer->resolve($path);
				$this->writer->requireAbsent($path);
				if (!@rename($current, $next)) {
					throw new RuntimeException('Cannot rename the destination file.');
				}
				break;
			case 'delete':
			case 'replace':
				$this->backups ??= new BackupStore($this->root, $this->private, $this->batch);
				$file = $this->writer->resolve($path);
				$backup = $step['action'] === 'delete'
					? $this->backups->delete($file, $expected)
					: $this->backups->publishReplacement($file, $stage, $expected);
				return ['result' => 'applied', 'backup' => $backup];
			case 'copy':
				$target = $this->writer->resolve($path, true);
				$this->writer->requireAbsent($path);
				if (!@rename($stage, $target)) {
					throw new RuntimeException('Cannot publish verified file.');
				}
				break;
			default:
				throw new RuntimeException('Unknown sync operation.');
		}
		return ['result' => 'applied'];
	}
}
