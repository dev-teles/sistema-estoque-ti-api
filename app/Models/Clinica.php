<?php

namespace App\Models;

use App\Models\Concerns\HasRowLevelSecurity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Clínica atendida ou a Sede: destino obrigatório das baixas por uso ou transferência. */
class Clinica extends Model
{
    use HasRowLevelSecurity;

    protected $table = 'clinicas';

    protected $fillable = ['nome', 'endereco', 'ativa'];

    protected $casts = [
        'ativa' => 'boolean',
        'sede' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(fn () => static::rlsRequireRole('admin', 'gestor'));
        static::updating(fn () => static::rlsRequireRole('admin', 'gestor'));
        static::deleting(fn () => static::rlsRequireRole('admin', 'gestor'));
    }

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
