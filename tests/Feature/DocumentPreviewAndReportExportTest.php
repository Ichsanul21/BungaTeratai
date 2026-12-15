<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\DocumentTemplate;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Vessel;
use App\Models\Voyage;
use App\Services\DocumentPreviewService;
use App\Services\DocumentSyncService;
use App\Services\ReportExportService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentPreviewAndReportExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    private function loginAdmin()
    {
        return $this->actingAs(\App\Models\User::where('email', 'admin@bungateratai.id')->firstOrFail());
    }

    public function test_report_pdf_and_batch_export_use_dedicated_templates(): void
    {
        $this->loginAdmin();
        $from = now()->startOfYear()->toDateString();
        $to = now()->toDateString();

        foreach (array_keys(ReportExportService::LABELS) as $label) {
            $this->assertTrue(view()->exists('pdf.reports.'.$label), "Template {$label} harus tersedia");
        }

        foreach (['armada', 'rekap-nota'] as $label) {
            $response = $this->get("/laporan/export/pdf/{$label}?from={$from}&to={$to}&period=".now()->format('Y-m'));
            $response->assertOk();
            $response->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }

        $this->get('/laporan/export/pdf/tidak-ada')->assertNotFound();

        $response = $this->get('/laporan/export/batch?labels[]=armada&labels[]=rekap-nota&from='.$from.'&to='.$to.'&period='.now()->format('Y-m'));
        $response->assertOk();

        $tmp = tempnam(sys_get_temp_dir(), 'report_zip_');
        file_put_contents($tmp, $response->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmp);

        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, 'Laporan_Armada_') && str_ends_with($name, '.pdf')));
        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, 'Rekap_Nota_') && str_ends_with($name, '.xlsx')));
        $this->assertContains('Daftar_Laporan.txt', $names);
    }

    public function test_document_zip_export_and_uploaded_file_preview(): void
    {
        Storage::persistentFake('local');
        $this->loginAdmin();

        $vessel = Vessel::where('vessel_name', 'TB Syukur 01')->firstOrFail();
        $category = DocumentCategory::where('code', 'B1')->firstOrFail();

        foreach ([['Kontrak Uji Kapal', 'vessel', $vessel->id], ['Kontrak Uji Kantor', 'company', null]] as [$name, $ownerType, $ownerId]) {
            $this->post('/dokumen', [
                'document_name' => $name,
                'category_id' => $category->id,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'has_expiry' => false,
                'file' => UploadedFile::fake()->create($name.'.pdf', 40, 'application/pdf'),
            ])->assertRedirect();
        }

        $zipResponse = $this->get('/dokumen/export/zip?basis=label&values[]=B1');
        $zipResponse->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'doc_zip_');
        file_put_contents($tmp, $zipResponse->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $manifest = (string) $zip->getFromName('Daftar_Dokumen.csv');
        $zip->close();
        @unlink($tmp);

        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, '01_B1_Identitas_Kapal/Kapal_TB_Syukur_01/')));
        $this->assertTrue(collect($names)->contains(fn ($name) => str_starts_with($name, '01_B1_Identitas_Kapal/Perusahaan_PT_Bunga_Teratai/')));
        $this->assertStringContainsString('Kontrak Uji Kapal', $manifest);
        $this->assertStringContainsString('Kontrak Uji Kantor', $manifest);

        $docx = Document::where('document_name', 'Kontrak Uji Kapal')->firstOrFail();
        $preview = $this->get("/dokumen/{$docx->id}/preview");
        $preview->assertOk();
        $preview->assertHeader('Content-Type', 'application/pdf');
        $this->get("/dokumen/{$docx->id}/download")->assertOk();

        $meta = app(DocumentPreviewService::class)->metadata($docx);
        $this->assertSame('pdf', $meta['preview_kind']);
        $this->assertTrue($meta['file_exists']);
    }

    public function test_module_documents_are_archived_once_and_sync_is_idempotent(): void
    {
        Storage::persistentFake('local');
        $this->loginAdmin();

        $invoice = Invoice::where('number', 'like', 'INV-%')->firstOrFail();
        $this->get("/cetak/invoice/{$invoice->id}")->assertOk();
        $this->get("/cetak/invoice/{$invoice->id}")->assertOk();

        $documents = Document::where('source_type', 'terbitan')
            ->where('document_number', $invoice->number)
            ->where('document_name', 'Invoice '.$invoice->number)
            ->get();
        $this->assertCount(1, $documents);
        $this->assertSame(1, DocumentVersion::where('document_id', $documents->first()->id)->count());

        $po = PurchaseOrder::firstOrFail();
        $poTemplate = DocumentTemplate::where('code', 'PO')->value('id');
        $before = Document::where('source_type', 'terbitan')->where('template_id', $poTemplate)->where('document_number', $po->po_number)->count();
        $this->get("/cetak/po/{$po->id}")->assertOk();
        $this->get("/cetak/po/{$po->id}")->assertOk();
        $this->assertSame($before, Document::where('source_type', 'terbitan')->where('template_id', $poTemplate)->where('document_number', $po->po_number)->count());

        $this->assertSame(0, app(DocumentSyncService::class)->syncAll()['duplicates_merged']);
    }

    public function test_fleet_and_voyage_document_rows_expose_preview_metadata(): void
    {
        $this->loginAdmin();

        $vessel = Vessel::where('vessel_name', 'TB Syukur 01')->firstOrFail();
        $this->get("/armada/{$vessel->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Fleet/Show')
                ->has('documents.0.preview_kind')
                ->has('documents.0.file_extension')
                ->has('documents.0.owner_name'));

        $voyage = Voyage::where('spal_number', 'like', '104/%')->firstOrFail();
        $this->get("/perjalanan/{$voyage->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Voyages/Show')
                ->has('documents.0.preview_kind')
                ->has('documents.0.file_name')
                ->has('documents.0.category_name'));
    }
}
