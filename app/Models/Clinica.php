<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Clínica atendida ou a Sede: destino obrigatório das baixas por uso ou transferência. */
class Clinica extends Model
{
    protected $table = 'clinicas';

    protected $fillable = ['nome', 'endereco', 'ativa'];

    protected $casts = [
        'ativa' => 'boolean',
        'sede' => 'boolean',
    ];

    public function scopeAtivas(Builder $query): Builder
    {
        return $query->where('ativa', true);
    }

    /** Sede primeiro, depois por nome. */
    public function scopeOrdenadas(Builder $query): Builder
    {
        return $query->orderByDesc('sede')->orderBy('nome');
    }
}
