<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SystemLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DivisiController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless($request->user()?->role === 'ADMIN', 403);

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $search = $request->input('search');

        $divisi = DB::table('master_divisi')
            ->when($search, function ($query, $search) {
                return $query->where('nama_divisi', 'like', "%{$search}%")
                             ->orWhere('kode_divisi', 'like', "%{$search}%");
            })
            ->orderBy('id_divisi', 'asc')
            ->paginate(50);

        $divisi->appends(['search' => $search]);

        return view('divisi.index', compact('divisi', 'search'));
    }

    public function create()
    {
        return view('divisi.create');
    }

    public function store(Request $request)
    {
        $data = $this->validatedDivision($request);

        DB::table('master_divisi')->insert([
            ...$data,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        SystemLog::record('CREATE', 'Divisi', 'Menambahkan divisi baru: '.$data['kode_divisi'].' - '.$data['nama_divisi']);

        return redirect()->route('divisi.index')->with('success', 'Divisi baru berhasil ditambahkan!');
    }

    public function edit(int $id)
    {
        $divisi = DB::table('master_divisi')->where('id_divisi', $id)->first();

        if (!$divisi) {
            return redirect()->route('divisi.index')->with('error', 'Data divisi tidak ditemukan!');
        }

        return view('divisi.edit', compact('divisi'));
    }

    public function update(Request $request, int $id)
    {
        $data = $this->validatedDivision($request, $id);
        DB::transaction(function () use ($id, $data) {
            $query = DB::table('master_divisi')->where('id_divisi', $id);
            $division = (clone $query)->lockForUpdate()->first();
            abort_unless($division, 404);
            if ($division->kode_divisi !== $data['kode_divisi'] && $this->isManagerScope($division->kode_divisi)) {
                throw ValidationException::withMessages(['kode_divisi' => __('erp.division_code_in_use')]);
            }
            // The division name forms part of the signed Payment Plan fingerprint.
            if ($division->nama_divisi !== $data['nama_divisi'] && Schema::hasTable('erp_payment_workflows')
                && DB::table('erp_payment_workflows as workflow')
                    ->join('transaksi_payment_plan as payment', 'payment.id_payment', '=', 'workflow.payment_id')
                    ->where('payment.id_divisi', $id)->whereNotIn('payment.status_payment', ['POSTED', 'REJECTED'])
                    ->where('workflow.request_status', '!=', 'rejected')->exists()) {
                throw ValidationException::withMessages(['nama_divisi' => __('erp.division_pending_payment')]);
            }
            $query->update($data + ['updated_at' => now()]);
            SystemLog::record('UPDATE', 'Divisi', 'Mengubah data divisi: '.$data['kode_divisi'].' - '.$data['nama_divisi']);
        }, 3);

        return redirect()->route('divisi.index')->with('success', 'Data Divisi berhasil diperbarui!');
    }

    public function destroy(int $id)
    {
        $deleted = DB::transaction(function () use ($id) {
            $query = DB::table('master_divisi')->where('id_divisi', $id);
            $division = (clone $query)->lockForUpdate()->first();
            abort_unless($division, 404);
            if ($this->isManagerScope($division->kode_divisi)
                || DB::table('users')->where('id_divisi', $id)->exists()
                || DB::table('transaksi_payment_plan')->where('id_divisi', $id)->exists()) {
                return false;
            }
            $query->delete();
            SystemLog::record('DELETE', 'Divisi', 'Menghapus divisi dengan ID: '.$id);

            return true;
        }, 3);

        return $deleted
            ? redirect()->route('divisi.index')->with('success', 'Data Divisi berhasil dihapus!')
            : redirect()->route('divisi.index')->with('error', __('erp.division_delete_in_use'));
    }

    private function validatedDivision(Request $request, ?int $id = null): array
    {
        $unique = Rule::unique('master_divisi', 'kode_divisi');
        if ($id !== null) {
            $unique->ignore($id, 'id_divisi');
        }
        $request->merge([
            'kode_divisi' => is_string($request->kode_divisi) ? mb_strtoupper(trim($request->kode_divisi)) : $request->kode_divisi,
            'nama_divisi' => is_string($request->nama_divisi) ? mb_strtoupper(trim($request->nama_divisi)) : $request->nama_divisi,
        ]);
        $data = $request->validate([
            'kode_divisi' => ['required', 'string', 'max:10', $unique],
            'nama_divisi' => ['required', 'string', 'max:50'],
            'status_aktif' => ['sometimes', 'boolean'],
        ]);

        return $data + ['status_aktif' => false];
    }

    private function isManagerScope(string $code): bool
    {
        return collect(config('payment_plan_erp.manager_division_codes', []))->flatten()
            ->contains(fn ($assigned) => strcasecmp((string) $assigned, $code) === 0);
    }
}
