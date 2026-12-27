<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;
use Throwable;

/** Entrypoint of the generated, single-node PHP endpoint. Paths are fixed at build time. */
final class HelperService
{
	private readonly string $root;
	private readonly string $storage;
	private readonly string $metadata;
	private readonly IndexStore $store;

	public static function serve(array $config, string $version): void
	{
		ini_set('display_errors', '0');
		header('Cache-Control: no-store');
		header('Content-Type: application/json');
		// A staging or rollback copy must never serve requests as the active endpoint.
		if (basename(__FILE__) !== basename($config['path'])
			|| empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' || $_SERVER['REQUEST_METHOD'] !== 'POST'
			|| !hash_equals($config['tokenHash'], hash('sha256', $_SERVER['HTTP_X_PDFMGR_TOKEN'] ?? ''))) {
			http_response_code(403);
			return;
		}
		try {
			$request = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
			$id = $request['session'] ?? '';
			if (!preg_match('/^[a-f0-9]{48}$/D', $id)) {
				throw new RuntimeException('Invalid session.');
			}
			if ($request['action'] === 'hello') {
				$result = ['version' => $version, 'name' => $config['name']];
			} elseif ($request['version'] !== $version) {
				throw new RuntimeException('Helper changed during this operation.');
			} else {
				$service = new self($config);
				$result = $service->dispatch($request['action'], $request['args'], $id);
			}
			echo json_encode(['service' => 'pdfmgr', 'result' => $result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		} catch (Throwable $error) {
			$message = $error instanceof RuntimeException ? $error->getMessage() : 'Invalid request or server configuration.';
			echo json_encode(['service' => 'pdfmgr', 'error' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
		}
	}

	private function __construct(private readonly array $config)
	{
		if (!extension_loaded('pdo_sqlite')) {
			throw new RuntimeException('Enable pdo_sqlite in the hosting PHP runtime.');
		}
		$account = dirname(__FILE__, count(explode('/', $config['path'])));
		$doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
		$root = realpath($account . '/' . $config['root']);
		$private = $account . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $config['private']);
		if (!$doc || !$root || !is_dir($root) || realpath($account . '/' . $config['path']) !== __FILE__
			|| BackupStore::relativePath($root, __FILE__) !== null || BackupStore::relativePath($doc, $private) !== null
			|| BackupStore::relativePath($root, $private) !== null || BackupStore::relativePath($private, $root) !== null) {
			throw new RuntimeException('Check the FTP account layout. Keep private storage outside the site and collection.');
		}
		$current = $account;
		foreach (explode('/', $config['private']) as $part) {
			$current .= DIRECTORY_SEPARATOR . $part;
			IndexStore::directory($current);
		}
		$this->root = $root;
		$this->storage = $private;
		$this->metadata = $private . '/.pdfmgr';
		$this->store = new IndexStore($private, $private . '/cache', $config['name']);
	}

	private function dispatch(string $action, array $args, string $id): array
	{
		// A short file lock serializes requests. The renewable lease spans HTTP and FTP operations.
		$lock = $this->store->lock();
		$lease = $this->metadata . '/lease';
		$checkpoint = $this->metadata . '/scan.json';
		IndexStore::checkFile($lease);
		IndexStore::checkFile($checkpoint);
		$state = is_file($lease) ? json_decode(file_get_contents($lease), true) : null;
		$active = ($state['expires'] ?? 0) > time();
		if ($action === 'acquire') {
			if ($active && $state['id'] !== $id) {
				throw new RuntimeException('Another command holds this node lease. Retry after it finishes or expires.');
			}
			$state = ['id' => $id, 'batch' => date('Ymd-His') . '-' . substr($id, 0, 12),
				'init' => ($args['init'] ?? false) === true, 'root' => $this->root];
		} elseif (!$active || $state['id'] !== $id) {
			throw new RuntimeException('Node lease expired. Retry the command.');
		}
		if ($action === 'release') {
			@unlink($checkpoint);
			if (!@unlink($lease)) {
				throw new RuntimeException('Cannot release lease.');
			}
			return [];
		}
		if (($state['root'] ?? null) !== $this->root) {
			throw new RuntimeException('Collection root changed during the operation. Retry the command.');
		}
		$init = $state['init'] && ($action === 'acquire' || ($action === 'scan' && $args['init'] === true));
		$collection = new RemoteCollection($this->storage, $this->config['name'], $this->root, $init);
		if ($action === 'acquire') {
			@unlink($checkpoint);
		}
		$state['expires'] = time() + $this->config['leaseSeconds'];
		$data = json_encode($state, JSON_THROW_ON_ERROR);
		if (@file_put_contents($lease, $data, LOCK_EX) !== strlen($data)) {
			throw new RuntimeException('Cannot store node lease.');
		}
		if ($action === 'acquire') {
			return ['root' => str_replace(DIRECTORY_SEPARATOR, '/', $this->root)];
		}
		if ($action === 'scan') {
			return $this->scan($args, $checkpoint, $collection);
		}
		if ($action === 'history') {
			return $this->history($args);
		}
		if (!is_file($this->metadata . '/index.sqlite')) {
			throw new RuntimeException('No current index.');
		}
		$files = new LocalFiles($this->root, $this->config['filters']['followLinks'], $this->storage, $state['batch']);
		$step = $args['step'];
		$path = $step['path'];
		SyncPath::validate($path);
		$source = $args['source'] ?? null;
		if ($action === 'check') {
			$files->check($step, $source);
			return [];
		}
		if ($action === 'download') {
			$file = $files->source($path);
			$length = $args['offset'] ?? 0;
			if (filesize($file) !== $source['size'] || hash_file('sha256', $file) !== $source['sha256']) {
				throw new RuntimeException('Source changed since indexing. Run update --full.');
			}
			$input = fopen($file, 'rb');
			$hash = hash_init('sha256');
			if ($length > 0 && hash_update_stream($hash, $input, $length) !== $length) {
				throw new RuntimeException('Invalid partial length.');
			}
			return ['prefix' => hash_final($hash)];
		}
		$stage = null;
		if (in_array($step['action'], ['copy', 'replace'], true)) {
			$dir = $this->storage . '/incoming';
			IndexStore::directory($dir);
			$key = hash('sha256', $path . "\0" . $source['sha256']) . '.part';
			$stage = "$dir/$key";
			IndexStore::checkFile($stage);
			if ($action === 'partial') {
				return ['size' => is_file($stage) ? filesize($stage) : 0,
					'hash' => is_file($stage) ? hash_file('sha256', $stage) : null];
			}
			if (!is_file($stage) || filesize($stage) !== $source['size']
				|| hash_file('sha256', $stage) !== $source['sha256'] || !touch($stage, $source['mtime'])) {
				throw new RuntimeException('Upload did not pass verification.');
			}
		}
		if ($action !== 'apply') {
			throw new RuntimeException('Unknown helper action.');
		}
		$result = $files->apply($step, $args['expected'] ?? null, $stage);
		if ($stage && $this->config['verifyPublished'] && @hash_file('sha256', $files->source($path)) !== $source['sha256']) {
			throw new RuntimeException('Published file failed SHA-256 verification. Review the destination before retrying.');
		}
		if (isset($result['backup'])) {
			$result['backup'] = $this->config['private'] . '/' . BackupStore::relativePath($this->storage, $result['backup']);
		}
		return $result;
	}

	private function scan(array $args, string $checkpoint, RemoteCollection $collection): array
	{
		$options = $this->config['filters'];
		$filter = new PathFilter($options, $this->config['nodeFilters']);
		$scanner = new CollectionScanner($this->root, $filter, $options['followLinks']);
		$builder = new IndexBuilder($scanner, new ScanCheckpoint($checkpoint, $args['resume']));
		try {
			[$summary, $entries] = $this->store->refreshLocked($builder, $args['init'], $args['full'],
				$args['verbose'], null, array_fill_keys($args['invalidate'], true), $collection);
		} catch (ScanPending) {
			return ['pending' => true];
		}
		@unlink($checkpoint);
		unset($summary['cache']);
		$summary['index'] = $this->config['private'] . '/.pdfmgr/index.sqlite';
		if ($collection->changed) {
			$summary['archive'] = $this->config['private'] . '/.pdfmgr/archive/' . $collection->generation;
			$summary['warning'] = 'Collection root changed. Previous metadata archived at ' . $summary['archive']
				. '. Sync history reset for this node. Preview before executing.';
		}
		return ['summary' => $summary, 'entries' => $entries];
	}

	private function history(array $args): array
	{
		$peer = $args['peer'];
		if (!preg_match('/^[\pL\pN_][\pL\pN_.-]*(?<!\.)$/uD', $peer)) {
			throw new RuntimeException('Invalid peer.');
		}
		$folder = $this->metadata . '/history';
		$generation = $args['generation'] ?? '';
		if ($generation !== '') {
			if (!preg_match('/^[a-f0-9]{24}$/D', $generation)) {
				throw new RuntimeException('Invalid history generation.');
			}
			if (isset($args['data']) || file_exists($folder)) {
				IndexStore::directory($folder);
			}
			$folder .= '/' . $generation;
		}
		$file = "$folder/$peer.sqlite";
		if (isset($args['data']) || file_exists($folder)) {
			IndexStore::directory($folder);
		}
		IndexStore::checkFile($file);
		if (!isset($args['data'])) {
			return is_file($file) ? ['data' => base64_encode(file_get_contents($file)), 'digest' => hash_file('sha256', $file)] : [];
		}
		$temp = $folder . '/.' . bin2hex(random_bytes(10)) . '.tmp';
		try {
			$bytes = base64_decode($args['data'], true);
			if (!$bytes || hash('sha256', $bytes) !== $args['digest'] || file_put_contents($temp, $bytes) !== strlen($bytes)) {
				throw new RuntimeException('Incomplete history upload.');
			}
			$names = [$this->config['name'], $peer];
			sort($names, SORT_STRING);
			IndexDatabase::files($temp, implode('|', $names));
			if (!@rename($temp, $file)) {
				throw new RuntimeException('Cannot publish pair history.');
			}
			return [];
		} finally {
			@unlink($temp);
		}
	}
}
