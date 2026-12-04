<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One of the businesses this CRM runs ads and chats for. Conversations and templates can belong to one. */
class Project extends Model
{
    protected $fillable = ['name', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
