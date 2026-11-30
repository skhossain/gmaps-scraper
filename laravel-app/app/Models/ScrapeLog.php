<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScrapeLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['scrape_run_id', 'level', 'message'];
}
