<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffAssignmentEmail extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'assignment' => 'array',
            'queued_at' => 'datetime', 'sent_at' => 'datetime',
            'skipped_at' => 'datetime', 'failed_at' => 'datetime',
        ];
    }
}
