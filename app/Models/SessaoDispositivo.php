<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SessaoDispositivo extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'sessoes_dispositivo';

    protected $fillable = ['dispositivo_id', 'session_id'];
}
