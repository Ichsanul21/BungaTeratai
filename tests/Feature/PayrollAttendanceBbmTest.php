<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BbmProduct;
use App\Models\Crew;
use App\Models\EmployeeAdvance;
use App\Models\OfficeEmployee;
use App\Models\PayrollEntry;
use App\Models\PayrollPeriod;
use App\Services\PayrollService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollAttendanceBbmTest extends TestCase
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

    public function test_new_modules_and_inventory_tabs_render(): void
    {
        $this->loginAdmin();
        foreach ([
            '/payroll', '/absensi', '/inventory?tab=katalog', '/inventory?tab=terima_keluar',
            '/inventory?tab=gudang', '/inventory?tab=pergerakan', '/inventory?tab=bbm', '/keuangan?tab=payroll',
        ] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertTrue(class_exists(\App\Http\Controllers\PayrollController::class));
    }

    public function test_attendance_crud_and_overtime_approval(): void
    {
        $this->loginAdmin();
        $crew = Crew::where('status', 'aktif')->firstOrFail();

        $this->post('/absensi', [
            'employee_type' => 'abk',
            'employee_id' => $crew->id,
            'date' => now()->toDateString(),
            'shift' => 'Pagi',
            'status' => 'Hadir',
            'check_in' => '08:00',
            'check_out' => '17:00',
            'overtime' => 2.5,
            'notes' => 'Uji absensi',
        ])->assertSessionHas('success');

        $row = Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->firstOrFail();
        $this->assertSame('Hadir', $row->status);
        $this->assertSame('Menunggu', $row->ot_status);

        $this->post("/absensi/{$row->id}/overtime", ['decision' => 'Disetujui'])->assertSessionHas('success');
        $this->assertSame('Disetujui', $row->fresh()->ot_status);

        $this->put("/absensi/{$row->id}", [
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->toDateString(),
            'shift' => 'Pagi', 'status' => 'Sakit', 'overtime' => 0,
        ])->assertSessionHas('success');
        $this->assertSame('Sakit', $row->fresh()->status);
        $this->assertNull($row->fresh()->ot_status);

        $this->post('/absensi/overtime/bulk', ['ids' => [$row->id], 'decision' => 'Disetujui'])->assertSessionHas('success');
        $this->delete("/absensi/{$row->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('attendances', ['id' => $row->id]);
    }

    public function test_payroll_uses_attendance_kasbon_and_progressive_formula(): void
    {
        $this->loginAdmin();
        $month = now()->format('Y-m');
        $service = app(PayrollService::class);

        $crew = Crew::where('status', 'aktif')->where('base_salary', '>', 0)->firstOrFail();
        $basic = (float) $crew->base_salary;

        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->toDateString(),
            'shift' => 'Pagi', 'status' => 'Hadir', 'overtime' => 3, 'ot_status' => 'Disetujui',
        ]);
        // Lembur menunggu tidak boleh masuk hitungan payroll.
        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->subDay()->toDateString(),
            'shift' => 'Siang', 'status' => 'Hadir', 'overtime' => 2, 'ot_status' => 'Menunggu',
        ]);
        EmployeeAdvance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->toDateString(),
            'amount' => 300000, 'installment' => 100000, 'remaining' => 300000, 'notes' => 'Uji kasbon',
        ]);

        $this->post('/payroll/generate', ['month' => $month, 'type' => 'Gaji'])->assertSessionHas('success');

        $period = PayrollPeriod::where('year_month', $month)->firstOrFail();
        $entry = PayrollEntry::where('period_id', $period->id)->where('crew_id', $crew->id)->where('type', 'Gaji')->firstOrFail();

        $expectedOvertime = round(($basic / 173) * (min(3, 2) * 1.5 + min(max(3 - 2, 0), 2) * 2));
        $this->assertEquals($expectedOvertime, round((float) $entry->overtime_pay));
        $this->assertSame(2, $entry->hadir_days); // dua hari Hadir (lembur menunggu tidak dihitung upah lembur)
        $this->assertSame(0.0, (float) $entry->kasbon_pot); // kasbon dipotong saat pembayaran (mengikuti Galangan SB)

        $expected = $service->calculate('abk', $crew->name, $basic, $crew->allowances ?? 0, $expectedOvertime, 0, 0, 0, $crew->ptkp_status ?? 'TK/0', (int) ($crew->dependents ?? 0));
        $this->assertEquals(round($expected['pph21']), round((float) $entry->pph21));
        $this->assertEquals(round($expected['bpjs_kes_kar']), round((float) $entry->bpjs_kes_kar));
        $this->assertEquals(round($expected['bpjs_tk_kar']), round((float) $entry->bpjs_tk_kar));
        $this->assertEquals(round($expected['net']), round((float) $entry->total));

        // Alur status Draft -> Dihitung -> Disetujui -> Dibayar (Finance).
        $this->post("/payroll/entries/{$entry->id}/transition", ['to' => 'Dihitung'])->assertSessionHas('success');
        $this->post("/payroll/entries/{$entry->id}/transition", ['to' => 'Disetujui'])->assertSessionHas('success');

        $this->post("/payroll/entries/{$entry->id}/pay", [
            'date' => now()->toDateString(),
            'method' => 'Transfer',
            'ref' => 'TRF-UJI-001',
        ])->assertSessionHas('success');

        $entry->refresh();
        $this->assertSame('Dibayar', $entry->status);
        $this->assertSame('TRF-UJI-001', $entry->paid_ref);
        $this->assertSame(100000.0, (float) $entry->kasbon_pot);

        $expectedPaid = $service->calculate('abk', $crew->name, $basic, $crew->allowances ?? 0, $expectedOvertime, 0, 100000, 0, $crew->ptkp_status ?? 'TK/0', (int) ($crew->dependents ?? 0));
        $this->assertEquals(round($expectedPaid['net']), round((float) $entry->total));

        $advance = EmployeeAdvance::where('employee_type', 'abk')->where('employee_id', $crew->id)->firstOrFail();
        $this->assertEquals(200000.0, (float) $advance->remaining);
        $this->assertNotEmpty($advance->history);

        $this->assertDatabaseHas('journal_entries', ['source_type' => 'payroll_entry', 'source_id' => $entry->id]);
        $this->assertDatabaseHas('withholding_taxes', ['ref_type' => 'payroll_entry', 'ref_id' => $entry->id, 'type' => 'pph21']);

        $this->post("/payroll/periods/{$period->id}/post")->assertSessionHas('success');
        $this->assertSame('posted', $period->fresh()->status);
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'payroll', 'source_id' => $period->id]);
    }

    public function test_bbm_pos_product_purchase_sale_stock_and_export(): void
    {
        $this->loginAdmin();

        $this->post('/inventory/bbm/products', [
            'code' => 'SOLAR-TEST', 'name' => 'Solar Uji', 'unit' => 'Liter',
            'price_per_liter' => 10000, 'cost_per_liter' => 8000, 'stock_liters' => 100, 'min_stock' => 20,
        ])->assertSessionHas('success');
        $product = BbmProduct::where('code', 'SOLAR-TEST')->firstOrFail();
        $this->assertEquals(100.0, (float) $product->stock_liters);

        $this->post('/inventory/bbm/transactions', [
            'bbm_product_id' => $product->id, 'type' => 'purchase', 'date' => now()->toDateString(),
            'qty_liters' => 50, 'price_per_liter' => 8500, 'party_name' => 'Supplier Uji',
        ])->assertSessionHas('success');
        $this->assertEquals(150.0, (float) $product->fresh()->stock_liters);
        $this->assertEquals(8500.0, (float) $product->fresh()->cost_per_liter);

        $this->post('/inventory/bbm/transactions', [
            'bbm_product_id' => $product->id, 'type' => 'sale', 'date' => now()->toDateString(),
            'qty_liters' => 20, 'price_per_liter' => 10000, 'party_name' => 'Pembeli Uji', 'payment_method' => 'cash',
        ])->assertSessionHas('success');
        $this->assertEquals(130.0, (float) $product->fresh()->stock_liters);
        $this->assertDatabaseHas('bbm_transactions', ['bbm_product_id' => $product->id, 'type' => 'sale', 'total' => 200000]);

        $this->post('/inventory/bbm/transactions', [
            'bbm_product_id' => $product->id, 'type' => 'sale', 'date' => now()->toDateString(), 'qty_liters' => 999,
        ])->assertStatus(422);
        $this->assertEquals(130.0, (float) $product->fresh()->stock_liters);

        $this->get('/inventory/bbm/export')->assertOk();
        $this->get('/inventory?tab=bbm')->assertOk();
    }

    public function test_hr_employment_classification_pkwt_pkwtt(): void
    {
        $this->loginAdmin();
        $employee = OfficeEmployee::firstOrFail();
        $crew = Crew::firstOrFail();

        $this->assertContains($crew->fresh()->employment_type, ['PKWT', 'PKWTT']);
        $this->assertContains($employee->fresh()->employment_type, ['PKWT', 'PKWTT']);

        $this->put("/sdm/karyawan/{$employee->id}", [
            'name' => $employee->name, 'position' => $employee->position, 'department' => $employee->department,
            'status' => 'aktif', 'base_salary' => (float) $employee->base_salary, 'allowances' => (float) $employee->allowances,
            'employment_type' => 'PKWT', 'ptkp_status' => 'K/1', 'dependents' => 2,
        ])->assertSessionHas('success');
        $this->assertSame('PKWT', $employee->fresh()->employment_type);
        $this->assertSame('K/1', $employee->fresh()->ptkp_status);
        $this->assertSame(2, (int) $employee->fresh()->dependents);
    }
}
