<?php

namespace App\Enums;

/**
 * Cargos: Admin e Operador de TI. O Operador de TI é guardado como "gestor" (o antigo Gestor de TI);
 * o valor "operador" saiu porque as travas do MySQL bloqueiam esse valor.
 */
enum Role: string
{
    case Admin = 'admin';
    case Gestor = 'gestor';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin TI',
            self::Gestor => 'Operador de TI',
        };
    }
}
