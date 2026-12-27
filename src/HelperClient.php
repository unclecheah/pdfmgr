<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class HelperClient
{
	private readonly string $session;
	private readonly \CurlHandle $http;

	public function __construct(private readonly array $node, private readonly HelperPackage $package, private readonly FtpClient $ftp)
	{
		$this->session = bin2hex(random_bytes(24));
		$this->http = curl_init();
	}

	public function connect(bool $init = false): string
	{
		$reply = $this->request('hello', [], true);
		if ($reply && ($reply['name'] ?? null) !== $this->package->name) {
			throw new RuntimeException('Helper belongs to another node. Use a separate helper path for each node.');
		}
		if (($reply['version'] ?? null) !== $this->package->version) {
			if (!($this->node['helper']->autoDeploy ?? true)) {
				throw new RuntimeException('Helper missing or outdated. Deploy the current helper package.');
			}
			$this->ftp->deploy($this->node['helper']->path, $this->package->code);
			$reply = $this->request('hello');
			if (($reply['version'] ?? null) !== $this->package->version) {
				throw new RuntimeException('Helper version mismatch after deployment. Check PHP opcache and the URL.');
			}
		}
		return $this->request('acquire', ['init' => $init])['root'];
	}

	public function request(string $action, array $args = [], bool $initial = false): array
	{
		$http = $this->http;
		$helper = $this->node['helper'];
		$data = json_encode(['action' => $action, 'session' => $this->session, 'version' => $this->package->version,
			'args' => $args], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$options = [
			CURLOPT_URL => $helper->url, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', 'X-Pdfmgr-Token: ' . $helper->token],
			CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => '',
			CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => $this->node['timeout'] ?? 60,
		];
		if (isset($this->node['caFile'])) {
			$options[CURLOPT_CAINFO] = $this->node['caFile'];
		}
		curl_setopt_array($http, $options);
		$body = curl_exec($http);
		if ($body === false) {
			throw new RuntimeException("HTTPS helper request failed during $action (cURL " . curl_errno($http) . ').');
		}
		$code = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
		if ($initial && $code === 404) {
			return [];
		}
		if ($code === 401 || $code === 403) {
			throw new RuntimeException('Helper authentication failed. Check the token and HTTPS configuration.');
		}
		$reply = json_decode($body, true);
		if ($code !== 200 || !is_array($reply) || ($reply['service'] ?? null) !== 'pdfmgr') {
			throw new RuntimeException("Unexpected HTTPS helper response during $action (HTTP $code).");
		}
		if (isset($reply['error'])) {
			throw new RuntimeException('Remote ' . $action . ': ' . $reply['error']);
		}
		if (!is_array($reply['result'] ?? null)) {
			throw new RuntimeException("Incomplete helper response during $action.");
		}
		return $reply['result'];
	}
}
