<?php
declare(strict_types=1);

/** Tiny vector drawings with explicit PDF objects for parser edge cases. */
final class PdfFixtures
{
	public static function make(string $path, string $feature = ''): void
	{
		$catalog = match ($feature) {
			'form' => '/AcroForm << /Fields [] >>',
			'signature' => '/Perms << /DocMDP 8 0 R >>',
			default => '',
		};
		$annotations = $feature === 'annotation' ? '/Annots [8 0 R]' : '';
		$first = '0.1 0.3 0.7 rg 15 25 90 145 re f';
		$second = '0.2 0.6 0.3 rg 20 15 160 85 re f';
		$filter = '';
		if ($feature === 'fallback') {
			// The bundled FPDI cannot decode RunLengthDecode in a multi-stream page.
			$second = chr(strlen($second) - 1) . $second . chr(128);
			$filter = '/Filter /RunLengthDecode';
		}
		$objects = [
			"<< /Type /Catalog /Pages 2 0 R $catalog >>",
			'<< /Type /Pages /Count 2 /Kids [3 0 R 4 0 R] >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 120 200] /Resources <<>> /Contents 5 0 R >>',
			"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 120] /Resources <<>> /Contents [6 0 R 7 0 R] $annotations >>",
			'<< /Length ' . strlen($first) . " >>\nstream\n$first\nendstream",
			"<< /Length 1 >>\nstream\n \nendstream",
			'<< /Length ' . strlen($second) . " $filter >>\nstream\n$second\nendstream",
		];
		if ($feature === 'annotation') {
			$objects[] = '<< /Type /Annot /Subtype /Text /Rect [5 5 10 10] /Contents (Comment) >>';
		}
		if ($feature === 'signature') {
			$objects[] = '<< /Type /Sig /ByteRange [0 1 2 3] /Contents <00> >>';
		}
		$data = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
		$size = count($objects) + 1;
		$xref = "xref\n0 $size\n0000000000 65535 f \n";
		foreach ($objects as $i => $object) {
			$xref .= sprintf("%010d 00000 n \n", strlen($data));
			$data .= ($i + 1) . " 0 obj\n$object\nendobj\n";
		}
		$offset = strlen($data);
		file_put_contents($path, $data . $xref . "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n");
	}

	public static function qpdf(string $in, string $out, bool $encrypt = false): void
	{
		$args = $encrypt ? ['--encrypt', 'example-user', 'example-owner', '256', '--'] : ['--object-streams=generate'];
		$process = proc_open(['qpdf', ...$args, $in, $out], [], $pipes);
		if (!$process || proc_close($process) !== 0) {
			throw new RuntimeException('Could not prepare the qpdf test fixture.');
		}
	}
}
