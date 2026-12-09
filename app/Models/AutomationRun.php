<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationRun extends Model
{
    protected $fillable = ['automation_step_id', 'shop_id', 'partner_app_id', 'run_at', 'sent_at', 'status', 'error'];

    protected function casts(): array
    {
        return ['run_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(AutomationStep::class, 'automation_step_id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
