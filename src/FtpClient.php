<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** Explicit TLS on the FTP control and data connections for FTPS. */
final class FtpClient
{
	private readonly \CurlHandle $curl;

	public function __construct(private readonly array $settings)
	{
		$this->curl = curl_init();
	}

	public function deploy(string $path, string $code): void
	{
		$old = $this->readHelper($path);
		if ($old !== null && !str_starts_with($old, "<?php\n// pdfmgr managed helper\n")) {
			throw new RuntimeException('Refusing to overwrite an unmanaged helper path.');
		}
		$staged = $path . '.' . bin2hex(random_bytes(10)) . '.php';
		$backup = $staged . '.old.php';
		$publish = [];
		if ($old !== null) {
			$publish = ['RNFR ' . basename($path), 'RNTO ' . basename($backup)];
		}
		$publish[] = 'RNFR ' . basename($staged);
		$publish[] = 'RNTO ' . basename($path);
		if ($old !== null) {
			$publish[] = 'DELE ' . basename($backup);
		}
		try {
			$this->stageHelper($staged, $code);
			// Never replay rename commands after an ambiguous connection failure.
			$this->commands($staged, $publish);
		} catch (RuntimeException $error) {
			try {
				if ($old !== null && $this->readHelper($path) === null && $this->readHelper($backup) === $old) {
					$this->commands($backup, ['RNFR ' . basename($backup), 'RNTO ' . basename($path)]);
				}
				if ($this->readHelper($staged) !== null) {
					$this->commands($staged, ['DELE ' . basename($staged)]);
				}
			} catch (RuntimeException $cleanup) {
				throw new RuntimeException($error->getMessage() . " Check deployment files $staged and $backup.", 0, $cleanup);
			}
			throw $error;
		}
	}

	private function readHelper(string $path): ?string
	{
		return $this->request($path, [CURLOPT_RETURNTRANSFER => true], true, true);
	}

	private function commands(string $path, array $commands): void
	{
		$this->request($path, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POSTQUOTE => $commands], true);
	}

	private function stageHelper(string $path, string $code): void
	{
		$handle = tmpfile();
		if (!$handle) {
			throw new RuntimeException('Cannot create a temporary helper file.');
		}
		try {
			if (fwrite($handle, $code) !== strlen($code)) {
				throw new RuntimeException('Cannot write the temporary helper file.');
			}
			for ($attempt = 1; ; $attempt++) {
				if (!rewind($handle)) {
					throw new RuntimeException('Cannot rewind the temporary helper file.');
				}
				try {
					$this->request($path, [
						CURLOPT_UPLOAD => true, CURLOPT_INFILE => $handle, CURLOPT_INFILESIZE => strlen($code),
					], true);
					// A completed local write does not guarantee the server stored all bytes.
					if ($this->readHelper($path) === $code) {
						return;
					}
					throw new RuntimeException('Staged helper does not match the local build.', CURLE_PARTIAL_FILE);
				} catch (RuntimeException $error) {
					if ($attempt >= 4 || !in_array($error->getCode(), [
						CURLE_PARTIAL_FILE, CURLE_OPERATION_TIMEOUTED, CURLE_SEND_ERROR, CURLE_RECV_ERROR,
					], true)) {
						throw $error;
					}
					usleep(100000 * $attempt);
				}
			}
		} finally {
			fclose($handle);
		}
	}

	public function download(string $path, string $file, int $offset): void
	{
		$stream = @fopen($file, $offset ? 'ab' : 'wb');
		if (!$stream) {
			throw new RuntimeException('Cannot open partial download.');
		}
		try {
			$options = [CURLOPT_FILE => $stream];
			if ($offset > 0) {
				$options[CURLOPT_RESUME_FROM] = $offset;
			}
			$this->request($path, $options);
		} finally {
			fclose($stream);
		}
	}

	public function upload(string $file, string $path, int $offset): void
	{
		$stream = @fopen($file, 'rb');
		if (!$stream) {
			throw new RuntimeException('Cannot open source for upload.');
		}
		try {
			if (fseek($stream, $offset) !== 0) {
				throw new RuntimeException('Cannot position upload source.');
			}
			$this->request($path, [
				CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => fstat($stream)['size'] - $offset,
				CURLOPT_APPEND => $offset > 0,
			]);
		} finally {
			fclose($stream);
		}
	}

	private function request(string $path, array $options, bool $deployment = false, bool $allowMissing = false): ?string
	{
		SyncPath::validate($path);
		$s = $this->settings;
		$tls = $deployment || $s['type'] === 'ftps';
		$verify = $deployment || ($s['verify_certificate'] ?? true);
		$uri = implode('/', array_map('rawurlencode', explode('/', $path)));
		$handle = $this->curl;
		curl_reset($handle);
		$host = $s['host'];
		$port = $s['port'] ?? 21;
		if ($tls && isset($s['tlsServerName'])) {
			// Use the provider's certificate name for TLS while connecting to the configured FTP host.
			$host = $s['tlsServerName'];
			$options[CURLOPT_CONNECT_TO] = ["$host:$port:" . $s['host'] . ":$port"];
		}
		if ($tls && ($s['ftpsTlsVersion'] ?? 'auto') === '1.2') {
			$options[CURLOPT_SSLVERSION] = CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2;
		}
		$options += [
			CURLOPT_URL => "ftp://$host:$port/$uri",
			CURLOPT_USERNAME => $s['username'], CURLOPT_PASSWORD => $s['password'],
			CURLOPT_USE_SSL => $tls ? CURLUSESSL_ALL : CURLUSESSL_NONE,
			CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
			CURLOPT_FTP_SKIP_PASV_IP => true, CURLOPT_TIMEOUT => $s['timeout'] ?? 60,
			CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_PROXY => '', CURLOPT_FORBID_REUSE => $deployment,
		];
		if (isset($s['caFile'])) {
			$options[CURLOPT_CAINFO] = $s['caFile'];
		}
		curl_setopt_array($handle, $options);
		$response = curl_exec($handle);
		if ($response === false) {
			$code = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
			// PHP 8.2 does not expose libcurl's CURLE_REMOTE_FILE_NOT_FOUND (78).
			if ($allowMissing && curl_errno($handle) === 78) {
				return null;
			}
			// The final QUIT response (221) can mask the actual transfer error.
			if (preg_match('/got (\d{3})\b/', curl_error($handle), $match)) {
				$code = (int) $match[1];
			}
			$errno = curl_errno($handle);
			throw new RuntimeException(($deployment ? 'Helper deployment' : 'FTP transfer') .
				" failed (FTP $code, cURL $errno).", $errno);
		}
		return is_string($response) ? $response : null;
	}
}
