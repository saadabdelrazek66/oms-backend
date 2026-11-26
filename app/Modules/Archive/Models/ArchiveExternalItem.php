<?php

namespace App\Modules\Archive\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArchiveExternalItem extends Model
{
    protected $table = 'archive_external_items';

    protected $fillable = [
        'folder_id',
        'item_type', // file, link, note
        'title',
        'description',
        'file_path',
        'file_name',
        'mime_type',
        'file_size',
        'external_url',
        'tags',
        'reference_date',
        'created_by',
    ];

    protected $casts = [
        'tags' => 'array',
        'reference_date' => 'date:Y-m-d',
        'file_size' => 'integer',
    ];

    public function folder(): BelongsTo
    {
        return $this->belongsTo(ArchiveFolder::class, 'folder_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
