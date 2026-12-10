<?php

namespace App\Models\CustomModels;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

class t_cuti extends \App\Models\BasicModels\t_cuti
{
    private $helper;
    public function __construct()
    {
        parent::__construct();
        $this->helper = getCore("Helper");
    }

    public $fileColumns = [
        'attachment'
    ];

    public $createAdditionalData = ["creator_id" => "auth:id"];
    public $updateAdditionalData = ["last_editor_id" => "auth:id"];

    public function transformRowData( array $row )
    {
        $approval = generate_approval_log::where('trx_table', 't_cuti')->where('trx_id', $row['id']) ->orderBy('created_at', 'desc')->value('action_note');
        return array_merge( $row, [
            'approval_note' => $approval ?? '-'
        ] );
    }

    

    private function hitungHari($from, $to)
    {
        $dateFrom = $from instanceof Carbon ? $from->copy()->startOfDay() : Carbon::parse($from)->startOfDay();
        $dateTo = $to instanceof Carbon ? $to->copy()->startOfDay() : Carbon::parse($to)->startOfDay();

        if ($dateFrom->gt($dateTo)) {
            return 0;
        }

        $period = CarbonPeriod::create($dateFrom, $dateTo);
        $weeklyHolidays = \App\Cores\Helper::getWeeklyHolidayDaysOfWeek();
        $tanggalMerah = \DB::table('m_libur_nasional')
            ->where('is_active', true)
            ->whereBetween('tanggal', [$dateFrom->format('Y-m-d'), $dateTo->format('Y-m-d')])
            ->pluck('tanggal')
            ->map(function ($t) {
                return Carbon::parse($t)->format('Y-m-d');
            })
            ->flip()
            ->all();

        $businessDays = 0;

        foreach ($period as $date) {
            if (!in_array($date->dayOfWeek, $weeklyHolidays, true) && !isset($tanggalMerah[$date->format('Y-m-d')])) {
                $businessDays++;
            }
        }

        return $businessDays;
    }

    public function custom_hitungHari($req)
    {
        $from = $req->date_from;
        $to = $req->date_to;
        if (app()->request->header("Source") == "mobile") {
            $dateFrom = Carbon::parse($from);
            $dateTo = Carbon::parse($to);
        } else {
            $dateFrom = Carbon::createFromFormat('d/m/Y', $from);
            $dateTo = Carbon::createFromFormat('d/m/Y', $to);
        }

        return $this->hitungHari($dateFrom, $dateTo);
    }

    private function hitungMenit($from, $to) {
        $dateFrom = Carbon::parse($from);
        $dateTo = Carbon::parse($to);

        // Calculate the difference in minutes for datetime range
        $minutesDifference = $dateFrom->diffInMinutes($dateTo);

        return $minutesDifference;
    }

    public function createBefore($model, $arrayData, $metaData, $id = null)
    {   
        if (empty($arrayData['m_kary_id'])) {
            return [
                "errors" => ["Karyawan harus dipilih / Akun ini tidak tersambung dengan data karyawan manapun !"]
            ];
        }

        if (empty($arrayData['alasan_id'])) {
            return [
                "errors" => ['Alasan Harus Diisi']
            ];
        }

        $interval = null;
        $interval_min = null;

        if (isset($arrayData['date_from']) && isset($arrayData['date_to']) && (!isset($arrayData['time_from']) || $arrayData['time_from'] === null || $arrayData['time_from'] === '') && (!isset($arrayData['time_to']) || $arrayData['time_to'] === null || $arrayData['time_to'] === '')) {
            $interval = @$this->hitungHari($arrayData['date_from'], $arrayData['date_to']) ?? 1;
        }

        if (isset($arrayData['time_from']) && isset($arrayData['time_to'])) {
            $interval_min = @$this->hitungMenit($arrayData['time_from'], $arrayData['time_to']) ?? 1;
        }

        
        $newArrayData = array_merge($arrayData, [
            "nomor" => $this->helper->generateNomor("KODE CUTI"),
            "interval" => $interval,
            "interval_min" => $interval_min
        ]);
        if (app()->request->header("Source") == "mobile") {
            $newArrayData = array_merge($newArrayData, [
                "status" => "IN APPROVAL",
                "interval" => @$interval,
                "interval_min" => @$interval_min
            ]);
        } else {
            $newArrayData["status"] = "DRAFT";
        }

        return [
            "model" => $model,
            "data" => $newArrayData,
            // "errors" => ['error1']
        ];
    }

