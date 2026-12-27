<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use RuntimeException;

/** Build one self-contained endpoint. The FTP login and cleartext token stay on the client. */
final class HelperPackage
{
	public readonly string $code;
	public readonly string $version;

	public function __construct(public readonly string $name, array $node, array $filters)
	{
		$helper = $node['helper'] ?? null;
		if (!is_object($helper) || !is_string($helper->token ?? null) || strlen($helper->token) < 32
			|| preg_match('/[\x00-\x20]/', $helper->token)) {
			throw new InvalidArgumentException("Configure nodes.$name.helper with a private token of at least 32 characters.");
		}
		$url = is_string($helper->url ?? null) ? parse_url($helper->url) : false;
		if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user'])
			|| isset($url['query']) || isset($url['fragment']) || !is_string($helper->path ?? null)
			|| !preg_match('~(?:^|/)pdfmgr[-_a-zA-Z0-9]*\.php$~D', $helper->path)
			|| basename($url['path'] ?? '') !== basename($helper->path) || !is_string($helper->privateDir ?? null)) {
			throw new InvalidArgumentException("Check nodes.$name.helper URL, PHP path and privateDir.");
		}
		$paths = [$node['rootDir'], $helper->privateDir, $helper->path];
		foreach ($paths as $path) {
			SyncPath::validate($path);
			foreach ($paths as $other) {
				if ($other !== $path && str_starts_with(strtolower($other), strtolower($path) . '/')) {
					throw new InvalidArgumentException('Remote helper, private storage and collection must be separate.');
				}
			}
		}
		if (count(array_unique(array_map('strtolower', $paths))) !== 3) {
			throw new InvalidArgumentException('Remote paths must be distinct.');
		}
		$settings = [
			'name' => $name, 'root' => $node['rootDir'], 'private' => $helper->privateDir,
			'path' => $helper->path, 'tokenHash' => hash('sha256', $helper->token),
			'filters' => $filters, 'nodeFilters' => array_intersect_key($node, ['ignore' => true, 'include' => true]),
			'verifyPublished' => $node['verify_remote_contents'] ?? true,
			'leaseSeconds' => max(300, 3 * ($node['timeout'] ?? 60)),
		];
		$code = "<?php\n// pdfmgr managed helper\ndeclare(strict_types=1);\n";
		foreach (['PathFilter', 'CollectionScanner', 'IndexBuilder', 'IndexDatabase', 'IndexStore', 'ScanCheckpoint',
			'SyncPath', 'BackupStore', 'LocalFiles', 'RemoteCollection', 'HelperService'] as $class) {
			$source = @file_get_contents(__DIR__ . "/$class.php");
			if (!$source || !str_starts_with($source, '<?php')) {
				throw new RuntimeException("Cannot package $class.");
			}
			$code .= str_replace('declare(strict_types=1);', '', substr($source, 5)) . "\n";
		}
		$code = str_replace("\r\n", "\n", $code);
		$code .= 'HelperService::serve(' . var_export($settings, true);
		$this->version = hash('sha256', $code);
		$this->code = $code . ", '$this->version');\n";
	}

	public function save(string $cache, string $node, string $filename): string
	{
		foreach ([$cache, "$cache/helpers", "$cache/helpers/$node"] as $dir) {
			IndexStore::directory($dir);
		}
		$path = "$cache/helpers/$node/$filename";
		IndexStore::checkFile($path);
		if (@file_put_contents($path, $this->code, LOCK_EX) !== strlen($this->code)) {
			throw new RuntimeException('Cannot write local helper package.');
		}
		return $path;
	}
}
