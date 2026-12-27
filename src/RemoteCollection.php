<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** Bind one private directory to a node. Called under the server's index lock. */
final class RemoteCollection
{
	public readonly bool $changed;
	public readonly string $generation;
	private readonly string $identity;
	private readonly string $owner;
	private readonly string $journal;
	private readonly string $meta;

	public function __construct(
		private readonly string $storage, private readonly string $name, string $root, bool $init
	) {
		$this->meta = "$storage/.pdfmgr";
		$this->identity = "$this->meta/identity";
		$this->journal = "$this->meta/reset";
		$this->owner = hash('sha256', $name . "\0" . $root);
		IndexStore::checkFile($this->identity);
		IndexStore::checkFile($this->journal);
		$this->recover();
		if (!is_file($this->identity)) {
			if (file_exists("$this->meta/index.sqlite") || file_exists("$this->meta/history")) {
				throw new RuntimeException('Missing collection identity. Check the private directory.');
			}
			$this->writeIdentity($this->identity, '');
		}
		$raw = @file_get_contents($this->identity);
		if (is_string($raw) && preg_match('/^[a-f0-9]{64}$/D', $raw)) {
			// Legacy identities contain only a digest. Prove ownership before allowing a new root.
			if ($raw !== $this->owner) {
				$index = "$this->meta/index.sqlite";
				IndexStore::checkFile($index);
				if (!is_file($index)) {
					throw new RuntimeException('Cannot verify the previous node. Use a dedicated private directory.');
				}
				IndexDatabase::summary($index, $name);
			}
			$record = ['node' => $name, 'owner' => $raw, 'generation' => ''];
		} else {
			$record = json_decode((string) $raw, true);
		}
		if (($record['node'] ?? null) !== $name || !preg_match('/^[a-f0-9]{64}$/D', $record['owner'] ?? '')
			|| !self::validGeneration($record['generation'] ?? null)) {
			throw new RuntimeException('Invalid identity or different node. Use a dedicated private directory for each node.');
		}
		$this->changed = $record['owner'] !== $this->owner;
		if ($this->changed && !$init) {
			throw new RuntimeException("Collection root changed. Run php pdfmgr.php init $name before syncing.");
		}
		$this->generation = $this->changed ? gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) : $record['generation'];
	}

	private static function validGeneration(mixed $id): bool
	{
		return is_string($id) && ($id === '' || preg_match('/^\d{8}-\d{6}-[a-f0-9]{16}$/D', $id));
	}

	private function writeIdentity(string $path, string $generation): void
	{
		$data = json_encode(['node' => $this->name, 'owner' => $this->owner, 'generation' => $generation], JSON_THROW_ON_ERROR);
		if (@file_put_contents($path, $data, LOCK_EX) !== strlen($data)) {
			throw new RuntimeException('Cannot write the collection identity.');
		}
	}

	private function paths(): array
	{
		return [
			'index.sqlite' => "$this->meta/index.sqlite",
			'history' => "$this->meta/history",
			'cache.sqlite' => "$this->storage/cache/$this->name.sqlite",
			'incoming' => "$this->storage/incoming",
		];
	}

	/** The replacement database is complete before any active paths move. */
	public function archive(): void
	{
		IndexStore::directory("$this->meta/archive");
		$dir = "$this->meta/archive/$this->generation";
		if (!@mkdir($dir, 0700)) {
			throw new RuntimeException('Cannot create the collection archive.');
		}
		IndexStore::copySnapshot($this->identity, "$dir/identity");
		$this->writeIdentity("$dir/next", $this->generation);
		$missing = [];
		foreach ($this->paths() as $key => $path) {
			if (@lstat($path) === false) {
				$missing[] = $key;
			}
		}
		$journal = json_encode(['node' => $this->name, 'id' => $this->generation, 'missing' => $missing], JSON_THROW_ON_ERROR);
		if (@file_put_contents("$dir/reset", $journal) !== strlen($journal)
			|| !@rename("$dir/reset", $this->journal)) {
			throw new RuntimeException('Cannot prepare the collection archive.');
		}
		foreach ($this->paths() as $key => $path) {
			if (in_array($key, $missing, true)) {
				continue;
			}
			if ($key === 'history' || $key === 'incoming') {
				IndexStore::directory($path);
			} else {
				IndexStore::checkFile($path);
			}
			if (!@rename($path, "$dir/$key")) {
				throw new RuntimeException("Cannot archive $key. Check permissions.");
			}
		}
	}

	public function commit(): void
	{
		if (!@rename("$this->meta/archive/$this->generation/next", $this->identity)) {
			throw new RuntimeException('Cannot publish the new collection identity.');
		}
	}

	/** The final identity rename commits the reset. A later request can finish interrupted recovery. */
	public function recover(): void
	{
		if (!is_file($this->journal)) {
			return;
		}
		$record = json_decode((string) @file_get_contents($this->journal), true);
		$id = $record['id'] ?? null;
		if (!$id || !self::validGeneration($id) || ($record['node'] ?? null) !== $this->name
			|| !is_array($record['missing'] ?? null)) {
			throw new RuntimeException('Invalid root reset journal. Check the private directory.');
		}
		$dir = "$this->meta/archive/$id";
		if (!is_dir($dir)) {
			throw new RuntimeException("Missing root reset archive/$id. Check the private directory.");
		}
		IndexStore::directory("$this->meta/archive");
		IndexStore::directory($dir);
		IndexStore::checkFile("$dir/next");
		if (is_file("$dir/next")) {
			foreach ($this->paths() as $key => $path) {
				// An interrupted first publication can leave a new index where none existed.
				if (in_array($key, $record['missing'], true) && is_file($path)
					&& in_array($key, ['index.sqlite', 'cache.sqlite'], true)
					&& !@rename($path, "$dir/unpublished-$key")) {
					throw new RuntimeException("Cannot roll back $key. Check archive/$id.");
				}
				if (file_exists("$dir/$key") && !@rename("$dir/$key", $path)) {
					throw new RuntimeException("Cannot restore $key from archive/$id.");
				}
			}
		} else {
			$current = json_decode((string) @file_get_contents($this->identity), true);
			if (($current['generation'] ?? null) !== $id) {
				throw new RuntimeException("Cannot verify the completed reset. Check archive/$id.");
			}
		}
		if (!@unlink($this->journal)) {
			throw new RuntimeException('Cannot finish root reset recovery.');
		}
		if (is_file("$dir/next")) {
			@unlink("$dir/next");
			@unlink("$dir/identity");
			@rmdir($dir);
		}
	}
}
