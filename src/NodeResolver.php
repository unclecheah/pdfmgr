<?php
declare(strict_types=1);

namespace PdfMgr;

final class NodeResolver
{
	public function __construct(private readonly string $hostname) {}

	/** Return display-safe fields only. Resolving a path never probes the network. */
	public function resolve(string $name, array $node): array
	{
		$summary = ['name' => $name, 'type' => $node['type']];
		if ($node['type'] !== 'local') {
			return $summary + [
				'via' => 'remote',
				'path' => $node['rootDir'],
				'host' => $node['host'],
				'port' => $node['port'] ?? 21,
			];
		}

		$network = $node['networkDir'] ?? null;
		$owner = $node['hostname'] ?? '';
		if ($owner === '' && $network !== null) {
			$path = str_replace('\\', '/', $network);
			if (str_starts_with($path, '//')) {
				$owner = explode('/', substr($path, 2))[0];
			}
		}

		$match = $owner !== '' && strcasecmp($this->hostname, $owner) === 0;
		$via = $network !== null && !$match ? 'networkDir' : 'rootDir';
		$result = $summary + ['via' => $via, 'path' => $node[$via]];
		if ($owner !== '' && !$match && $network === null) {
			$result['warning'] = 'Host mismatch and no networkDir. Check the local path before use.';
		}
		return $result;
	}
}
