<?php
declare(strict_types=1);

use PdfMgr\NodeResolver;

require dirname(__DIR__) . '/src/NodeResolver.php';

require __DIR__ . '/support.php';

$app = fixture();
try {
	[$code, $out, $err] = cli($app);
	check(!$code && str_contains($out, 'Getting started') && !$err, 'help without configuration');
	foreach (['nodes', 'status', 'init', 'update', 'fpdi', 'sync'] as $command) {
		[$code, $out] = cli($app, $command, '--help');
		check(!$code && str_contains($out, "php pdfmgr.php $command") && str_contains($out, 'General options'), "$command help");
	}
	[$code, $out, $err] = cli($app, 'nodes');
	check($code === 2 && !$out && str_contains($err, 'config.example.json'), 'missing config explains setup on stderr');
	[$code, $out] = cli($app, 'sync', '-fx', 'a', 'b', '--json');
	check($code === 2 && str_contains($out, 'config.example.json') && !is_dir("$app/logs"), 'combined flags parsed before configuration validation');
	[$code, $out, $err] = cli($app, '--json', 'sync', '-xf', '--cached', 'a', 'b');
	check($code === 2 && !$err && str_contains(json_decode($out, true)['error'], 'preview only'), 'cached execution rejected in JSON mode');

	foreach ([
		['nodes', '-x'], ['update', '-f', 'a'], ['status', '-qv'], ['unknown'],
		['sync', 'a'], ['init'], ['nodes', '--config'], ['status', '--config', 'a', '--config', 'b'],
	] as $invalid) {
		[$code, $out, $err] = cli($app, ...$invalid);
		check($code === 2 && !$out && $err !== '', 'reject ' . implode(' ', $invalid));
	}

	$local = ['type' => 'local', 'rootDir' => 'C:/乐谱', 'networkDir' => '//singer/choir'];
	$resolver = new NodeResolver('SINGER');
	check($resolver->resolve('alias', $local)['path'] === 'C:/乐谱', 'Unicode path and case-insensitive UNC match');
	check((new NodeResolver(''))->resolve('alias', $local)['via'] === 'networkDir', 'unknown host prefers network path');
	check($resolver->resolve('alias', $local + ['hostname' => 'elsewhere'])['via'] === 'networkDir', 'explicit host overrides UNC inference');
	check(isset($resolver->resolve('alias', ['type' => 'local', 'rootDir' => 'C:/music', 'hostname' => 'elsewhere'])['warning']), 'warn on hostname mismatch without network path');

	$remote = ['type' => 'ftps', 'rootDir' => 'music', 'host' => 'test.invalid', 'username' => 'private-user', 'password' => 'private-value'];
	$config = ['version' => 1, 'nodes' => ['choir' => $local, 'web' => $remote], 'logging' => ['enabled' => false]];
	writeConfig($app, $config);
	[$code, $out, $err] = cli($app, 'nodes', '-v', '--json');
	$summary = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
	check(!$code && !$err && count($summary['nodes']) === 2 && !str_contains($out, 'private-'), 'BOM config beside script, safe JSON');
	check(!is_dir("$app/logs"), 'disabled logging creates no files');
	[$code, $out, $err] = cli($app, '-q', 'status');
	check(!$code && !$out && !$err, 'quiet mode');
	[$code, $out] = cli($app, 'nodes', '--config', "$app/config.example.json");
	check(!$code && str_contains($out, 'surface9') && str_contains($out, 'testWeb'), 'example config path containing spaces');
	[$code, $out] = cli($app, 'status', "--config=$app/config.example.json", '--json');
	check(!$code && json_decode($out, true)['nodes'] === 6, 'status via --config=path');

	$config['logging'] = ['enabled' => true, 'retentionDays' => 2];
	writeConfig($app, $config);
	$expired = "$app/logs/pdfmgr-2000-01-01.log";
	$other = "$app/logs/other.log";
	$recent = "$app/logs/pdfmgr-" . gmdate('Y-m-d', time() - 86400) . '.log';
	touch($expired);
	touch($other);
	touch($recent);
	[$code, $out, $err] = cli($app, 'nodes', '-v');
	check(!$code && !$err && !str_contains($out, 'private-') && str_contains($out, 'Configuration:'), 'verbose output omits credentials');
	check(!file_exists($expired) && file_exists($recent) && file_exists($other), 'retention only removes expired application logs');
	$log = file_get_contents("$app/logs/pdfmgr-" . gmdate('Y-m-d') . '.log');
	check(str_contains($log, '"command":"nodes"') && !str_contains($log, 'private-'), 'log contains command metadata only');

	$badConfigs = [
		'malformed JSON' => '{',
		'version' => '{"version":2}',
		'empty nodes' => '{"version":1,"nodes":{}}',
		'unsafe node name' => json_encode(['version' => 1, 'nodes' => ['../a' => $local]]),
		'duplicate names by case' => json_encode(['version' => 1, 'nodes' => ['A' => $local, 'a' => $local]]),
		'bad filter' => json_encode($config + ['ignore' => ['foo', 123]]),
		'bad port' => json_encode(['version' => 1, 'nodes' => ['web' => $remote + ['port' => 65536]]]),
		'invalid FTPS certificate name' => json_encode(['version' => 1, 'nodes' => ['web' => $remote + ['tlsServerName' => 'server.example.com:21']]]),
		'unsupported FTPS version' => json_encode(['version' => 1, 'nodes' => ['web' => $remote + ['ftpsTlsVersion' => '1.0']]]),
		'bad logging' => json_encode(array_replace($config, ['logging' => ['enabled' => 'false']])),
		'bad network path' => json_encode(['version' => 1, 'nodes' => ['a' => array_replace($local, ['networkDir' => ''])]]),
	];
	foreach ($badConfigs as $label => $bad) {
		file_put_contents("$app/config.json", $bad);
		[$code, $out, $err] = cli($app, 'nodes', '--json');
		check($code === 2 && !$err && json_decode($out, true)['ok'] === false && !str_contains($out, 'private-'), "reject $label");
	}
} finally {
	// Only the disposable installation created by this test is removed.
	foreach (["$app/logs", "$app/src", $app] as $dir) {
		if (is_dir($dir)) {
			foreach (new DirectoryIterator($dir) as $item) {
				if ($item->isFile()) {
					unlink($item->getPathname());
				}
			}
			rmdir($dir);
		}
	}
}
