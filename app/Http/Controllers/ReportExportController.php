<?php

namespace App\Http\Controllers;

use App\Services\ReportExportService;
use Illuminate\Http\Request;

class ReportExportController extends Controller
{
    public function __construct(private ReportExportService $exports) {}

    /** Unduh satu label laporan sebagai PDF bertemplate. */
    public function pdf(Request $request, string $label)
    {
        abort_unless(ReportExportService::isValidLabel($label), 404);

        $request->validate([
            'vessel_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'period' => ['nullable', 'date_format:Y-m'],
        ]);

        $filters = $this->exports->filters($request->only(['vessel_id', 'from', 'to', 'period']));
        $result = $this->exports->pdf($label, $filters);

        return response($result['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
        ]);
    }

    /** Batch export beberapa/semua label ke satu ZIP. */
    public function batch(Request $request)
    {
        $request->validate([
            'labels' => ['required', 'array', 'min:1'],
            'labels.*' => ['string', 'in:'.implode(',', array_keys(ReportExportService::LABELS))],
            'vessel_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'period' => ['nullable', 'date_format:Y-m'],
        ]);

        $filters = $this->exports->filters($request->only(['vessel_id', 'from', 'to', 'period']));
        $result = $this->exports->batch((array) $request->input('labels', []), $filters);

        return response()
            ->download($result['path'], $result['filename'], ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }
}
