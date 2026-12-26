<?php
declare(strict_types=1);

namespace PdfMgr;

final class Status
{
	public static function cache(Config $config, string $app): array
	{
		$rows = [];
		if (!extension_loaded('pdo_sqlite')) {
			return $rows;
		}
		foreach ($config->nodes as $name => $_) {
			$file = "$app/cache/$name.sqlite";
			if (is_file($file)) {
				try {
					$rows[] = IndexDatabase::summary($file, (string) $name);
				} catch (\RuntimeException) {
					$rows[] = ['node' => (string) $name, 'error' => 'Unreadable cache. Refresh the node index.'];
				}
			}
		}
		return $rows;
	}

	/** Check local prerequisites without invoking converters or connecting to nodes. */
	public static function inspect(Config $config, string $hostname, string $app): array
	{
		$info = [
			'host' => $hostname ?: 'unknown',
			'php' => PHP_VERSION,
			'nodes' => count($config->nodes),
			'logging' => $config->logging ? "enabled ($config->retentionDays days)" : 'disabled',
		];
		foreach (['pdo_sqlite', 'mbstring', 'ftp', 'curl', 'openssl'] as $extension) {
			$info[$extension] = extension_loaded($extension) ? 'available' : 'missing';
		}
		foreach (['fpdf' => '/fpdf/fpdf.php', 'fpdi' => '/fpdi/src/autoload.php'] as $library => $file) {
			$info[$library] = is_file($app . $file) ? 'present' : 'missing';
		}
		$info['qpdf'] = self::findExecutable(['qpdf']) ?? 'missing from PATH';
		$info['ghostscript'] = self::findExecutable(['gswin64c', 'gswin32c', 'gs']) ?? 'missing from PATH';
		return $info;
	}

	public static function findExecutable(array $names): ?string
	{
		foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
			$directory = trim($directory, '"');
			if ($directory === '' || preg_match('~^[\\\\/]{2}~', $directory)) {
				continue;
			}
			foreach ($names as $name) {
				$path = $directory . DIRECTORY_SEPARATOR . $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
				if (is_file($path) && is_executable($path)) {
					return $path;
				}
			}
		}
		return null;
	}
}
