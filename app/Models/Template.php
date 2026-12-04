<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A message template (WhatsApp/SMS). Placeholders like {name} are filled from the business. */
class Template extends Model
{
    protected $fillable = ['title', 'body', 'category', 'project_id'];
}
