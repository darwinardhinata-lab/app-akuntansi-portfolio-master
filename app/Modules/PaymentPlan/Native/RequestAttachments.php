<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\PaymentPlan;
use App\Models\SystemLog;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RequestAttachments
{
    public const MAX_FILES = 10;
    public const FILE_RULE = 'required|file|mimetypes:application/pdf,image/jpeg,image/png|max:5120';

    public function forPayment(int $payment): Collection
    {
        return DB::table('erp_payment_request_attachments')->where('payment_id', $payment)->orderBy('id')->get();
    }

    public function store(UploadedFile $file, array &$paths): array
    {
        $mime = $file->getMimeType();
        $ext = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw ValidationException::withMessages(['attachment' => 'Unggah file PDF, JPG, atau PNG.']),
        };
        $sha = hash_file('sha256', $file->getPathname());
        abort_unless(is_string($sha), 503, 'Lampiran gagal dibaca.');
        $path = $file->storeAs('erp-request-attachments', Str::uuid().'.'.$ext, 'local');
        abort_unless(is_string($path), 503, 'Lampiran gagal disimpan.');
        $paths[] = $path;

        return ['name' => Str::limit($file->getClientOriginalName(), 200, ''),
            'path' => $path, 'mime' => $mime, 'sha256' => $sha, 'updated_at' => now()];
    }

    public function insert(int $payment, UploadedFile $file, array &$paths): void
    {
        DB::table('erp_payment_request_attachments')->insert($this->store($file, $paths) + [
            'payment_id' => $payment, 'created_at' => now(),
        ]);
    }

    public function canEdit(object $row, array $actor, bool $admin): bool
    {
        return ($admin || (int) $row->requester_id === (int) $actor['id'])
            && $row->batch_id === null && $row->request_decided_at === null
            && in_array($row->request_status, ['submitted', 'ready'], true);
    }

    public function change(Request $request, int $payment, ?int $attachment, ?UploadedFile $file): void
    {
        $workflow = app(Workflow::class);
        $actor = $workflow->actor($request);
        $paths = [];
        try {
            $retired = DB::transaction(function () use ($request, $payment, $attachment, $file, $workflow, $actor, &$paths) {
                $row = $workflow->visible($actor)->where('payment_id', $payment)->lockForUpdate()->firstOrFail();
                abort_unless($request->user()->role === 'ADMIN' || (int) $row->requester_id === (int) $actor['id'], 403);
                abort_unless($this->canEdit($row, $actor, $request->user()->role === 'ADMIN'), 409, 'Lampiran telah terkunci.');
                $record = PaymentPlan::with('details', 'divisi')->lockForUpdate()->findOrFail($payment);
                abort_unless(hash_equals($row->request_fingerprint, $workflow->fingerprint($record)), 409);
                $query = DB::table('erp_payment_request_attachments')->where('payment_id', $payment);
                if ($attachment === null) {
                    if ($query->count() >= self::MAX_FILES) {
                        throw ValidationException::withMessages(['attachment' => 'Maksimal 10 lampiran per pengajuan.']);
                    }
                    $this->insert($payment, $file, $paths);
                    $previous = null;
                    $action = 'Tambah';
                } else {
                    $query->where('id', $attachment);
                    $previous = $query->lockForUpdate()->firstOrFail();
                    if ($file) {
                        $query->update($this->store($file, $paths));
                        $action = 'Ganti';
                    } else {
                        $query->delete();
                        $action = 'Hapus';
                    }
                }
                DB::table('erp_payment_workflows')->where('payment_id', $payment)->update([
                    'request_fingerprint' => $workflow->fingerprint($record), 'updated_at' => now(),
                ]);
                SystemLog::record('UPDATE', 'Payment Plan', $action.' lampiran pengajuan '.$record->no_transaksi);

                return $previous?->path;
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($paths);
            throw $error;
        }
        if ($retired) {
            Storage::disk('local')->delete($retired);
        }
    }

    public function preview(object $file)
    {
        $disk = Storage::disk('local');
        abort_unless(preg_match('~\Aerp-request-attachments/[0-9a-f-]{36}\.(pdf|jpg|png)\z~D', $file->path)
            && $disk->exists($file->path), 404);
        abort_unless(hash_equals($file->sha256, (string) hash_file('sha256', $disk->path($file->path))), 409);
        abort_unless(in_array($file->mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 404);

        return $disk->response($file->path, $file->name, [
            'Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
