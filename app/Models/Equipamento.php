<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Equipamento extends Model
{
    public const TIPOS = ['notebook', 'impressora', 'outro'];

    public const STATUSES = ['em_uso', 'disponivel', 'manutencao', 'baixado'];

    /** Setor usado quando não se sabe onde o equipamento está. */
    public const SEM_SETOR = 'Sem setor';

    protected $fillable = [
        'tipo',
        'item_id',
        'modelo',
        'numero_serie',
        'patrimonio',
        'setor',
        'pessoa',
        'status',
        'observacao',
        'user_id',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