    public function updateBefore( $model, $arrayData, $metaData, $id=null )
    {
        $existing = $id ? t_cuti::find($id) : null;
        if ($existing && in_array(strtoupper((string) $existing->status), ['APPROVED', 'CANCELLED'])) {
            return [
                "errors" => ["Data cuti dengan status {$existing->status} tidak dapat diubah"]
            ];
        }

        $interval = null;
        $interval_min = null;

        if (isset($arrayData['date_from']) && isset($arrayData['date_to']) && (!isset($arrayData['time_from']) || $arrayData['time_from'] === null || $arrayData['time_from'] === '') && (!isset($arrayData['time_to']) || $arrayData['time_to'] === null || $arrayData['time_to'] === '')) {
            $interval = @$this->hitungHari($arrayData['date_from'], $arrayData['date_to']) ?? 1;
        }

        if (isset($arrayData['time_from']) && isset($arrayData['time_to'])) {
            $interval_min = @$this->hitungMenit($arrayData['time_from'], $arrayData['time_to']) ?? 1;
        }

        if (app()->request->header("Source") == "mobile") {
            $data = t_cuti::where('id', $id)->first();
            if($data["status"] === 'REVISED'){
                $status = 'IN APPROVAL';
            }
        }
        $newArrayData  = array_merge( $arrayData,[
            'status' => @$status ?? @$arrayData['status'],
            "interval" =>@ $interval ?? @$arrayData['interval'],
            "interval_min" => @$interval_min ?? @$arrayData['interval_min'] 
        ]);


        return [
            "model"  => $model,
            "data"   => $newArrayData,
            // "errors" => ['error1']
        ];
    }

 
    

    public function createAfter($model, $arrayData, $metaData, $id = null)
    {
        if (app()->request->header("Source") == "mobile") {
            $app = $this->createAppTicket($model->id);
        }
    }

    public function updateAfterTransaction( $newdata, $olddata, $data, $meta )
    {
        if (app()->request->header("Source") == "mobile") {
            $app = $this->createAppTicket($newdata['id']);  
        }
    }

    public function custom_send_approval()
    {
        $app = $this->createAppTicket(req("id"));
        if (!$app) {
            return $this->helper->customResponse(
                "Terjadi kesalahan, coba kembali nanti",
                400
            );
        }

        if (app()->request->header("Source") != "mobile") {
            $spd = t_cuti::find(req("id"));
            if ($spd) {
                $spd->update([
                    "status" => "IN APPROVAL",
                ]);
            }
        }

        return $this->helper->customResponse(
            "Permintaan approval berhasil dibuat"
        );
    }

    public function public_tes($req)
    {
        $id = "4";
        $data = t_cuti::where('id', (int)$id)->first();
        return $data;
    }

    // public function updateAfter( $model, $arrayData, $metaData, $id=null )
    // {
    //     if (app()->request->header("Source") == "mobile") {
    //         $data = t_cuti::where('id', 4)->first();
    //         if(@$data) { 
    //             dd($data);
    //             }
    //         if(@$data->status === 'REVISED'){
    //             $status = 'IN APPROVAL';
    //             $app = $this->createAppTicket($id);
    //              if (!$app) {
    //                 return $this->helper->customResponse(
    //                     "Approval tidak tersedia untuk atribut user anda",
    //                     400
    //                 );
    //             }
    //         }
    //     }
    //     $newArrayData = $arrayData;
    //     if(@$status){
    //         $newArrayData  = array_merge( $newArrayData,[
    //             'status' => $status 
    //         ]);
    //     }

    //     return [
    //         "model"  => $model,
    //         "data"   => $newArrayData,
    //         // "errors" => ['error1']
    //     ];
    // }
    

    private function createAppTicket($id)
    {
        $tempId = $id;
        $trx = \DB::table('t_cuti')->find($tempId);
        $conf = [
            "app_name" => "APPROVAL CUTI",
            "trx_id" => $trx->id,
            "trx_table" => $this->getTable(),
            "trx_name" => "Pengajuan Cuti",
            "form_name" => "t_cuti",
            "trx_nomor" => $trx->nomor,
            "trx_date" => Date("Y-m-d"),
            "trx_creator_id" => $trx->creator_id,
        ];

        $app = $this->helper->approvalCreateTicket($conf);
        if ($app) {
            return true;
        } else {
            return false;
        }
    }

    // public function custom_post ($request) {
    //     $data = t_cuti::find($request->$id);
    //     if (!$data) {
    //         return response()->json(['message' => 'Data not found'], 404);
    //     }
    //     if ($data->status === 'DRAFT') {
    //         // Change the status to post
    //         $data->update([
    //             "status" => "POSTED"
    //             ]);
    //         // $data->status = 'POSTED';
    //         // $data->save();
    //         return response()->json(['message' => 'DRAFT status changed to "POSTED"']);
    //     } else {
    //         // If the status is not draft, return a message
    //         return response()->json(['message' => 'POSTED status is not "DRAFT"'], 400);
    //     }
    // }

    

