<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Attendance;
use App\Models\BbmProduct;
use App\Models\BbmTransaction;
use App\Models\Budget;
use App\Models\Crew;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeLetter;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LeaveRequest;
use App\Models\OfficeEmployee;
use App\Models\PayrollEntry;
use App\Models\PayrollPeriod;
use App\Models\PeriodClosure;
use App\Models\Setting;
use App\Models\Training;
use App\Models\User;
use App\Services\PayrollService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GalanganModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    private function loginAdmin()
    {
        return $this->actingAs(User::where('email', 'admin@bungateratai.id')->firstOrFail());
    }

    public function test_payroll_reference_features_thr_bonus_kasbon_payment_reports_settings(): void
    {
        $this->loginAdmin();
        $month = now()->format('Y-m');
        $service = app(PayrollService::class);

        $crew = Crew::where('status', 'aktif')->where('base_salary', '>', 0)->firstOrFail();
        $crew->update([
            'base_salary' => 6000000,
            'allowances' => 500000,
            'employment_type' => 'PKWT',
            'wage_type' => 'Bulanan',
            'ptkp_status' => 'TK/0',
            'dependents' => 0,
            'joined_on' => now()->subMonths(5)->startOfMonth()->toDateString(),
        ]);

        // Absensi: 2 hari Hadir, 1 lembur 2 jam disetujui, 1 lembur menunggu (tidak dihitung).
        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->toDateString(),
            'shift' => 'Pagi', 'status' => 'Hadir', 'check_in' => '08:00', 'check_out' => '17:06',
            'overtime' => 2, 'ot_status' => 'Disetujui', 'source' => 'manual',
        ]);
        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->subDay()->toDateString(),
            'shift' => 'Pagi', 'status' => 'Hadir', 'check_in' => '08:00', 'check_out' => '17:00',
            'overtime' => 1, 'ot_status' => 'Menunggu', 'source' => 'manual',
        ]);

        // Cuti unpaid 2 hari disetujui -> potongan hari tidak dibayar.
        LeaveRequest::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'type' => 'Unpaid',
            'from_date' => now()->startOfMonth()->toDateString(), 'to_date' => now()->startOfMonth()->addDay()->toDateString(),
            'days' => 2, 'status' => 'Disetujui', 'note' => 'Uji unpaid',
        ]);

        // Kasbon 2 cicilan.
        EmployeeAdvance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => now()->toDateString(),
            'amount' => 300000, 'installment' => 100000, 'remaining' => 300000, 'notes' => 'Uji kasbon', 'history' => [],
        ]);

        $this->post('/payroll/generate', ['month' => $month, 'type' => 'Gaji'])->assertSessionHas('success');
        $period = PayrollPeriod::where('year_month', $month)->firstOrFail();
        $gaji = PayrollEntry::where('period_id', $period->id)->where('crew_id', $crew->id)->where('type', 'Gaji')->firstOrFail();

        $expectedOt = (float) round((6000000 / 173) * (2 * 1.5));
        $this->assertEquals($expectedOt, (float) $gaji->overtime_pay);
        $this->assertSame(2, (int) $gaji->hadir_days);
        $this->assertSame(2, (int) $gaji->unpaid_days);
        $this->assertEquals(480000.0, (float) $gaji->unpaid_pot);
        $this->assertSame(0.0, (float) $gaji->kasbon_pot); // dipotong saat bayar

        $calc = $service->calculate('abk', $crew->name, 6000000, [[ 'label' => 'Tunjangan', 'amount' => 500000 ]], $expectedOt, 0, 0, 480000, 'TK/0', 0, 'Bulanan', 2);
        $this->assertEquals(round($calc['pph21']), round((float) $gaji->pph21));
        $this->assertEquals(round($calc['net']), round((float) $gaji->total));

        // THR: (pokok + tunjangan) x masa kerja 6/12.
        $this->post('/payroll/generate', ['month' => $month, 'type' => 'THR'])->assertSessionHas('success');
        $thr = PayrollEntry::where('period_id', $period->id)->where('crew_id', $crew->id)->where('type', 'THR')->firstOrFail();
        $this->assertSame('THR', $thr->type);
        $this->assertEquals(6500000.0, (float) $thr->thr_base);
        $this->assertSame(6, (int) $thr->masa_bulan);
        $this->assertEquals(3250000.0, (float) $thr->total);
        $this->assertGreaterThan(0, (float) $thr->pph21);

        // Bonus manual.
        $this->post('/payroll/bonus', [
            'month' => $month, 'employee_type' => 'abk', 'employee_id' => $crew->id,
            'amount' => 1000000, 'note' => 'Bonus kinerja',
        ])->assertSessionHas('success');
        $bonus = PayrollEntry::where('period_id', $period->id)->where('crew_id', $crew->id)->where('type', 'Bonus')->firstOrFail();
        $this->assertEquals(1000000.0, (float) $bonus->total);
        $this->assertSame('Bonus kinerja', $bonus->bonus_note);
        $this->assertGreaterThan(0, (float) $bonus->pph21);

        // Edit Draft bonus nominal.
        $oldPph = (float) $bonus->pph21;
        $this->put("/payroll/entries/{$bonus->id}", ['total' => 2000000, 'bonus_note' => 'Bonus revisi'])->assertSessionHas('success');
        $bonus->refresh();
        $this->assertEquals(2000000.0, (float) $bonus->total);
        $this->assertGreaterThan($oldPph, (float) $bonus->pph21);

        // Edit Draft gaji (komponen tunjangan + potongan manual).
        $this->put("/payroll/entries/{$gaji->id}", [
            'gaji_pokok' => 6200000,
            'overtime_pay' => $expectedOt,
            'deductions_manual' => 50000,
            'unpaid_pot' => 480000,
            'allowances_json' => [['label' => 'Tunjangan Makan', 'amount' => 300000]],
        ])->assertSessionHas('success');
        $gaji->refresh();
        $this->assertEquals(6200000.0, (float) $gaji->gaji_pokok);
        $this->assertEquals(300000.0, (float) $gaji->tunjangan);
        $this->assertSame('Tunjangan Makan', $gaji->allowances_json[0]['label']);

        // Slip PDF, export CSV, pengaturan.
        $this->get("/payroll/entries/{$gaji->id}/slip")->assertOk();
        foreach (['rekap', 'pph', 'bpjs', 'thr-bonus'] as $jenis) {
            $this->get("/payroll/export?month={$month}&jenis={$jenis}")->assertOk();
        }
        $this->put('/payroll/settings', ['config' => ['bpjs_kes_kar' => 2]])->assertSessionHas('success');
        $this->assertSame('2', Setting::where('key', 'BPJS_KES_KAR')->value('value'));
        $this->assertEquals(2.0, $service->config()['bpjs_kes_kar']);

        // Tanda terima slip.
        $this->post("/payroll/entries/{$gaji->id}/slip-received", ['received' => true, 'date' => now()->toDateString()])->assertSessionHas('success');
        $this->assertNotNull($gaji->fresh()->slip_received_at);

        // Alur status + pembayaran finance: kasbon dipotong saat bayar.
        $this->post("/payroll/entries/{$gaji->id}/transition", ['to' => 'Dihitung'])->assertSessionHas('success');
        $this->post("/payroll/entries/{$gaji->id}/transition", ['to' => 'Disetujui'])->assertSessionHas('success');
        $this->post("/payroll/entries/{$gaji->id}/pay", [
            'date' => now()->toDateString(), 'method' => 'Transfer', 'ref' => 'TRF-BONUS-1',
        ])->assertSessionHas('success');
        $gaji->refresh();
        $this->assertSame('Dibayar', $gaji->status);
        $this->assertEquals(100000.0, (float) $gaji->kasbon_pot);
        $this->assertEquals(200000.0, (float) EmployeeAdvance::where('employee_id', $crew->id)->where('employee_type', 'abk')->value('remaining'));
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'payroll_entry', 'source_id' => $gaji->id]);

        // Keuangan tab payroll memakai data yang sama.
        $this->get("/keuangan?tab=payroll&month={$month}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Index')
            ->where('payrollMonth', $month)
            ->has('payrollEntries')
            ->where('payrollSummary.paid_count', 1)
        );

        // Pekerja harian: PPh harian 5% x kelebihan 450rb x hari hadir (gross-up).
        $daily = $service->calculate('abk', 'Uji Harian', 500000, 0, 0, 0, 0, 0, 'TK/0', 0, 'Harian', 2);
        $this->assertGreaterThan(0, $daily['pph21']);
        $this->assertEquals(round($daily['pph21']), round($service->pph21DailyGrossUp(500000, 2)));
    }

    public function test_attendance_grid_work_hours_exports_and_sdm_leave_training_letters(): void
    {
        $this->loginAdmin();
        $crew = Crew::where('status', 'aktif')->firstOrFail();
        $office = OfficeEmployee::firstOrFail();

        // Grid Catat massal.
        $this->post('/absensi/bulk', ['rows' => [[
            'employee_type' => 'abk', 'employee_id' => $crew->id,
            'date' => now()->toDateString(), 'shift' => 'Pagi', 'status' => 'Hadir',
            'check_in' => '08:30', 'check_out' => '17:00', 'overtime' => 2, 'notes' => 'Grid test',
        ]]])->assertSessionHas('success');
        $row = Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->firstOrFail();
        $this->assertSame('Hadir', $row->status);
        $this->assertSame('Menunggu', $row->ot_status);
        $this->assertSame('08:30', $row->check_in);

        $this->put('/absensi/work-hours', [
            'start' => '08:00', 'end' => '17:00', 'max_daily' => 4, 'max_weekly' => 18,
        ])->assertSessionHas('success');
        $this->assertSame('08:00', Setting::where('key', 'WORK_START')->value('value'));

        $this->post("/absensi/{$row->id}/overtime", ['decision' => 'Disetujui'])->assertSessionHas('success');
        $this->assertSame('Disetujui', $row->fresh()->ot_status);

        // Rekap halaman & export.
        $this->get('/absensi?month='.now()->format('Y-m').'&date='.now()->toDateString().'&shift=Pagi')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->has('recap')
            ->has('annualRecap')
            ->has('dailyRows')
            ->where('workHours.start', '08:00')
        );
        $this->get('/absensi/export?month='.now()->format('Y-m'))->assertOk();

        // Cuti tahunan: pengajuan, overlap ditolak, approval atasan -> final sinkron absensi.
        $from = now()->addDays(1)->toDateString();
        $to = now()->addDays(2)->toDateString();
        $this->post('/sdm/cuti', [
            'employee_type' => 'karyawan', 'employee_id' => $office->id, 'type' => 'Tahunan',
            'from_date' => $from, 'to_date' => $to, 'note' => 'Cuti keluarga',
        ])->assertSessionHas('success');
        $leave = LeaveRequest::where('employee_id', $office->id)->where('employee_type', 'karyawan')->latest('id')->firstOrFail();
        $this->assertSame('Diajukan', $leave->status);
        $this->assertSame(2, (int) $leave->days);

        $this->post('/sdm/cuti', [
            'employee_type' => 'karyawan', 'employee_id' => $office->id, 'type' => 'Izin',
            'from_date' => $from, 'to_date' => $to,
        ])->assertSessionHas('error');

        $this->post("/sdm/cuti/{$leave->id}/approve", ['stage' => 'atasan'])->assertSessionHas('success');
        $this->assertSame('Disetujui Atasan', $leave->fresh()->status);
        $this->post("/sdm/cuti/{$leave->id}/approve", ['stage' => 'final'])->assertSessionHas('success');
        $this->assertSame('Disetujui', $leave->fresh()->status);
        $this->assertDatabaseHas('attendances', [
            'employee_type' => 'karyawan', 'employee_id' => $office->id, 'status' => 'Cuti',
        ]);
        $this->assertTrue(Attendance::where('employee_type', 'karyawan')->where('employee_id', $office->id)
            ->whereDate('date', $from)->where('status', 'Cuti')->exists());

        // Training + Surat/Kontrak + update data karyawan klasifikasi.
        $this->post('/sdm/training', [
            'title' => 'Basic Safety Training', 'date' => now()->toDateString(), 'provider' => 'BP3IP',
            'participants' => ['abk:'.$crew->id, 'karyawan:'.$office->id],
        ])->assertSessionHas('success');
        $training = Training::latest('id')->firstOrFail();
        $this->put("/sdm/training/{$training->id}", ['status' => 'Selesai', 'notes' => 'Lulus'])->assertSessionHas('success');
        $this->assertSame('Selesai', $training->fresh()->status);

        $this->post('/sdm/surat', [
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'jenis' => 'Kontrak Baru',
            'doc_no' => 'DOC-UJI-01', 'contract_no' => 'PKWT/UJI/01',
            'contract_start' => now()->toDateString(), 'contract_end' => now()->addYear()->toDateString(),
            'tanggal' => now()->toDateString(), 'isi' => 'Kontrak uji',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('employee_letters', ['employee_id' => $crew->id, 'jenis' => 'Kontrak Baru']);
        $this->assertSame(now()->addYear()->toDateString(), Crew::find($crew->id)->contract_end?->toDateString());

        $this->put("/sdm/karyawan/{$office->id}", [
            'name' => $office->name, 'position' => $office->position, 'department' => $office->department,
            'status' => 'aktif', 'base_salary' => (float) $office->base_salary, 'allowances' => 100000,
            'employment_type' => 'PKWT', 'wage_type' => 'Bulanan', 'ptkp_status' => 'K/1', 'dependents' => 2,
            'contract_end' => now()->addMonths(6)->toDateString(), 'education' => 'S1',
            'phone' => '08123456789',
        ])->assertSessionHas('success');
        $office->refresh();
        $this->assertSame('PKWT', $office->employment_type);
        $this->assertSame('Bulanan', $office->wage_type);
        $this->assertSame('S1', $office->education);
        $this->assertNotNull($office->contract_end);

        foreach (['cuti', 'training', 'letters'] as $tab) {
            $this->get('/sdm?tab='.$tab)->assertOk();
        }
    }

    public function test_attendance_sb_matrix_weekly_overtime_daily_flags_and_custom_work_hours(): void
    {
        $this->loginAdmin();
        $crew = Crew::where('status', 'aktif')->firstOrFail();

        // Aturan jam kerja: standar 08:00-17:00 = 9 jam/hari, maks lembur 4 jam/hari & 1,5 jam/minggu.
        $this->put('/absensi/work-hours', [
            'start' => '08:00', 'end' => '17:00', 'max_daily' => 4, 'max_weekly' => 1.5,
        ])->assertSessionHas('success');

        // Senin & Selasa minggu berjalan: hadir 10 jam (lembur otomatis 1 jam/hari, dipotong batas mingguan 1,5).
        $monday = now()->startOfWeek(\Carbon\Carbon::MONDAY);
        $tuesday = $monday->copy()->addDay();
        $matrixMonth = $monday->format('Y-m');
        $wednesday = $monday->copy()->addDays(2);

        foreach ([[$monday, '08:00', '18:00'], [$tuesday, '08:00', '18:00']] as [$day, $in, $out]) {
            Attendance::create([
                'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => $day->toDateString(),
                'shift' => 'Pagi', 'status' => 'Hadir', 'check_in' => $in, 'check_out' => $out,
                'overtime' => 0, 'ot_status' => null, 'source' => 'manual',
            ]);
        }
        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => $wednesday->toDateString(),
            'shift' => 'Pagi', 'status' => 'Sakit', 'check_in' => null, 'check_out' => null,
            'overtime' => 0, 'ot_status' => null, 'source' => 'manual',
        ]);

        $response = $this->get("/absensi?month={$matrixMonth}&matrix_month={$matrixMonth}");
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->where('matrixMonth', $matrixMonth)
            ->where('matrix.month', $matrixMonth)
            ->where('matrix.rows', function ($rows) use ($crew, $monday, $tuesday, $wednesday, $matrixMonth) {
                $row = collect($rows)->firstWhere('key', 'abk:'.$crew->id);
                if (! $row) {
                    return false;
                }
                $mon = $row['by_date'][$monday->toDateString()] ?? null;
                $tue = $row['by_date'][$tuesday->toDateString()] ?? null;
                $wed = $row['by_date'][$wednesday->toDateString()] ?? null;

                return $row['present'] === 2
                    && $row['absent'] === 1
                    && (float) $row['hours'] === 20.0
                    && (float) $row['overtime'] === 1.5
                    && $mon && (float) $mon['hours'] === 10.0 && (float) $mon['overtime'] === 1.0
                    && $tue && (float) $tue['overtime'] === 0.5
                    && $wed && $wed['status'] === 'Sakit';
            })
        );
        $this->get("/absensi/export-matrix?month={$matrixMonth}")->assertOk();

        // Rekap harian: jam kerja khusus karyawan (09:00-16:00), telat 30 menit, lewat jam pulang 90 menit.
        $crew->update(['work_start' => '09:00', 'work_end' => '16:00']);
        $this->put("/sdm/abk/{$crew->id}", [
            'name' => $crew->name, 'rank' => $crew->rank, 'base_salary' => (float) $crew->base_salary,
            'status' => $crew->status, 'employment_type' => $crew->employment_type ?? 'PKWT',
            'work_start' => '09:00', 'work_end' => '16:00',
        ])->assertSessionHas('success');
        $this->assertSame('09:00', $crew->fresh()->work_start);

        $today = now()->toDateString();
        Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->whereDate('date', $today)->delete();
        Attendance::create([
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => $today,
            'shift' => 'Pagi', 'status' => 'Hadir', 'check_in' => '09:30', 'check_out' => '17:30',
            'overtime' => 0, 'ot_status' => null, 'source' => 'manual',
        ]);

        $this->get("/absensi?date={$today}&month=".substr($today, 0, 7))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attendance/Index')
                ->where('dailyRows', function ($rows) use ($crew, $today) {
                    $row = collect($rows)->firstWhere('employee_key', 'abk:'.$crew->id);
                    if (! $row) {
                        return false;
                    }

                    return $row['late_min'] === 30
                        && $row['early_min'] === 0
                        && $row['overtime_min'] === 90
                        && $row['net_min'] === 480
                        && in_array('late', $row['flags'], true)
                        && in_array('overtime', $row['flags'], true)
                        && $row['work_start'] === '09:00'
                        && $row['work_end'] === '16:00';
                })
            );

        // Manual harian: simpan tanggal yang sama via endpoint PUT memperbarui baris yang ada (bukan duplikat).
        $row = Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->whereDate('date', $today)->firstOrFail();
        $this->put("/absensi/{$row->id}", [
            'employee_type' => 'abk', 'employee_id' => $crew->id, 'date' => $today,
            'status' => 'Hadir', 'check_in' => '09:00', 'check_out' => '16:00', 'overtime' => 1.5,
        ])->assertSessionHas('success');
        $this->assertSame(1, Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->whereDate('date', $today)->count());
        $this->assertSame('09:00', $row->fresh()->check_in);
        $this->assertSame(1.5, (float) $row->fresh()->overtime);
    }

    public function test_attendance_devices_api_ingest_linking_commands_and_csv_import(): void
    {
        $this->loginAdmin();
        $crew = Crew::where('status', 'aktif')->firstOrFail();
        $employee = OfficeEmployee::firstOrFail();

        // 1. Daftarkan alat API.
        $this->post('/absensi/devices', ['device_type' => 'api', 'device_id' => 'gudang-01'])
            ->assertSessionHas('success');
        $device = \App\Models\AttendanceDevice::where('device_id', 'gudang-01')->firstOrFail();
        $this->assertSame('api', $device->protocol);
        $this->assertNotEmpty($device->api_key);

        $this->get('/absensi?view=mesin')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->where('initialView', 'mesin')
            ->has('devices', 1)
            ->where('devices.0.device_id', 'gudang-01')
        );

        // 2. Ingest tanpa API key yang benar ditolak.
        $this->postJson('/api/attendance/ingest', ['device_id' => 'gudang-01', 'punches' => []])
            ->assertStatus(401);

        // 3. Ingest scan masuk dari user mesin yang belum terhubung -> log pending.
        $this->withHeaders(['x-device-key' => $device->api_key])
            ->postJson('/api/attendance/ingest', [
                'punches' => [[
                    'user_id' => '7', 'user_name' => 'Operator Mesin',
                    'timestamp' => '2026-12-15 07:45:00', 'type' => 'in',
                ]],
            ])->assertOk()->assertJsonPath('data.pending', 1);

        $log = \App\Models\AttendanceDeviceLog::where('device_id', 'gudang-01')->firstOrFail();
        $this->assertSame('pending', $log->status);
        $this->assertDatabaseHas('attendance_device_users', ['device_id' => 'gudang-01', 'user_id' => '7', 'user_name' => 'Operator Mesin']);

        $this->get('/absensi?view=log_mesin')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('deviceLogs.summary.pending', 1)
            ->has('deviceLogs.rows', 1)
        );

        // 4. Hubungkan ID mesin ke karyawan -> scan pending diproses ulang menjadi absensi.
        $this->post('/absensi/device-users/link', [
            'device_id' => 'gudang-01', 'user_id' => '7', 'employee_key' => 'abk:'.$crew->id,
        ])->assertSessionHas('success');
        $log->refresh();
        $this->assertSame('reprocessed', $log->status);
        $this->assertSame('abk:'.$crew->id, $log->employee_type.':'.$log->employee_id);
        $att = Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->whereDate('date', '2026-12-15')->firstOrFail();
        $this->assertSame('Hadir', $att->status);
        $this->assertSame('07:45', $att->check_in);
        $this->assertNull($att->check_out);
        $this->assertSame('device', $att->source);
        $this->assertSame(['07:45'], $att->taps);

        // 5. Ingest scan pulang -> absensi diperbarui otomatis (scan > 30 menit = pulang).
        $this->withHeaders(['x-device-key' => $device->api_key])
            ->postJson('/api/attendance/ingest', [
                'punches' => [[
                    'user_id' => '7', 'timestamp' => '2026-12-15 17:05:00', 'type' => 'out',
                ]],
            ])->assertOk()->assertJsonPath('data.accepted', 1);
        $att->refresh();
        $this->assertSame('07:45', $att->check_in);
        $this->assertSame('17:05', $att->check_out);
        $this->assertSame(2, (int) $att->scan_count);

        $this->get('/absensi?view=users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('deviceLogs.summary.accepted', 1)
            ->where('deviceLogs.summary.reprocessed', 1)
            ->has('deviceEmployees')
            ->has('deviceUsers')
            ->where('unlinkedEmployeeCount', fn ($v) => $v > 0)
        );

        // 6. Push user ke mesin + antrean perintah & polling perintah oleh mesin.
        $this->post("/absensi/devices/{$device->id}/push-user", [
            'employee_key' => 'karyawan:'.$employee->id, 'user_id' => '12',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('attendance_device_users', [
            'device_id' => 'gudang-01', 'user_id' => '12', 'employee_type' => 'karyawan', 'employee_id' => $employee->id,
        ]);
        $this->post("/absensi/devices/{$device->id}/action", ['action' => 'sync_time'])->assertSessionHas('success');
        $poll = $this->withHeaders(['x-device-key' => $device->api_key])
            ->getJson('/api/attendance/device/gudang-01/commands')->assertOk()->json('data.commands');
        $this->assertNotEmpty($poll);
        $codes = array_column($poll, 'code');
        $this->assertContains('PUSH_USER', $codes);
        $this->assertContains('SYNC_TIME', $codes);
        $secondPoll = $this->withHeaders(['x-device-key' => $device->api_key])
            ->getJson('/api/attendance/device/gudang-01/commands')->assertOk()->json('data.commands');
        $this->assertCount(0, $secondPoll);

        // 7. Impor CSV punch: employeeNo,timestamp,type (in/out).
        $this->post('/absensi/import', ['punches' => [
            ['employee_no' => 'abk:'.$crew->id, 'timestamp' => '2026-12-14 08:00:00', 'type' => 'in'],
            ['employee_no' => 'abk:'.$crew->id, 'timestamp' => '2026-12-14 17:10:00', 'type' => 'out'],
            ['employee_no' => 'NIK-TIDAK-DIKENAL', 'timestamp' => '2026-12-14 08:00:00', 'type' => 'in'],
        ]])->assertSessionHas('success');
        $csvAtt = Attendance::where('employee_type', 'abk')->where('employee_id', $crew->id)->whereDate('date', '2026-12-14')->firstOrFail();
        $this->assertSame('Hadir', $csvAtt->status);
        $this->assertSame('08:00', $csvAtt->check_in);
        $this->assertSame('17:10', $csvAtt->check_out);
        $this->assertSame('csv', $csvAtt->source);
    }

    public function test_finance_rab_closing_invoice_reference_fields_and_efaktur(): void
    {
        $this->loginAdmin();

        // RAB + realisasi dari jurnal debit akun.
        $acc = Account::where('code', '5200')->firstOrFail();
        $period = now()->format('Y-m');
        $this->post('/keuangan/rab', [
            'name' => 'RAB Operasional', 'period' => $period, 'notes' => 'Uji',
            'lines' => [['account_id' => $acc->id, 'description' => 'Anggaran gaji', 'amount' => 2000000]],
        ])->assertSessionHas('success');
        $budget = Budget::firstOrFail();
        $this->post('/keuangan/jurnal', [
            'entry_date' => now()->toDateString(), 'memo' => 'Beban gaji uji RAB',
            'lines' => [
                ['account' => '5200', 'debit' => '250000', 'credit' => ''],
                ['account' => '1001', 'debit' => '', 'credit' => '250000'],
            ],
        ])->assertSessionHas('success');

        $start = now()->startOfMonth()->toDateString();
        $end = now()->endOfMonth()->toDateString();
        $expectedReal = (float) JournalLine::where('account_id', $acc->id)
            ->whereHas('entry', fn ($q) => $q->whereDate('entry_date', '>=', $start)->whereDate('entry_date', '<=', $end))
            ->sum('debit');
        $jsonNum = fn ($v) => $v == floor($v) ? (int) $v : $v;
        $this->get("/keuangan?tab=rab&period={$period}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Index')
            ->where('rabBudgets.0.name', 'RAB Operasional')
            ->where('rabBudgets.0.real', $jsonNum($expectedReal))
            ->where('rabBudgets.0.remain', $jsonNum(2000000 - $expectedReal))
        );

        // Invoice dengan jasa/material split, PPN 12% x DPP 11/12, PPh jasa, DP & retensi.
        $customer = \App\Models\Customer::firstOrFail();
        $this->post('/keuangan/invoice', [
            'customer_id' => $customer->id, 'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(), 'pph23' => true,
            'ppn_rate' => 12, 'dp_applied' => 1000000, 'retention_pct' => 5,
            'nsfp' => 'NSFP-UJI-001', 'tax_invoice_no' => '010.045-UJI', 'tax_invoice_date' => now()->toDateString(),
            'items' => [
                ['description' => 'Jasa Uji', 'qty' => 1, 'price' => 10000000, 'kind' => 'jasa'],
                ['description' => 'Material Uji', 'qty' => 1, 'price' => 2000000, 'kind' => 'material'],
            ],
        ])->assertSessionHas('success');
        $invoice = Invoice::latest('id')->firstOrFail();
        $this->assertEquals(12000000.0, (float) $invoice->subtotal);
        $this->assertEquals(10000000.0, (float) $invoice->jasa_total);
        $this->assertEquals(2000000.0, (float) $invoice->material_total);
        $this->assertEquals(11000000.0, (float) $invoice->dpp);
        $this->assertEquals(1320000.0, (float) $invoice->ppn_amount);
        $this->assertEquals(200000.0, (float) $invoice->pph23_amount);
        $this->assertEquals(600000.0, (float) $invoice->retention_amount);
        $this->assertEquals(11520000.0, (float) $invoice->total);
        $entry = JournalEntry::where('source_type', 'invoice')->where('source_id', $invoice->id)->firstOrFail();
        $this->assertEquals((float) $entry->lines()->sum('debit'), (float) $entry->lines()->sum('credit'), 0.01);

        $this->get('/keuangan/pajak/efaktur?period='.$period)->assertOk();

        // Tutup buku: snapshot arsip & kunci jurnal periode.
        $prev = now()->subMonth()->format('Y-m');
        $prevDate = now()->subMonth()->toDateString();
        $this->post('/keuangan/tutup-buku', ['period' => $prev, 'type' => 'month'])->assertSessionHas('success');
        $closure = PeriodClosure::where('period', $prev)->where('status', 'closed')->firstOrFail();
        $this->assertNotNull($closure->snapshot);
        $this->assertArrayHasKey('labaRugi', $closure->snapshot);
        $this->assertArrayHasKey('kasBank', $closure->snapshot);
        $this->get('/keuangan?tab=tutup_buku')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Index')
            ->has('periodClosures')
        );

        // Jurnal baru di periode tertutup harus ditolak.
        $this->post('/keuangan/jurnal', [
            'entry_date' => $prevDate, 'memo' => 'Jurnal saat terkunci',
            'lines' => [
                ['account' => '1001', 'debit' => '10000', 'credit' => ''],
                ['account' => '4300', 'debit' => '', 'credit' => '10000'],
            ],
        ])->assertSessionHas('error');

        $this->post("/keuangan/tutup-buku/{$closure->id}/buka")->assertSessionHas('success');
        $this->assertSame('reopened', $closure->fresh()->status);
        $this->post('/keuangan/jurnal', [
            'entry_date' => $prevDate, 'memo' => 'Jurnal setelah dibuka',
            'lines' => [
                ['account' => '1001', 'debit' => '10000', 'credit' => ''],
                ['account' => '4300', 'debit' => '', 'credit' => '10000'],
            ],
        ])->assertSessionHas('success');

        $this->put("/keuangan/rab/{$budget->id}", [
            'name' => 'RAB Operasional Revisi', 'period' => $period, 'notes' => 'Revisi',
            'lines' => [['account_id' => $acc->id, 'description' => 'Anggaran gaji revisi', 'amount' => 1500000]],
        ])->assertSessionHas('success');
        $this->assertSame('RAB Operasional Revisi', $budget->fresh()->name);
        $this->delete("/keuangan/rab/{$budget->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('budgets', ['id' => $budget->id]);
    }

    public function test_bbm_pos_filters_export_and_reversal(): void
    {
        $this->loginAdmin();
        $this->post('/inventory/bbm/products', [
            'code' => 'BBM-UJI-DEL', 'name' => 'Solar Uji Hapus', 'unit' => 'Liter',
            'price_per_liter' => 10000, 'cost_per_liter' => 8000, 'stock_liters' => 100, 'min_stock' => 10,
        ])->assertSessionHas('success');
        $product = BbmProduct::where('code', 'BBM-UJI-DEL')->firstOrFail();

        $this->post('/inventory/bbm/transactions', [
            'bbm_product_id' => $product->id, 'type' => 'purchase', 'date' => now()->toDateString(),
            'qty_liters' => 50, 'price_per_liter' => 8500, 'party_name' => 'Supplier Uji',
        ])->assertSessionHas('success');
        $purchase = BbmTransaction::where('type', 'purchase')->latest('id')->firstOrFail();
        $this->assertEquals(150.0, (float) $product->fresh()->stock_liters);

        $this->post('/inventory/bbm/transactions', [
            'bbm_product_id' => $product->id, 'type' => 'sale', 'date' => now()->toDateString(),
            'qty_liters' => 20, 'price_per_liter' => 10000, 'party_name' => 'Pembeli Uji', 'payment_method' => 'cash',
        ])->assertSessionHas('success');
        $sale = BbmTransaction::where('type', 'sale')->latest('id')->firstOrFail();
        $this->assertEquals(130.0, (float) $product->fresh()->stock_liters);

        $this->get("/inventory?tab=bbm&type=sale&product_id={$product->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Inventory/Index')
            ->has('bbm.transactions', 1)
            ->where('bbm.summary.filter_sales_liters', 20)
        );
        $this->get("/inventory/bbm/export?type=sale&product_id={$product->id}")->assertOk();

        $this->delete("/inventory/bbm/transactions/{$sale->id}")->assertSessionHas('success');
        $this->assertEquals(150.0, (float) $product->fresh()->stock_liters);
        $this->delete("/inventory/bbm/transactions/{$purchase->id}")->assertSessionHas('success');
        $this->assertEquals(100.0, (float) $product->fresh()->stock_liters);
        $this->assertDatabaseMissing('bbm_transactions', ['id' => $sale->id]);
    }
}
