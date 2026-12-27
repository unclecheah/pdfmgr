<?php
declare(strict_types=1);

namespace PdfMgr;

use PDO;
use RuntimeException;

/** SQLite is opened only on local storage. Shares receive complete, closed snapshots. */
final class IndexDatabase
{
	public static function write(string $file, array $summary, array $entries): void
	{
		$db = new PDO('sqlite:' . $file);
		$db->beginTransaction();
		$db->exec('PRAGMA user_version = 1');
		$db->exec('CREATE TABLE metadata (
			node TEXT PRIMARY KEY, generated_at TEXT NOT NULL,
			files INTEGER NOT NULL, directories INTEGER NOT NULL, bytes INTEGER NOT NULL,
			generation TEXT, remote_root TEXT
		)');
		$db->exec("CREATE TABLE entries (
			path TEXT PRIMARY KEY, type TEXT NOT NULL CHECK(type IN ('file','directory')),
			size INTEGER NOT NULL, mtime INTEGER NOT NULL, sha256 TEXT,
			CHECK ((type = 'directory' AND sha256 IS NULL) OR
				(type = 'file' AND sha256 IS NOT NULL AND length(sha256) = 64))
		) WITHOUT ROWID");
		$db->prepare('INSERT INTO metadata VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
			$summary['node'], $summary['generated_at'], $summary['files'], $summary['directories'], $summary['bytes'],
			$summary['generation'] ?? null, $summary['remote_root'] ?? null,
		]);
		$insert = $db->prepare('INSERT INTO entries (path, type, size, mtime, sha256)
			VALUES (:path, :type, :size, :mtime, :sha256)');
		foreach ($entries as $entry) {
			$insert->execute($entry);
		}
		$db->commit();
	}

	public static function summary(string $file, string $node): array
	{
		return self::open($file, $node)[1];
	}

	public static function files(string $file, string $node): array
	{
		return array_filter(self::entries($file, $node), static fn($row) => $row['type'] === 'file');
	}

	public static function entries(string $file, string $node, ?array &$summary = null): array
	{
		[$db, $metadata] = self::open($file, $node);
		$summary = $metadata;
		$entries = [];
		$files = 0;
		$query = $db->query('SELECT path, type, size, mtime, sha256 FROM entries');
		while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
			if ($row['type'] === 'file') {
				$files++;
			} elseif ($row['type'] !== 'directory') {
				throw new RuntimeException('Unexpected index entry type.');
			}
			if ($row['type'] === 'file' && !preg_match('/^[0-9a-f]{64}$/D', $row['sha256'] ?? '')) {
				throw new RuntimeException('Invalid file hash in index. Rebuild with init.');
			}
			$entries[$row['path']] = $row;
		}
		if ($files !== $metadata['files'] || count($entries) !== $files + $metadata['directories']) {
			throw new RuntimeException('Incomplete index. Rebuild with init.');
		}
		return $entries;
	}

	private static function open(string $file, string $node): array
	{
		$db = new PDO('sqlite:' . $file, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
		$db->exec('PRAGMA trusted_schema = OFF');
		if ($db->query('PRAGMA user_version')->fetchColumn() !== 1) {
			throw new RuntimeException('Unknown index format. Expected pdfmgr index version 1.');
		}
		// Older schema-1 snapshots omit the optional generation and remote_root fields.
		$metadata = $db->query('SELECT * FROM metadata')->fetch(PDO::FETCH_ASSOC);
		if (!$metadata || $metadata['node'] !== $node) {
			throw new RuntimeException("Index does not belong to $node. Check the configured root.");
		}
		return [$db, array_intersect_key($metadata, array_flip([
			'node', 'generated_at', 'files', 'directories', 'bytes', 'generation', 'remote_root',
		]))];
	}
}
