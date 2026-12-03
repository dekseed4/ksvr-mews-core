<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\MilitaryUnit;
use App\Models\MilitaryDischarge;
use Illuminate\Http\Request;

class MilitaryDischargeController extends Controller
{
    // โครงสร้างเริ่มต้นของตารางเอกสาร 7 ช่อง x 3 ขั้นตอน
    public static function defaultMatrix(): array
    {
        $emptyRow = [
            'medical_history'    => '',
            'old_hospital_cert'  => '-',
            'camp_hospital_cert' => '',
            'unit_memo'          => '',
            'military_profile'   => '',
            'photos_6'           => '',
            'form_p25'           => '',
            'remark'             => '',
        ];

        return [
            'unit_received' => $emptyRow,
            'unit_sent'     => $emptyRow,
            'med_sent_spn'  => $emptyRow,
            'spn_delivered_sd6' => $emptyRow,
        ];
    }

    public function index(Request $request)
    {
        $batches = Patient::whereNotNull('intake_batch')
            ->where('intake_batch', '!=', '')
            ->distinct()
            ->pluck('intake_batch')
            ->sortDesc();

        $defaultBatch = $batches->first() ?? '1/69';
        $selectedBatch = $request->input('intake_batch', $defaultBatch);
        $statusFilter = $request->input('status', '');

        $query = MilitaryDischarge::with(['patient.militaryUnit', 'militaryUnit'])
            ->orderBy('created_at', 'desc');

        if ($selectedBatch !== 'all') {
            $query->where('intake_batch', $selectedBatch);
        }
        if (!empty($statusFilter)) {
            $query->where('process_status', $statusFilter);
        }

        $discharges = $query->get();

        // คำนวณสถิติ KPI
        $allInBatchQuery = MilitaryDischarge::query();
        if ($selectedBatch !== 'all') {
            $allInBatchQuery->where('intake_batch', $selectedBatch);
        }
        $allInBatch = $allInBatchQuery->get();

        $mentalTotal   = $allInBatch->filter(fn ($dc) => self::isMentalDiagnosis($dc->diagnosis_text))->count();
        $physicalTotal = $allInBatch->count() - $mentalTotal;

        $summary = [
            'total'      => $allInBatch->count(),
            'physical'   => $physicalTotal,
            'mental'     => $mentalTotal,
            'preparing'  => $allInBatch->where('process_status', 'preparing')->count(),
            'unit_sent'  => $allInBatch->where('process_status', 'unit_sent')->count(),
            'completed'  => $allInBatch->where('process_status', 'completed')->count(),
            'discharged' => $allInBatch->filter(fn ($dc) => self::isFullyDischarged($dc))->count(),
        ];

        // ดึงรายชื่อพลทหารในผลัดสำหรับค้นหาเพื่อเพิ่มเคสนำปลด
        $patientsQuery = Patient::with('militaryUnit')->orderBy('first_name');
        if ($selectedBatch !== 'all') {
            $patientsQuery->where('intake_batch', $selectedBatch);
        }
        $batchPatients = $patientsQuery->get([
            'id', 'cid', 'hn', 'rank', 'first_name', 'last_name', 
            'military_unit_id', 'battalion', 'intake_batch',
            'chronic_disease_status', 'chronic_disease_detail'
        ]);

        // รายชื่อพลทหารที่มีโรคประจำตัวแต่ยังไม่ได้อยู่ในทะเบียนนำปลด (เพื่อแนะนำด่วน)
        $existingPatientIds = $allInBatch->pluck('patient_id')->toArray();
        $suggestedChronicPatients = $batchPatients->filter(function ($pt) use ($existingPatientIds) {
            return in_array($pt->chronic_disease_status, ['yes', 'other']) && !in_array($pt->id, $existingPatientIds);
        })->values();

        return view('backend.military_discharges.index', compact(
            'batches', 'selectedBatch', 'statusFilter',
            'discharges', 'summary', 'batchPatients', 'suggestedChronicPatients'
        ));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'patient_id'           => 'required|exists:patients,id',
            'diagnosis_text'       => 'required|string|max:255',
            'hospital_coordinator' => 'required|string|max:255',
            'unit_coordinator'     => 'nullable|string|max:255',
        ], [
            'patient_id.required'           => 'กรุณาค้นหาและคลิกเลือกรายชื่อพลทหารที่ต้องการนำปลด',
            'diagnosis_text.required'       => 'กรุณาระบุโรควินิจฉัยที่ใช้ในการนำปลดทหาร',
            'hospital_coordinator.required' => 'กรุณาระบุชื่อและเบอร์โทรผู้ประสานงาน รพ.ค่ายกฤษณ์สีวะรา',
        ]);

        $patient = Patient::findOrFail($data['patient_id']);

        $existing = MilitaryDischarge::where('patient_id', $patient->id)->first();
        if ($existing) {
            return back()->with('error', "พลฯ {$patient->first_name} มีรายชื่ออยู่ในทะเบียนเอกสารนำปลดทหารแล้วครับ");
        }

        MilitaryDischarge::create([
            'patient_id'           => $patient->id,
            'military_unit_id'     => $patient->military_unit_id,
            'intake_batch'         => $patient->intake_batch ?: '1/69',
            'diagnosis_text'       => $data['diagnosis_text'],
            'process_status'       => 'preparing',
            'documents_matrix'     => self::defaultMatrix(),
            'hospital_coordinator' => $data['hospital_coordinator'] ?: 'ร.อ.หญิง จริยา ลินโพธิ์สาน โทร. 0887976378',
            'unit_coordinator'     => $data['unit_coordinator'] ?? null,
            'recorded_by'          => auth()->id(),
        ]);

        return back()->with('success', "ขึ้นทะเบียนเอกสารนำปลดทหารของ {$patient->rank}{$patient->first_name} เรียบร้อยแล้ว");
    }

    public function update(Request $request, $id)
    {
        $discharge = MilitaryDischarge::findOrFail($id);

        $request->validate([
            'diagnosis_text'       => 'required|string|max:255',
            'process_status'       => 'required|in:preparing,unit_sent,completed,discharged',
            'hospital_coordinator' => 'nullable|string|max:255',
            'unit_coordinator'     => 'nullable|string|max:255',
            'matrix'               => 'nullable|array',
        ]);

        $discharge->update([
            'diagnosis_text'       => $request->diagnosis_text,
            'process_status'       => $request->process_status,
            'documents_matrix'     => $request->input('matrix', self::defaultMatrix()),
            'hospital_coordinator' => $request->hospital_coordinator,
            'unit_coordinator'     => $request->unit_coordinator,
        ]);

        if (self::isFullyDischarged($discharge)) {
            $msg = 'บันทึกเรียบร้อยแล้ว! อัปเดตสถานะเป็น "ปลดทหารเรียบร้อย" และซิงก์ยอดเข้าหน้ารายงานประจำวันแล้ว';
        } elseif ($request->process_status === 'discharged') {
            $msg = 'บันทึกสถานะข้อ 4 แล้ว แต่ยังไม่นับยอด "ปลดแล้ว" ในรายงานประจำวัน กรุณากรอกข้อมูลในช่อง "หมายเหตุ(ครบ)" ของแถว แผนก ศปน. ส่งมอบ สด.6 ด้วยครับ';
        } else {
            $msg = 'บันทึกการอัปเดตตารางเอกสารนำปลดทหารเรียบร้อยแล้ว!';
        }

        return back()->with('success', $msg);

    }

    public function destroy($id)
    {
        $discharge = MilitaryDischarge::findOrFail($id);
        $discharge->delete();

        return back()->with('success', 'ลบรายการออกจากทะเบียนนำปลดทหารเรียบร้อยแล้ว');
    }

    /**
     * ตรวจสอบเงื่อนไข "ปลดทหารเรียบร้อย":
     * 1) สถานะภาพรวมเลือกเป็นข้อ 4 (discharged: แผนก ศปน. ส่งมอบ สด.6 ให้หน่วยฝึกทหารใหม่)
     * 2) มีการบันทึกข้อความ/วันที่ในช่อง "หมายเหตุ(ครบ)" ของแถว spn_delivered_sd6 (ไม่ใช่ค่าว่างหรือ "-")
     */
    public static function isFullyDischarged(MilitaryDischarge $discharge): bool
    {
        if ($discharge->process_status !== 'discharged') {
            return false;
        }

        $matrix = is_array($discharge->documents_matrix)
            ? $discharge->documents_matrix
            : (is_string($discharge->documents_matrix) ? (json_decode($discharge->documents_matrix, true) ?: []) : []);

        $sd6Remark = trim((string) ($matrix['spn_delivered_sd6']['remark'] ?? ''));

        return $sd6Remark !== '' && $sd6Remark !== '-';
    }

    /**
     * ตรวจสอบกลุ่มโรคเพื่อแยก "ปลดทางสุขภาพจิต" vs "ปลดทางกาย" (ใช้เงื่อนไขเดียวกับหน้ารายงานประจำวัน)
     */
    public static function isMentalDiagnosis(?string $dxText): bool
    {
        $t = mb_strtolower(trim((string) $dxText));
        if (str_contains($t, '[ปลดทางกาย]')) return false;
        if (str_contains($t, '[ปลดทางสุขภาพจิต]')) return true;

        $keywords = [
            'จิต', 'ซึมเศร้า', 'เครียด', 'ปรับตัว', 'สติปัญญา', 'สมาธิสั้น', 'ออทิสติก',
            'สารเสพติด', 'ถอนพิษ', 'ทำร้ายตัวเอง', 'ประสาทหลอน', 'หลงผิด', 'ไบโพลาร์',
            'อารมณ์สองขั้ว', 'วิตกกังวล', 'แพนิค', 'นอนไม่หลับเรื้อรัง',
            'psych', 'depress', 'schizo', 'bipolar', 'anxiety', 'adjustment',
            'mental', 'intellectual', 'autis', 'adhd', 'substance', 'sedative',
            'hypnotic', 'amphet', 'cannabis', 'alcohol', 'delusion', 'hallucin',
            'mdd', 'ptsd', 'mania', 'manic', 'panic', 'suicid', 'paranoi', 'retardation',
        ];

        foreach ($keywords as $kw) {
            if (str_contains($t, $kw)) return true;
        }

        return (bool) preg_match('/\bf[0-9]{2}(\.[0-9]+)?\b/i', $t);
    }
}