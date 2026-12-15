<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Pratinjau berkas Office tanpa layanan eksternal:
 * - DOCX: ekstrak paragraf dari word/document.xml
 * - XLSX: baca sheet aktif (maks 200 baris x 30 kolom) dengan PhpSpreadsheet
 * - PPTX: ekstrak teks per slide dari ppt/slides/slideN.xml
 */
class DocumentPreviewService
{
    /**
     * Metadata berkas & jenis pratinjau untuk satu dokumen.
     * Dipakai Document Center, Fleet, dan Voyage agar pemetaan selalu sama.
     *
     * @return array{file_name: ?string, file_mime: ?string, file_size: ?int, file_extension: ?string, file_exists: bool, preview_kind: string}
     */
    public function metadata(Document $document, ?int $versionId = null): array
    {
        $disk = Storage::disk('local');
        $version = $versionId
            ? ($document->versions->firstWhere('id', $versionId) ?? $document->versions()->find($versionId))
            : ($document->versions->firstWhere('id', $document->current_version_id) ?? $document->versions->first());

        $path = $version?->file_path ?: $document->file_path;
        $exists = $path && $disk->exists($path);
        $ext = $path ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : null;

        $mime = $version?->file_mime;
        if (! $mime && $exists) {
            $mime = $disk->mimeType($path) ?: null;
        }
        if (! $mime) {
            $mime = match ($ext) {
                'pdf' => 'application/pdf',
                'jpg', 'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls' => 'application/vnd.ms-excel',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'ppt' => 'application/vnd.ms-powerpoint',
                'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                default => null,
            };
        }

        $size = $version?->file_size;
        if ($size === null && $exists) {
            $size = (int) $disk->size($path);
        }

        // Dokumen terbit yang belum punya berkas fisik tetap bisa dipratinjau (diregenerasi).
        $previewExt = $ext ?: ($document->source_type === 'terbitan' ? 'pdf' : null);
        $previewKind = match ($previewExt) {
            'pdf' => 'pdf',
            'jpg', 'jpeg', 'png' => 'image',
            'docx', 'xlsx', 'pptx' => 'office',
            default => 'none',
        };

        return [
            'file_name' => $path ? basename($path) : null,
            'file_mime' => $mime,
            'file_size' => $size !== null ? (int) $size : null,
            'file_extension' => $previewExt,
            'file_exists' => (bool) $exists,
            'preview_kind' => $previewKind,
        ];
    }

    public function officeKind(string $extension): ?string
    {
        return match (strtolower($extension)) {
            'docx' => 'word',
            'xlsx' => 'excel',
            'pptx' => 'powerpoint',
            default => null,
        };
    }

    /**
     * @return array{kind: string, supported: bool, paragraphs?: array<int, string>, slides?: array<int, array{title: string, lines: array<int, string>}>, rows?: array<int, array<int, string>>, sheet_name?: string, message?: string}
     */
    public function build(string $absolutePath, string $extension): array
    {
        $kind = $this->officeKind($extension);
        if (! $kind) {
            return ['kind' => 'unsupported', 'supported' => false, 'message' => 'Format berkas ini belum didukung untuk pratinjau langsung.'];
        }

        try {
            return match ($kind) {
                'word' => $this->docx($absolutePath),
                'excel' => $this->xlsx($absolutePath),
                'powerpoint' => $this->pptx($absolutePath),
            };
        } catch (\Throwable $e) {
            report($e);

            return ['kind' => $kind, 'supported' => false, 'message' => 'Isi berkas tidak dapat dibaca untuk pratinjau. Unduh berkas untuk membukanya.'];
        }
    }

    private function docx(string $absolutePath): array
    {
        // ZipArchive dapat menghapus berkas 0 byte saat ditutup; tolak lebih awal.
        if (! is_file($absolutePath) || filesize($absolutePath) === 0) {
            return ['kind' => 'word', 'supported' => false, 'message' => 'Berkas Word kosong atau tidak dapat dibaca.'];
        }

        $zip = new \ZipArchive;
        if ($zip->open($absolutePath) !== true) {
            return ['kind' => 'word', 'supported' => false, 'message' => 'Berkas Word tidak dapat dibuka.'];
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if (! $xml) {
            return ['kind' => 'word', 'supported' => false, 'message' => 'Struktur dokumen Word tidak dikenali.'];
        }

        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $paragraphs = [];
        foreach ($dom->getElementsByTagNameNS($wordNs, 'p') as $paragraph) {
            $text = '';
            foreach ($paragraph->getElementsByTagNameNS($wordNs, 't') as $node) {
                $text .= $node->nodeValue;
            }
            foreach ($paragraph->getElementsByTagNameNS($wordNs, 'tab') as $tab) {
                $text .= ' ';
            }
            $text = trim($text);
            if ($text !== '') {
                $paragraphs[] = $text;
            }
            if (count($paragraphs) >= 800) {
                break;
            }
        }

        return ['kind' => 'word', 'supported' => true, 'paragraphs' => $paragraphs];
    }

    private function xlsx(string $absolutePath): array
    {
        $reader = IOFactory::createReaderForFile($absolutePath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(false);
        }
        $spreadsheet = $reader->load($absolutePath);
        $sheet = $spreadsheet->getActiveSheet();

        $highestRow = min((int) $sheet->getHighestDataRow(), 200);
        $highestCol = min((int) Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 30);
        if ($highestRow < 1 || $highestCol < 1) {
            return ['kind' => 'excel', 'supported' => true, 'rows' => [], 'sheet_name' => $sheet->getTitle()];
        }

        $range = 'A1:'.Coordinate::stringFromColumnIndex($highestCol).$highestRow;
        $rows = $sheet->rangeToArray($range, null, true, true, false);
        $rows = array_map(fn ($row) => array_map(fn ($cell) => trim((string) $cell), $row), $rows);

        // Buang baris kosong di ekor.
        while ($rows && implode('', end($rows)) === '') {
            array_pop($rows);
        }

        $sheetName = $sheet->getTitle();
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return ['kind' => 'excel', 'supported' => true, 'rows' => array_values($rows), 'sheet_name' => $sheetName];
    }

    private function pptx(string $absolutePath): array
    {
        if (! is_file($absolutePath) || filesize($absolutePath) === 0) {
            return ['kind' => 'powerpoint', 'supported' => false, 'message' => 'Berkas PowerPoint kosong atau tidak dapat dibaca.'];
        }

        $zip = new \ZipArchive;
        if ($zip->open($absolutePath) !== true) {
            return ['kind' => 'powerpoint', 'supported' => false, 'message' => 'Berkas PowerPoint tidak dapat dibuka.'];
        }

        $slides = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $entry, $m)) {
                $slides[(int) $m[1]] = $zip->getFromIndex($i);
            }
        }
        $zip->close();
        ksort($slides);

        $result = [];
        foreach ($slides as $xml) {
            $dom = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            $drawingNs = 'http://schemas.openxmlformats.org/drawingml/2006/main';
            $lines = [];
            foreach ($dom->getElementsByTagNameNS($drawingNs, 'p') as $paragraph) {
                $text = '';
                foreach ($paragraph->getElementsByTagNameNS($drawingNs, 't') as $node) {
                    $text .= $node->nodeValue;
                }
                $text = trim($text);
                if ($text !== '') {
                    $lines[] = $text;
                }
            }

            $result[] = ['title' => $lines[0] ?? ('Slide '.(count($result) + 1)), 'lines' => $lines];
            if (count($result) >= 80) {
                break;
            }
        }

        return ['kind' => 'powerpoint', 'supported' => true, 'slides' => $result];
    }
}
