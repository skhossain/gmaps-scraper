<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the activity log. Rows are only ever inserted. */
class AuditLog extends Model
{
    protected $table = 'audit_log';
    const UPDATED_AT = null;

    protected $fillable = ['user_id', 'username', 'action', 'target_type', 'target_id', 'details', 'ip'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
