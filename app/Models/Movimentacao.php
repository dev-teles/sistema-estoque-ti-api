<?php

namespace App\Models;

use App\Casts\EncryptedAttribute;
use App\Models\Concerns\HasRowLevelSecurity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Lançamento do livro-razão do Estoque de TI. APPEND-ONLY: qualquer tentativa de update/delete
 * é bloqueada aqui (camada aplicação) e por triggers no MySQL (camada base de dados).
 */
class Movimentacao extends Model
{
    use HasRowLevelSecurity;

    public const UPDATED_AT = null;

    public const TIPO_ENTRADA = 'entrada';

    public const TIPO_SAIDA = 'saida';

    public const TIPO_RESERVA = 'reserva';

    public const TIPO_CANCELAMENTO_RESERVA = 'cancelamento_reserva';

    public const TIPO_ESTORNO = 'estorno';

    public const TIPO_AJUSTE_AUDITORIA = 'ajuste_auditoria';

    public const TIPOS = [
        self::TIPO_ENTRADA, self::TIPO_SAIDA, self::TIPO_RESERVA,
        self::TIPO_CANCELAMENTO_RESERVA, self::TIPO_ESTORNO, self::TIPO_AJUSTE_AUDITORIA,
    ];

    protected $table = 'movimentacoes';

    protected $fillable = [];

    protected $guarded = ['*'];

    protected $casts = [
        'quantidade' => 'integer',
        'delta_fisico' => 'integer',
        'delta_reservado' => 'integer',
        'saldo_fisico_apos' => 'integer',
        'saldo_reservado_apos' => 'integer',
        'valor_unitario' => 'decimal:2',
        'destino' => EncryptedAttribute::class,
        'justificativa' => EncryptedAttribute::class,
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Movimentacao $mov) {
            if ($user = static::rlsUser()) {
                if ($mov->user_id && (int) $mov->user_id !== (int) $user->id) {
                    throw new AuthorizationException('RLS: user_id da movimentação deve pertencer ao usuário autenticado.');
                }
                $mov->user_id = $user->id;
                if ($mov->tipo === self::TIPO_ESTORNO) {
                    static::rlsRequireRole('admin', 'gestor');
                }
            }
        });
        static::updating(fn () => throw new LogicException('Livro-razão imutável: movimentações não podem ser alteradas.'));
        static::deleting(fn () => throw new LogicException('Livro-razão imutável: movimentações não podem ser excluídas.'));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function clinica(): BelongsTo
    {
        return $this->belongsTo(Clinica::class);
    }

    public function notaFiscal(): BelongsTo
    {
        return $this->belongsTo(NotaFiscal::class);
    }

    public function reserva(): BelongsTo
    {
        return $this->belongsTo(Reserva::class);
    }

    public function auditoria(): BelongsTo
    {
        return $this->belongsTo(Auditoria::class);
    }

    public function estornada(): BelongsTo
    {
        return $this->belongsTo(Movimentacao::class, 'movimentacao_estornada_id');
    }

    /** Estorno que reverteu esta movimentação (no máximo um — unique key). */
    public function estornos(): HasMany
    {
        return $this->hasMany(Movimentacao::class, 'movimentacao_estornada_id');
    }
}
