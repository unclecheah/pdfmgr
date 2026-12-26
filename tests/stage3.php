<?php
declare(strict_types=1);

use PdfMgr\BackupStore;
use PdfMgr\PdfProcessor;
use PdfMgr\PdfTools;

require __DIR__ . '/support.php';
require __DIR__ . '/PdfFixtures.php';
$root = dirname(__DIR__);
require "$root/fpdf/fpdf.php";
require "$root/fpdi/src/autoload.php";
foreach (['BackupStore', 'CollectionScanner', 'FpdiProbe', 'PdfProcessor', 'PdfTools', 'Status'] as $class) {
	require "$root/src/$class.php";
}

function report(string $app, string ...$args): array
{
	[$code, $out, $err] = cli($app, 'fpdi', '--json', ...$args);
	if ($code || $err) {
		throw new RuntimeException("Unexpected CLI failure $out $err");
	}
	return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}

$app = fixture();
try {
	// Let the temporary CLI load the project's unchanged FPDF and FPDI libraries.
	foreach (['fpdf/fpdf.php', 'fpdi/src/autoload.php'] as $path) {
		mkdir(dirname("$app/$path"), 0700, true);
		file_put_contents("$app/$path", '<?php require ' . var_export("$root/$path", true) . ';');
	}
	$dir = "$app/collection";
	$music = "$dir/乐谱";
	mkdir("$music/archive", 0700, true);
	$plain = "$dir/normal.pdf";
	$compressed = "$music/曲目 & (1).PDF";
	$fallback = "$music/fallback.pdf";
	PdfFixtures::make($plain);
	PdfFixtures::qpdf($plain, $compressed);
	PdfFixtures::make($fallback, 'fallback');
	PdfFixtures::qpdf($plain, "$dir/encrypted.pdf", true);
	file_put_contents("$dir/corrupt.pdf", '%PDF-1.7 broken');
	file_put_contents("$dir/other.txt", 'leave me alone');
	foreach (['form', 'signature', 'annotation'] as $type) {
		PdfFixtures::make("$dir/$type.pdf", $type);
		PdfFixtures::qpdf("$dir/$type.pdf", "$dir/$type-streams.pdf");
	}
	copy($compressed, "$music/archive/excluded.pdf");
	copy($compressed, "$music/private.pdf");
	copy($compressed, "$music/ignore.pdf");

	[$code, $out] = cli($app, 'fpdi', '--help');
	check(!$code && str_contains($out, 'Backups') && !str_contains($out, 'not yet available'), 'active FPDI help');
	$direct = report($app, $plain);
	check($direct['compatible'] === 1 && $direct['files'][0]['pages'] === 2, 'standalone multi-page check without config');
	$settings = [
		'version' => 1, 'logging' => ['enabled' => false], 'ignore' => ['archive/'],
		'nodes' => [
			'local' => ['type' => 'local', 'rootDir' => "$app/missing", 'networkDir' => $dir,
				'hostname' => 'remote-pc', 'ignore' => ['private.pdf', '乐谱/ignore.pdf']],
			'web' => ['type' => 'ftps', 'host' => 'test.invalid', 'rootDir' => 'web', 'username' => 'user', 'password' => ''],
		],
	];
	writeConfig($app, $settings);
	foreach (['web', 'ftp://test.invalid/test.pdf', "$dir/other.txt", 'missing'] as $target) {
		[$code, $out, $err] = cli($app, 'fpdi', '-x', $target);
		check($code !== 0 && !$out && $err !== '', 'reject ' . basename($target));
	}
	$before = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
		$before[$file->getPathname()] = hash_file('sha256', $file->getPathname());
	}
	$preview = report($app, 'local');
	$byName = array_column($preview['files'], null, 'path');
	check($preview['total'] === 11 && $preview['compatible'] === 1 && $preview['incompatible'] === 2, 'node filtering and counts');
	check($preview['skipped'] === 8 && !$preview['failed'], 'skip encrypted, damaged and interactive sources');
	check(str_contains($byName['乐谱/fallback.pdf']['reason'], 'Page 2'), 'catch silent content loss on second page');
	check(!file_exists("$dir/.pdfmgr"), 'preview creates no metadata or backups');
	foreach ($before as $file => $digest) {
		if (hash_file('sha256', $file) !== $digest) {
			throw new RuntimeException("Preview changed $file");
		}
	}
	check(report($app, $music)['total'] === 2, 'direct subdirectory keeps root-relative node filters');

	$originals = ['乐谱/曲目 & (1).PDF' => hash_file('sha256', $compressed), '乐谱/fallback.pdf' => hash_file('sha256', $fallback)];
	$done = report($app, '-x', 'local');
	$results = array_column($done['files'], null, 'path');
	check($done['converted'] === 2 && $done['skipped'] === 8 && !$done['failed'], 'convert only eligible incompatible PDFs');
	check($results['乐谱/曲目 & (1).PDF']['tool'] === 'qpdf', 'qpdf fixes compressed object streams');
	check($results['乐谱/fallback.pdf']['tool'] === 'ghostscript', 'Ghostscript fallback after persistent FPDI failure');
	foreach ($originals as $path => $digest) {
		$backup = $results[$path]['backup'];
		check(hash_file('sha256', $backup) === $digest && hash_file('sha256', "$dir/$path") !== $digest,
			"verified original and replacement for $path");
		check(str_ends_with(str_replace('\\', '/', $backup), "/$path"), 'backup preserves relative path');
		[$code] = cli($app, 'fpdi', '-x', $backup);
		check($code === 2, 'reject explicit backup paths');
	}
	check(count(glob("$dir/.pdfmgr/backup/*")) === 1, 'one backup batch per command');
	foreach ($before as $file => $digest) {
		if (!in_array($digest, $originals, true) && hash_file('sha256', $file) !== $digest) {
			throw new RuntimeException("Unexpected edit to $file");
		}
	}
	check(hash_file('sha256', "$music/archive/excluded.pdf") === $originals['乐谱/曲目 & (1).PDF'], 'ignored PDF stays unchanged');
	$again = report($app, 'local', '-x');
	check($again['compatible'] === 3 && !$again['converted'] && $again['total'] === 11, 'second run is stable and skips backup tree');
	foreach ($again['files'] as $row) {
		if ($row['status'] === 'compatible') {
			check($row['pages'] === 2, 'reopened every output page in ' . $row['path']);
		}
	}

	$standalone = "$app/standalone";
	mkdir("$standalone/nested", 0700, true);
	$sample = "$standalone/nested/sample.pdf";
	$copy = "$music/private.pdf";
	copy($copy, $sample);
	$row = report($app, '-x', $standalone)['files'][0];
	check(str_starts_with($row['backup'], realpath($standalone) . DIRECTORY_SEPARATOR . '.pdfmgr'), 'standalone directory backup root');
	copy($copy, $sample);
	$row = report($app, $sample, '-x')['files'][0];
	check(str_starts_with($row['backup'], realpath(dirname($sample)) . DIRECTORY_SEPARATOR . '.pdfmgr'), 'standalone file backup beside PDF');
	$directFile = "$music/single.pdf";
	copy($copy, $directFile);
	$row = report($app, $directFile, '-x')['files'][0];
	check(str_starts_with($row['backup'], realpath($dir) . DIRECTORY_SEPARATOR . '.pdfmgr'), 'explicit file in collection backs up at node root');

	$blocked = "$app/blocked";
	mkdir($blocked);
	file_put_contents("$blocked/.pdfmgr", 'cannot create metadata here');
	copy($copy, "$blocked/sample.pdf");
	copy($plain, "$blocked/valid.pdf");
	[$code, $out, $err] = cli($app, 'fpdi', '--json', '-x', $blocked);
	$failure = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
	check($code === 1 && !$err && !$failure['ok'] && $failure['failed'] === 1 && $failure['compatible'] === 1, 'backup failure returns nonzero and batch continues');
	check(hash_file('sha256', "$blocked/sample.pdf") === hash_file('sha256', $copy) && !glob("$blocked/*.tmp"), 'backup failure leaves original and removes staged file');

	$store = new BackupStore(realpath($dir));
	$path = realpath($plain);
	$old = hash_file('sha256', $path);
	$rejected = false;
	try {
		$store->replace($path, $compressed, str_repeat('0', 64));
	} catch (RuntimeException $error) {
		$rejected = str_contains($error->getMessage(), 'Source changed');
	}
	check($rejected && hash_file('sha256', $plain) === $old, 'refuse a source changed since verification');
	$first = $store->preserve($path, $old);
	$second = (new BackupStore(realpath($dir)))->preserve($path, $old);
	check($first !== $second && hash_file('sha256', $first) === hash_file('sha256', $second), 'backup batches cannot overwrite each other');
	$disabled = new PdfProcessor(new PdfTools(null, null), $store);
	check($disabled->process($copy, false)['status'] === 'incompatible', 'FPDI-only preview without tools');
	check($disabled->process($copy, true)['status'] === 'failed', 'no conversion without source inspection');
	$noFallback = new PdfProcessor(new PdfTools(PdfMgr\Status::findExecutable(['qpdf']), null), $store);
	$unconvertible = "$dir/no-fallback.pdf";
	PdfFixtures::make($unconvertible, 'fallback');
	$digest = hash_file('sha256', $unconvertible);
	$result = $noFallback->process($unconvertible, true);
	check($result['status'] === 'failed' && str_contains($result['reason'], 'Ghostscript')
		&& hash_file('sha256', $unconvertible) === $digest, 'failed conversion keeps original intact');
	[$code, $out, $err] = cli($app, 'fpdi', '-q', $plain);
	check(!$code && !$out && !$err, 'quiet compatible check');
} finally {
	removeFixture($app);
}
