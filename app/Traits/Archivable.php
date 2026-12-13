<?php

namespace App\Traits;

use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait Archivable
{
    public function initializeArchivable(): void
    {
        if (!empty($this->fillable)) {
            $this->fillable = array_values(array_unique(array_merge($this->fillable, [
                'archived_at',
                'archived_by',
                'archive_reason',
                'is_auto_archived',
                'archive_folder_id',
            ])));
        }

        $this->casts = array_merge($this->casts ?? [], [
            'archived_at' => 'datetime',
            'is_auto_archived' => 'boolean',
        ]);
    }

    public function scopeUnarchived(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('archived_at'));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $this->scopeUnarchived($query);
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull($this->qualifyColumn('archived_at'));
    }

    public function archivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function archiveFolder(): BelongsTo
    {
        return $this->belongsTo(ArchiveFolder::class, 'archive_folder_id');
    }

    public function isArchived(): bool
    {
        return !is_null($this->archived_at);
    }

    public function markArchived(?int $userId = null, ?string $reason = null, ?int $folderId = null, bool $isAuto = false): bool
    {
        $this->archived_at = now();
        $this->archived_by = $userId;
        $this->archive_reason = $reason;
        $this->archive_folder_id = $folderId;
        $this->is_auto_archived = $isAuto;

        return $this->saveQuietly();
    }

    public function restoreFromArchive(): bool
    {
        $this->archived_at = null;
        $this->archived_by = null;
        $this->archive_reason = null;
        $this->archive_folder_id = null;
        $this->is_auto_archived = false;

        return $this->saveQuietly();
    }
}
