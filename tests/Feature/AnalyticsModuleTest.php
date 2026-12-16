<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vessel;
use App\Services\AnalyticsExportService;
use App\Services\AnalyticsService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AnalyticsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::persistentFake('local');
        $this->seed(DemoDataSeeder::class);
    }

    private function loginAdmin(): User
    {
        return User::where('email', 'admin@bungateratai.id')->firstOrFail();
    }

    public function test_analytics_page_loads_complete_cross_module_data(): void
    {
        $this->actingAs($this->loginAdmin());

        $vessel = Vessel::firstOrFail();
        $from = now()->subMonths(5)->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $this->get("/analytics?vessel_id={$vessel->id}&from={$from}&to={$to}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Analytics/Index')
                ->where('filters.vessel_id', $vessel->id)
                ->where('filters.from', $from)
                ->where('filters.to', $to)
                ->has('analytics.meta.period_label')
                ->has('analytics.overview.revenue')
                ->has('analytics.overview.profit')
                ->has('analytics.overview.payroll_net')
                ->has('analytics.insights')
                ->has('analytics.finance.monthly')
                ->has('analytics.finance.aging_ar')
                ->has('analytics.finance.budgets')
                ->has('analytics.operations.voyage_monthly')
                ->has('analytics.operations.fuel_monthly')
                ->has('analytics.operations.completeness_buckets')
                ->has('analytics.operations.approval_status')
                ->has('analytics.hr.payroll_monthly')
                ->has('analytics.hr.attendance_monthly')
                ->has('analytics.hr.contract_buckets')
                ->has('analytics.inventory.bbm_monthly')
                ->has('analytics.inventory.movement_monthly')
                ->has('analytics.documents.verification')
                ->has('analytics.documents.expiry_monthly')
                ->has('exportLabels', 6)
                ->has('exportUrls.pdf')
                ->has('exportUrls.xlsx')
                ->has('exportUrls.batch')
                ->has('exportUrls.labels.keuangan')
                ->has('exportUrls.labels.operasional')
                ->where('analytics.meta.vessel_id', $vessel->id));
    }

    public function test_analytics_service_returns_consistent_metrics(): void
    {
        $data = app(AnalyticsService::class)->build(now()->startOfYear()->toDateString(), now()->toDateString(), 0);

        $this->assertNotEmpty($data['meta']['months']);
        $this->assertGreaterThan(0, $data['overview']['revenue']);
        $this->assertGreaterThan(0, $data['overview']['workforce_total']);
        $this->assertGreaterThan(0, $data['overview']['documents_total']);
        $this->assertSame(
            round($data['overview']['revenue'] - $data['overview']['cost'], 2),
            round($data['overview']['profit'], 2),
        );
        $this->assertNotEmpty($data['insights']);
        $this->assertArrayNotHasKey('ratios', $data);
        $this->assertCount(6, $data['documents']['expiry_monthly']);

        // Komposisi biaya berasal dari total Bill periode terpilih per kategori bill.
        $this->assertSame(
            round($data['finance']['summary']['cost'], 2),
            round(array_sum(array_column($data['finance']['bill_categories'], 'total')), 2),
        );

        // Label status pembayaran bill/invoice berbahasa Indonesia.
        $billStatusLabels = array_column($data['finance']['bill_status'], 'label');
        $this->assertEmpty(array_intersect($billStatusLabels, ['Unpaid', 'Partial', 'Paid']));
        foreach ($billStatusLabels as $label) {
            $this->assertContains($label, ['Belum Dibayar', 'Dibayar Sebagian', 'Lunas']);
        }

        // Label status voyage sama persis dengan Voyage Management.
        $voyageLabels = array_column($data['operations']['voyage_status'], 'label');
        $allowedVoyageLabels = [
            'Draft', 'Direncanakan', 'Persiapan Dokumen', 'Pemeriksaan Internal',
            'Menunggu Persetujuan Eksternal', 'Siap Berangkat', 'Berangkat', 'Dalam Pelayaran',
            'Tiba', 'Penutupan Perjalanan', 'Selesai', 'Terlambat', 'Dibatalkan',
        ];
        $this->assertEmpty(array_diff($voyageLabels, $allowedVoyageLabels));
        $this->assertArrayHasKey('status_counts', $data['operations']['voyage_monthly'][0]);

        // Tidak ada label kategori "Lainnya" pada data chart.
        $categoryLabels = array_merge(
            array_column($data['finance']['bill_categories'], 'category'),
            array_column($data['operations']['vessel_type'], 'label'),
            array_column($data['operations']['vessel_status'], 'label'),
            array_column($data['inventory']['categories'], 'label'),
            array_column($data['finance']['assets']['by_category'], 'category'),
            array_column($data['documents']['groups'], 'label'),
        );
        foreach ($categoryLabels as $label) {
            $this->assertNotSame('lainnya', strtolower((string) $label));
        }

        $this->assertCount(6, AnalyticsExportService::sectionsFor(AnalyticsExportService::FULL_LABEL));
        $partialNames = [
            'ringkasan' => 'overview', 'keuangan' => 'finance', 'operasional' => 'operations',
            'sdm' => 'hr', 'inventory' => 'inventory', 'dokumen' => 'documents',
        ];
        foreach (array_keys(AnalyticsExportService::LABELS) as $label) {
            $this->assertTrue(view()->exists('pdf.analytics.partials.'.$partialNames[$label]));
        }
    }

    public function test_analytics_pdf_export_uses_dedicated_document_format(): void
    {
        $this->actingAs($this->loginAdmin());

        $response = $this->get('/analytics/export/pdf?from='.now()->startOfYear()->toDateString().'&to='.now()->toDateString());
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="Analytics_Bunga_Teratai_', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertGreaterThan(50000, strlen($response->getContent()));

        // PDF lengkap satu berkas juga dapat diminta lewat label "lengkap".
        $fullResponse = $this->get('/analytics/export/pdf/lengkap?from='.now()->startOfYear()->toDateString().'&to='.now()->toDateString());
        $fullResponse->assertOk();
        $fullResponse->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $fullResponse->getContent());
    }

    public function test_analytics_pdf_can_export_per_label(): void
    {
        $this->actingAs($this->loginAdmin());

        foreach (['ringkasan', 'keuangan', 'operasional'] as $label) {
            $response = $this->get("/analytics/export/pdf/{$label}?from=".now()->startOfYear()->toDateString().'&to='.now()->toDateString());
            $response->assertOk();
            $response->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent());
            $expectedPrefix = 'attachment; filename="Analytics_'.AnalyticsExportService::LABELS[$label]['filename'].'_';
            $this->assertStringContainsString($expectedPrefix, (string) $response->headers->get('Content-Disposition'));
        }

        $this->get('/analytics/export/pdf/tidak-ada')->assertNotFound();
    }

    public function test_analytics_pdf_batch_returns_zip_with_selected_labels(): void
    {
        $this->actingAs($this->loginAdmin());

        $from = now()->startOfYear()->toDateString();
        $to = now()->toDateString();
        $response = $this->get('/analytics/export/batch?labels[]=keuangan&labels[]=operasional&labels[]=dokumen&from='.$from.'&to='.$to);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/zip');

        $tmp = tempnam(sys_get_temp_dir(), 'analytics_zip_');
        file_put_contents($tmp, $response->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $manifest = (string) $zip->getFromName('Daftar_Analytics.txt');
        $zip->close();
        @unlink($tmp);

        $this->assertCount(4, $names);
        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, 'Analytics_Keuangan_') && str_ends_with($name, '.pdf')));
        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, 'Analytics_Operasional_') && str_ends_with($name, '.pdf')));
        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, 'Analytics_Dokumen_') && str_ends_with($name, '.pdf')));
        $this->assertContains('Daftar_Analytics.txt', $names);
        $this->assertStringContainsString('Analisis Keuangan', $manifest);
        $this->assertStringContainsString('Analisis Dokumen', $manifest);
    }

    public function test_analytics_excel_export_contains_structured_multi_sheets(): void
    {
        $this->actingAs($this->loginAdmin());

        $response = $this->get('/analytics/export/xlsx?from='.now()->startOfYear()->toDateString().'&to='.now()->toDateString());
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('attachment; filename="Analytics_Bunga_Teratai_', (string) $response->headers->get('Content-Disposition'));

        $tmp = tempnam(sys_get_temp_dir(), 'analytics_xlsx_');
        file_put_contents($tmp, $response->getContent());
        $spreadsheet = IOFactory::load($tmp);
        $titles = $spreadsheet->getSheetNames();
        @unlink($tmp);

        $this->assertSame(['Ringkasan', 'Keuangan', 'Operasional', 'SDM & Payroll', 'Inventory & BBM', 'Dokumen', 'Analisis'], $titles);
        $ringkasan = $spreadsheet->getSheetByName('Ringkasan');
        $this->assertStringContainsString('RINGKASAN EKSEKUTIF ANALYTICS', (string) $ringkasan->getCell('A1')->getValue());
        $this->assertGreaterThan(15, $ringkasan->getHighestRow());
    }
}
