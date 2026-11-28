<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved chat answer. {name}, {store} and {agent} are filled in when it's used. */
class QuickReply extends Model
{
    protected $fillable = ['title', 'body', 'buttons', 'position'];

    protected function casts(): array
    {
        return ['buttons' => 'array'];
    }
}
