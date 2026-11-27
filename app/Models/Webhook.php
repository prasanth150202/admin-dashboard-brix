<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Webhook extends Model
{
    protected $fillable = ['name', 'url', 'secret', 'events', 'is_active', 'created_by'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['events' => 'array', 'is_active' => 'boolean'];
    }

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    public function wants(string $event): bool
    {
        return $this->is_active && (in_array('*', $this->events ?? [], true) || in_array($event, $this->events ?? [], true));
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
