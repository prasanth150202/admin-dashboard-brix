<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationStep extends Model
{
    protected $fillable = ['email_automation_id', 'position', 'delay_minutes', 'email_template_id'];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(EmailAutomation::class, 'email_automation_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'email_template_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /** "right away", "after 2 days" … */
    public function delayLabel(): string
    {
        $m = (int) $this->delay_minutes;

        return match (true) {
            $m === 0 => 'right away',
            $m % 1440 === 0 => 'after '.($m / 1440).' '.($m === 1440 ? 'day' : 'days'),
            $m % 60 === 0 => 'after '.($m / 60).' '.($m === 60 ? 'hour' : 'hours'),
            default => "after {$m} minutes",
        };
    }
}
