<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtAttachment;
use App\Models\CmtDocumentReference;
use App\Models\CmtMovementEvent;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CmtAttachmentController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'movement_event_id' => ['nullable', 'integer', 'exists:cmt_movement_events,id'],
        ]);
        if (empty($data['document_reference_id']) && empty($data['movement_event_id'])) {
            throw ValidationException::withMessages([
                'target' => ['A document_reference_id or movement_event_id is required.'],
            ]);
        }

        $query = CmtAttachment::query()->with('uploader');
        if (! empty($data['document_reference_id'])) {
            $reference = CmtDocumentReference::query()->findOrFail($data['document_reference_id']);
            $hasVisibleEvent = $reference->movements()
                ->when(! $user->canAccessAllBranches(), fn ($query) => $query
                    ->where(function ($scope) use ($user): void {
                        $scope->whereNull('branch_id');
                        $branchIds = $user->accessibleBranchIds();
                        if ($branchIds !== []) {
                            $scope->orWhereIn('branch_id', $branchIds);
                        }
                    }))
                ->exists();
            if ($reference->movements()->exists() && ! $hasVisibleEvent) {
                return $this->forbidden();
            }
            $query->where('document_reference_id', $data['document_reference_id']);
        }
        if (! empty($data['movement_event_id'])) {
            $event = CmtMovementEvent::query()->findOrFail($data['movement_event_id']);
            if ($event->branch_id !== null && ! $user->canAccessBranch((int) $event->branch_id)) {
                return $this->forbidden();
            }
            $query->where('movement_event_id', $data['movement_event_id']);
        }

        return $this->success([
            'items' => $query->latest()->get()->map(fn (CmtAttachment $attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'uploaded_by' => $attachment->uploader?->name,
                'created_at' => $attachment->created_at?->toDateTimeString(),
            ]),
        ]);
    }

    public function upload(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.create')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,docx,xlsx', 'max:20480'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'movement_event_id' => ['nullable', 'integer', 'exists:cmt_movement_events,id'],
        ]);
        if (empty($data['document_reference_id']) && empty($data['movement_event_id'])) {
            throw ValidationException::withMessages([
                'target' => ['A document_reference_id or movement_event_id is required.'],
            ]);
        }

        if (! empty($data['document_reference_id'])) {
            $reference = CmtDocumentReference::query()->findOrFail($data['document_reference_id']);
            $authorizedEvent = $reference->movements()
                ->when(! $user->canAccessAllBranches(), fn ($query) => $query
                    ->where(function ($scope) use ($user): void {
                        $scope->whereNull('branch_id');
                        $branchIds = $user->accessibleBranchIds();
                        if ($branchIds !== []) {
                            $scope->orWhereIn('branch_id', $branchIds);
                        }
                    }))
                ->exists();
            if (! $authorizedEvent && $reference->movements()->exists()) {
                return $this->forbidden();
            }
        }
        if (! empty($data['movement_event_id'])) {
            $event = CmtMovementEvent::query()->findOrFail($data['movement_event_id']);
            if ($event->branch_id !== null && ! $user->canAccessBranch((int) $event->branch_id)) {
                return $this->forbidden();
            }
        }

        $file = $request->file('file');
        $storedName = Str::uuid().'.'.$file->getClientOriginalExtension();
        $path = $file->storeAs('cmt-attachments/'.now()->format('Y/m'), $storedName, 'local');

        $attachment = CmtAttachment::create([
            'document_reference_id' => $data['document_reference_id'] ?? null,
            'movement_event_id' => $data['movement_event_id'] ?? null,
            'original_name' => $file->getClientOriginalName(),
            'stored_name' => $storedName,
            'disk' => 'local',
            'path' => $path,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'uploaded_by' => $user->id,
        ]);
        $audit->record(
            'cmt.attachment.uploaded',
            'Uploaded CMT evidence.',
            $attachment,
            ['original_name' => $attachment->original_name],
        );

        return $this->created([
            'id' => $attachment->id,
            'original_name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
        ]);
    }

    public function download(Request $request, CmtAttachment $attachment): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.view')) {
            return $this->forbidden();
        }
        if ($attachment->movementEvent()->whereNotNull('branch_id')->exists()) {
            $branchId = (int) $attachment->movementEvent->branch_id;
            if (! $user->canAccessBranch($branchId)) {
                return $this->forbidden();
            }
        }
        if ($attachment->document_reference_id !== null) {
            $hasVisibleEvent = $attachment->documentReference->movements()
                ->when(! $user->canAccessAllBranches(), fn ($query) => $query
                    ->where(function ($scope) use ($user): void {
                        $scope->whereNull('branch_id');
                        $branchIds = $user->accessibleBranchIds();
                        if ($branchIds !== []) {
                            $scope->orWhereIn('branch_id', $branchIds);
                        }
                    }))
                ->exists();
            if ($attachment->documentReference->movements()->exists() && ! $hasVisibleEvent) {
                return $this->forbidden();
            }
        }
        if (! Storage::disk($attachment->disk)->exists($attachment->path)) {
            return $this->error('Attachment not found.', 404);
        }

        return Storage::disk($attachment->disk)->download(
            $attachment->path,
            $attachment->original_name,
            ['Content-Type' => $attachment->mime_type],
        );
    }
}
