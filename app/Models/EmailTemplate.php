<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmailTemplate extends Model
{
    protected $fillable = ['name', 'subject', 'body', 'body_html'];

    public function steps(): HasMany
    {
        return $this->hasMany(AutomationStep::class);
    }
}
