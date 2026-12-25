<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportExportLog extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'duplicate_rows' => 'integer',
            'failed_rows' => 'integer',
            'error_details' => 'array',
            'rollback_metadata' => 'array',
            'reverted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }

    public function canUndo(): bool
    {
        if ($this->reverted_at !== null || $this->status === 'reverted') {
            return false;
        }

        $meta = is_array($this->rollback_metadata) ? $this->rollback_metadata : [];

        return ! empty($meta['created_candidate_ids'])
            || ! empty($meta['created_application_ids'])
            || ! empty($meta['created_job_ids'])
            || ! empty($meta['created_client_id']);
    }
}
