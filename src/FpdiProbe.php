<?php
declare(strict_types=1);

namespace PdfMgr;

use ErrorException;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfType;
use Throwable;

final class FpdiProbe extends Fpdi
{
	/** Exercise the same import, page placement and serialization used by a combined PDF. */
	public static function test(string $path): array
	{
		$pdf = new self();
		$page = 0;
		$count = null;
		set_error_handler(static function (int $level, string $message): bool {
			if (!(error_reporting() & $level)) {
				return false;
			}
			throw new ErrorException($message, 0, $level);
		}, E_WARNING | E_NOTICE | E_USER_WARNING);
		try {
			$count = $pdf->setSourceFile($path);
			if ($count < 1) {
				throw new RuntimeException('No importable pages.');
			}
			$reader = $pdf->getPdfReader($pdf->currentReaderId);
			$catalog = $reader->getParser()->getCatalog()->value;
			$risk = isset($catalog['Perms']) ? 'signature permissions' : (isset($catalog['AcroForm']) ? 'interactive form or signature' : null);
			for ($page = 1; $page <= $count; $page++) {
				$source = $reader->getPage($page);
				$annotations = $source->getAttribute('Annots');
				if ($annotations && !empty(PdfType::resolve($annotations, $reader->getParser())->value)) {
					$risk ??= 'page annotations';
				}
				$id = $pdf->importPage($page);
				// FPDI can swallow a decoder exception and substitute a zero-length stream.
				$stream = $pdf->importedPages[$id]['stream'];
				if ($stream->value->value['Length']->value == 0 && $source->getContentStream() !== '') {
					throw new RuntimeException('FPDI dropped the page contents.');
				}
				$size = $pdf->getTemplateSize($id);
				if (!$size || $size['width'] <= 0 || $size['height'] <= 0) {
					throw new RuntimeException('Invalid page dimensions.');
				}
				$pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
				$pdf->useTemplate($id);
			}
			$page = 0;
			$bytes = $pdf->Output('S');
			$proof = new Fpdi();
			if ($proof->setSourceFile(StreamReader::createByString($bytes)) !== $count) {
				throw new RuntimeException('Generated PDF has a different page count.');
			}
			$proof->cleanUp(true);
			return ['pages' => $count, 'risk' => $risk];
		} catch (Throwable $error) {
			if ($error instanceof CrossReferenceException && $error->getCode() === CrossReferenceException::ENCRYPTED) {
				return ['pages' => $count, 'risk' => 'Encrypted or password-protected PDF.'];
			}
			return ['pages' => $count, 'error' => ($page ? "Page $page: " : '') . $error->getMessage()];
		} finally {
			restore_error_handler();
			$pdf->cleanUp(true);
		}
	}
}
