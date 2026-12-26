<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'PdfMgr\\')) {
		require __DIR__ . '/src/' . substr($class, strlen('PdfMgr\\')) . '.php';
	}
});

exit((new PdfMgr\Application(__DIR__))->run(array_slice($argv, 1)));
