<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use JsonException;
use stdClass;

final class Config
{
	private function __construct(
		public readonly array $nodes,
		public readonly bool $logging,
		public readonly int $retentionDays,
		public readonly array $filters
	) {}

	public static function standalone(): self
	{
		return new self([], true, 30, ['caseSensitive' => false, 'followLinks' => false, 'include' => [], 'ignore' => []]);
	}

	public static function load(string $path): self
	{
		if (str_contains($path, '://') || !is_file($path)) {
			throw new InvalidArgumentException('Configuration missing or unreadable. Copy config.example.json to config.json and edit it, or use --config <path>.');
		}
		$text = @file_get_contents($path);
		if ($text === false) {
			throw new InvalidArgumentException('Cannot read the configuration file.');
		}
		try {
			$json = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $text), false, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException $error) {
			throw new InvalidArgumentException('Invalid configuration JSON. ' . $error->getMessage());
		}
		if (!$json instanceof stdClass || ($json->version ?? null) !== 1) {
			throw new InvalidArgumentException('Expected a JSON object with version 1.');
		}
		if (!(($json->nodes ?? null) instanceof stdClass) || !(array) $json->nodes) {
			throw new InvalidArgumentException('Define a non-empty nodes object.');
		}

		$log = property_exists($json, 'logging') ? $json->logging : new stdClass();
		if (!$log instanceof stdClass) {
			throw new InvalidArgumentException('logging must be an object.');
		}
		self::checkTypes((array) $log, 'logging.', ['enabled'], ['retentionDays']);
		self::checkTypes((array) $json, '', ['caseSensitive', 'followLinks']);
		self::patterns((array) $json, '');
		$nodes = $seen = [];
		foreach ($json->nodes as $name => $node) {
			// Node names also become Windows cache and history filenames.
			if (!$node instanceof stdClass || !preg_match('/^[\pL\pN_][\pL\pN_.-]*(?<!\.)$/uD', $name)
				|| preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/i', $name)) {
				throw new InvalidArgumentException('Each node needs a valid filename-safe name and a settings object.');
			}
			$key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
			if (isset($seen[$key])) {
				throw new InvalidArgumentException('Node names must be unique regardless of case.');
			}
			$seen[$key] = true;
			self::validateNode($name, (array) $node);
			$nodes[$name] = (array) $node;
		}

		return new self($nodes, $log->enabled ?? true, $log->retentionDays ?? 30, [
			'caseSensitive' => $json->caseSensitive ?? false,
			'followLinks' => $json->followLinks ?? false,
			'include' => $json->include ?? [],
			'ignore' => $json->ignore ?? [],
		]);
	}

	private static function validateNode(string $name, array $node): void
	{
		$prefix = "nodes.$name.";
		$type = $node['type'] ?? null;
		if (!in_array($type, ['local', 'ftp', 'ftps'], true)) {
			throw new InvalidArgumentException($prefix . 'type must be local, ftp or ftps.');
		}
		self::patterns($node, $prefix);
		$required = ['rootDir'];
		if ($type !== 'local') {
			$required[] = 'host';
			$required[] = 'username';
			if (!is_string($node['password'] ?? null)) {
				throw new InvalidArgumentException($prefix . 'password must be a string.');
			}
			self::checkTypes($node, $prefix, ['verify_certificate', 'verify_remote_contents'], ['port', 'timeout']);
			if (array_key_exists('ftpsTlsVersion', $node) && !in_array($node['ftpsTlsVersion'], ['auto', '1.2'], true)) {
				throw new InvalidArgumentException($prefix . 'ftpsTlsVersion must be "auto" or "1.2".');
			}
			if (array_key_exists('helper', $node)) {
				if (!$node['helper'] instanceof stdClass) {
					throw new InvalidArgumentException($prefix . 'helper must be an object.');
				}
				self::checkTypes((array) $node['helper'], $prefix . 'helper.', ['autoDeploy']);
			}
			if (array_key_exists('caFile', $node) && (!is_string($node['caFile']) || trim($node['caFile']) === '')) {
				throw new InvalidArgumentException($prefix . 'caFile must be a certificate bundle path.');
			}
			if (array_key_exists('tlsServerName', $node) && (!is_string($node['tlsServerName'])
				|| !filter_var($node['tlsServerName'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
				|| !filter_var($node['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
				throw new InvalidArgumentException($prefix . 'tlsServerName and host must be valid hostnames.');
			}
			if (($node['port'] ?? 21) > 65535) {
				throw new InvalidArgumentException($prefix . 'port exceeds 65535.');
			}
		}
		foreach ([...$required, 'hostname', 'networkDir'] as $field) {
			if (!array_key_exists($field, $node) && !in_array($field, $required, true)) {
				continue;
			}
			$value = $node[$field] ?? null;
			if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1F]/', $value) || str_contains($value, '://')) {
				throw new InvalidArgumentException($prefix . $field . ' must be a non-empty text value without a URL scheme.');
			}
		}
		if ($type !== 'local' && preg_match('~[\\\\/@\s]~', $node['host'])) {
			throw new InvalidArgumentException($prefix . 'host must contain only a host name or address.');
		}
	}

	private static function checkTypes(array $data, string $prefix, array $booleans, array $integers = []): void
	{
		foreach ($booleans as $key) {
			if (array_key_exists($key, $data) && !is_bool($data[$key])) {
				throw new InvalidArgumentException($prefix . $key . ' must be a boolean.');
			}
		}
		foreach ($integers as $key) {
			if (array_key_exists($key, $data) && (!is_int($data[$key]) || $data[$key] < 1)) {
				throw new InvalidArgumentException($prefix . $key . ' must be a positive integer.');
			}
		}
	}

	private static function patterns(array $data, string $prefix): void
	{
		foreach (['include', 'ignore'] as $key) {
			if (!array_key_exists($key, $data)) {
				continue;
			}
			if (!is_array($data[$key]) || array_filter($data[$key], static fn($v) => !is_string($v) || trim($v) === '')) {
				throw new InvalidArgumentException($prefix . $key . ' must be an array of non-empty patterns.');
			}
		}
	}
}