    public function custom_progress($req)
    {
        // Start a database transaction
        \DB::beginTransaction();

        try {
            $conf = [
                "app_id" => $req->id,
                "app_type" => $req->type, // APPROVED, REVISED, REJECTED,
                "app_note" => $req->note, // alasan approve
            ];

            $app = $this->helper->approvalProgress($conf, true);
            if ($app->status) {
                $data = $this->find($app->trx_id);
                if ($app->finish) {
                    $data->update([
                        "status" => $req->type
                    ]);
                   
                } else {
                    $data->update([
                        "status" => "IN APPROVAL",
                    ]);
                }
            }

            \DB::commit();

            return $this->helper->customResponse("Proses approval berhasil");
        } catch (\Exception $e) {
            \DB::rollback();
            return $this->helper->responseCatch($e);
        }
    }


    public function custom_detail($req)
    {
        $id = $req->id ?? 66;
        $data = $this->helper->approvalDetail($id);
        return $this->helper->customResponse("OK", 200, $data);
    }
    public function custom_log($req)
    {
        $conf = [
            "trx_id" => $req->id ?? 0,
            "trx_table" => $this->getTable(),
        ];
        $data = $this->helper->approvalLog($conf);
        return response($data);
    }

    public function custom_cancel($req)
    {
        if (strtolower((string) app()->request->header("Source")) === "mobile") {
            return $this->helper->customResponse(
                "Pembatalan cuti hanya dapat dilakukan melalui web oleh HR/Admin",
                403
            );
        }

        $user = auth()->user();
        $userId = $user->id ?? 0;

        $isSuperadmin = \DB::table("m_role_access as mra")
            ->join("m_role as mr", "mr.id", "=", "mra.m_role_id")
            ->where("mra.user_id", $userId)
            ->where("mr.is_superadmin", true)
            ->exists();

        if (!$isSuperadmin) {
            return $this->helper->customResponse(
                "Anda tidak memiliki akses untuk membatalkan cuti",
                403
            );
        }

        $id = $req->id ?? null;
        if (!$id) {
            return $this->helper->customResponse("ID cuti wajib diisi", 422);
        }

        $cuti = $this->find($id);
        if (!$cuti) {
            return $this->helper->customResponse("Data cuti tidak ditemukan", 404);
        }

        if (strtoupper((string) $cuti->status) !== "APPROVED") {
            return $this->helper->customResponse(
                "Hanya cuti dengan status APPROVED yang dapat dibatalkan",
                422
            );
        }

        $note = trim((string) ($req->note ?? ""));
        if ($note === "") {
            return $this->helper->customResponse("Alasan pembatalan wajib diisi", 422);
        }
        if (mb_strlen($note) > 190) {
            return $this->helper->customResponse(
                "Alasan pembatalan maksimal 190 karakter",
                422
            );
        }

        // Batas maksimal pembatalan adalah H-1 sebelum tanggal awal cuti
        $today = Carbon::today();
        $dateFrom = Carbon::parse($cuti->date_from)->startOfDay();
        if ($today->gte($dateFrom)) {
            return $this->helper->customResponse(
                "Pembatalan cuti maksimal H-1 sebelum tanggal awal cuti (" . $dateFrom->format("d/m/Y") . ")",
                422
            );
        }

        $isFinalGaji = \DB::table("t_final_gaji_det_rincian as r")
            ->join("t_final_gaji_det as d", "d.id", "=", "r.t_final_gaji_det_id")
            ->where("r.t_cuti_id", $cuti->id)
            ->exists();

        if ($isFinalGaji) {
            return $this->helper->customResponse(
                "Cuti tidak dapat dibatalkan karena sudah masuk ke finalisasi gaji",
                422
            );
        }

        \DB::beginTransaction();
        try {
            $cuti->update([
                "status" => "CANCELLED",
                "last_editor_id" => $userId,
            ]);

            $lastApproval = generate_approval::where("trx_table", $this->getTable())
                ->where("trx_id", $cuti->id)
                ->orderBy("id", "desc")
                ->first();

            generate_approval_log::create([
                "m_comp_id" => $cuti->m_comp_id ?? ($user->m_comp_id ?? 1),
                "m_dir_id" => $cuti->m_dir_id ?? ($user->m_dir_id ?? null),
                "nomor" => $lastApproval->nomor ?? $cuti->nomor,
                "generate_approval_id" => $lastApproval->id ?? null,
                "generate_approval_det_id" => null,
                "trx_table" => $this->getTable(),
                "trx_id" => $cuti->id,
                "trx_name" => "Pengajuan Cuti",
                "trx_nomor" => $cuti->nomor,
                "trx_date" => Date("Y-m-d"),
                "trx_creator_id" => $cuti->creator_id,
                "action_type" => "CANCELLED",
                "action_user_id" => $userId,
                "action_at" => Carbon::now(),
                "action_note" => $note,
                "creator_id" => $userId,
                "last_editor_id" => $userId,
            ]);

            \DB::commit();
            return $this->helper->customResponse("Cuti berhasil dibatalkan");
        } catch (\Exception $e) {
            \DB::rollback();
            return $this->helper->responseCatch($e);
        }
    }
}
