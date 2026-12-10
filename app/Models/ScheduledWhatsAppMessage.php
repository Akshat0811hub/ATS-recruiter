<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledWhatsAppMessage extends Model
{
    protected $table = 'scheduled_whatsapp_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'parameters' => 'encrypted:array',
            'send_at' => 'immutable_datetime',
            'interview_at' => 'immutable_datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(CandidateApplication::class, 'candidate_application_id');
    }

    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
