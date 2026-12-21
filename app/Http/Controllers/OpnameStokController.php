<?php

namespace App\Http\Controllers;

use App\Models\ITM;
use App\Models\STS;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OpnameStokController extends Controller
{
    /**
     * Halaman pembukaan (memilih barang yang mau dicek).
     */
    public function index(Request $request)
    {
        $keyword = trim((string) $request->query('keyword', ''));

        $daftarItem = DB::table('itm as i')
            ->leftJoin('ktg as k', 'k.KTG', '=', 'i.KTG')
            ->leftJoin('mrk as m', 'm.MRK', '=', 'i.MRK')
            ->when($keyword !== '', function ($q) use ($keyword) {
                $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
                foreach ($words as $w) {
                    $like = '%' . $w . '%';
                    $q->where(function ($sub) use ($like) {
                        $sub->where('i.ITM', 'like', $like)
                            ->orWhere('i.DES', 'like', $like)
                            ->orWhere('k.DES', 'like', $like)
                            ->orWhere('m.DES', 'like', $like);
                    });
                }
            })
            ->orderBy('i.DES')
            ->select(
                'i.ITM',
                'i.DES',
                'i.STOK',
                DB::raw("COALESCE(k.DES, '-') as ktg_nama"),
                DB::raw("COALESCE(m.DES, '-') as mrk_nama")
            )
            ->paginate(5)
            ->withQueryString();

        return view('inventory.opname-stok', compact('daftarItem', 'keyword'));
    }

    /**
     * Dipanggil saat tombol "Mulai" ditekan dengan memilih ITM tertentu.
     */
    public function pull(Request $request)
    {
        $itm = $request->query('itm') ?? $request->input('itm');

        if (!$itm) {
            return redirect()
                ->route('inventory.opname')
                ->with('error', 'Silakan pilih barang yang ingin dicek stoknya terlebih dahulu.');
        }

        try {
            // Jaga-jaga untuk data besar supaya tidak kena batas 30 detik PHP
            set_time_limit(120);

            $selectedItem = ITM::where('ITM', $itm)->first();
            if (!$selectedItem) {
                return redirect()
                    ->route('inventory.opname')
                    ->with('error', 'Barang tidak ditemukan.');
            }

            $items = DB::table('itmdt as t1')
                ->leftJoin('itm as t2', 't1.ITM', '=', 't2.ITM')
                ->where('t1.ITM', $itm)
                ->select(
                    't1.BC_OUT as kode_barcode',
                    't2.DES as nama_barang',
                    DB::raw('EXISTS (SELECT 1 FROM sts WHERE sts.BC_OUT = t1.BC_OUT) AS terjual')
                )
                ->get()
                ->map(fn ($row) => [
                    'kode_barcode' => (string) $row->kode_barcode,
                    'nama_barang'  => $row->nama_barang,
                    'status'       => $row->terjual ? 'sudah_terjual' : 'checking',
                ])
                ->values();

            return view('inventory.opname-stok', [
                'items'        => $items,
                'selectedItem' => $selectedItem,
            ]);
        } catch (\Throwable $e) {
            report($e); // catat error ke log supaya mudah dilacak

            return redirect()
                ->route('inventory.opname')
                ->with('error', 'Terjadi kesalahan ketika menampilkan data cek stok');
        }
    }

    /**
     * Halaman cetak laporan hasil opname stok.
     */
    public function cetak(Request $request)
    {
        $bulanIndo = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        $tanggal = date('j') . ' ' . $bulanIndo[(int)date('n')] . ' ' . date('Y');
        $petugas = auth()->user()->USERNAME ?? 'admin';
        $lokasi  = config('perusahaan.kota', 'Sumenep');

        if ($request->isMethod('post') && $request->filled('payload')) {
            $payload = json_decode($request->input('payload'), true) ?? [];

            $tanggal = $payload['tanggal'] ?? $tanggal;
            $petugas = $payload['petugas'] ?? $petugas;
            $lokasi  = $payload['lokasi'] ?? $lokasi;

            $rawItems = collect($payload['items'] ?? []);
            $items = $rawItems->map(fn ($row) => [
                'kode_barcode' => (string) ($row['kode_barcode'] ?? ''),
                'nama_barang'  => $row['nama_barang'] ?? '-',
                'status'       => $row['status'] ?? 'checking',
            ]);

            $cTotal    = $items->count();
            $cSudah    = $items->where('status', 'sudah_terjual')->count();
            $cBelum    = $items->where('status', 'belum_terjual')->count();
            $cChecking = $items->where('status', 'checking')->count();

            $summary = [
                'total'         => $payload['summary']['total'] ?? $cTotal,
                'sudah_terjual' => $payload['summary']['sudah_terjual'] ?? $cSudah,
                'belum_terjual' => $payload['summary']['belum_terjual'] ?? $cBelum,
                'tidak_terscan' => $payload['summary']['tidak_terscan'] ?? $cChecking,
            ];

            $pdf = Pdf::loadView('Inventory.cetak-opname', compact('items', 'summary', 'tanggal', 'petugas', 'lokasi'))
                ->setPaper('a4', 'portrait');

            return $pdf->stream('laporan-cek-stok-' . date('YmdHis') . '.pdf');
        }

        // Fallback jika dibuka via GET dengan parameter itm
        $itm = $request->query('itm');
        if ($itm) {
            $items = DB::table('itmdt as t1')
                ->leftJoin('itm as t2', 't1.ITM', '=', 't2.ITM')
                ->where('t1.ITM', $itm)
                ->select(
                    't1.BC_OUT as kode_barcode',
                    't2.DES as nama_barang',
                    DB::raw('EXISTS (SELECT 1 FROM sts WHERE sts.BC_OUT = t1.BC_OUT) AS terjual')
                )
                ->get()
                ->map(fn ($row) => [
                    'kode_barcode' => (string) $row->kode_barcode,
                    'nama_barang'  => $row->nama_barang,
                    'status'       => $row->terjual ? 'sudah_terjual' : 'checking',
                ]);

            $cTotal    = $items->count();
            $cSudah    = $items->where('status', 'sudah_terjual')->count();
            $cBelum    = $items->where('status', 'belum_terjual')->count();
            $cChecking = $cTotal - $cSudah - $cBelum;

            $summary = [
                'total'         => $cTotal,
                'sudah_terjual' => $cSudah,
                'belum_terjual' => $cBelum,
                'tidak_terscan' => $cChecking,
            ];

            $pdf = Pdf::loadView('Inventory.cetak-opname', compact('items', 'summary', 'tanggal', 'petugas', 'lokasi'))
                ->setPaper('a4', 'portrait');

            return $pdf->stream('laporan-cek-stok-' . date('YmdHis') . '.pdf');
        }

        return redirect()->route('inventory.opname');
    }

    /**
     * Selesaikan sesi opname stok dan perbarui database (STS & STOK ITM):
     * - Barang yang sebelumnya tercatat Terjual (di STS) namun ter-scan fisik diubah menjadi In Stok.
     * - Barang yang tidak ter-scan (Checking) sejumlah barang yang diubah akan dijadikan Terjual (di STS).
     */
    public function selesai(Request $request)
    {
        $validated = $request->validate([
            'itm'              => 'required|string|max:25',
            'restored_codes'   => 'nullable|array',
            'restored_codes.*' => 'string|max:40',
            'sold_codes'       => 'nullable|array',
            'sold_codes.*'     => 'string|max:40',
        ]);

        try {
            $result = DB::transaction(function () use ($validated) {
                $item = ITM::where('ITM', $validated['itm'])->firstOrFail();

                $restoredInput = array_values(array_unique(array_filter(array_map(
                    fn ($v) => trim((string) $v),
                    $validated['restored_codes'] ?? []
                ))));

                $soldInput = array_values(array_unique(array_filter(array_map(
                    fn ($v) => trim((string) $v),
                    $validated['sold_codes'] ?? []
                ))));

                $validRestored = [];
                if (!empty($restoredInput)) {
                    $validRestored = DB::table('sts')
                        ->where('ITM', $item->ITM)
                        ->whereIn('BC_OUT', $restoredInput)
                        ->pluck('BC_OUT')
                        ->unique()
                        ->values()
                        ->all();
                }

                $validSold = [];
                if (!empty($soldInput)) {
                    $validSold = DB::table('itmdt')
                        ->where('ITM', $item->ITM)
                        ->whereIn('BC_OUT', $soldInput)
                        ->whereNotExists(function ($q) {
                            $q->select(DB::raw(1))
                                ->from('sts')
                                ->whereColumn('sts.BC_OUT', 'itmdt.BC_OUT');
                        })
                        ->pluck('BC_OUT')
                        ->unique()
                        ->values()
                        ->all();
                }

                // Jumlah barang tidak terscan yang berubah menjadi Terjual = sebanyak barang yang diubah menjadi In Stok
                $swapCount = min(count($validRestored), count($validSold));
                $swapped = 0;

                for ($i = 0; $i < $swapCount; $i++) {
                    $oldSoldBc = $validRestored[$i];
                    $newSoldBc = $validSold[$i];

                    $updated = STS::where('ITM', $item->ITM)
                        ->where('BC_OUT', $oldSoldBc)
                        ->orderBy('REC')
                        ->limit(1)
                        ->update(['BC_OUT' => $newSoldBc]);

                    if ($updated > 0) {
                        $swapped++;
                    }
                }

                // Jika masih ada sisa barang yang diubah ke In Stok lebih banyak dari jumlah Checking tersedia
                $removedFromSts = 0;
                for ($i = $swapCount; $i < count($validRestored); $i++) {
                    $deleted = STS::where('ITM', $item->ITM)
                        ->where('BC_OUT', $validRestored[$i])
                        ->delete();
                    $removedFromSts += $deleted;
                }

                // Sinkronkan STOK di tabel ITM dengan jumlah ITMDT yang belum terjual (tidak ada di STS)
                $stokActual = DB::table('itmdt')
                    ->where('ITM', $item->ITM)
                    ->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('sts')
                            ->whereColumn('sts.BC_OUT', 'itmdt.BC_OUT');
                    })
                    ->count();

                $item->STOK = $stokActual;
                $item->save();

                return [
                    'restored_count' => count($validRestored),
                    'swapped_count'  => $swapped,
                    'removed_sts'    => $removedFromSts,
                    'stok'           => $stokActual,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Database berhasil diperbarui sesuai hasil opname stok.',
                'data'    => $result,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui database opname stok: ' . $e->getMessage(),
            ], 500);
        }
    }
}