<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** Cria a primeira conta de admin a partir de ADMIN_EMAIL / ADMIN_PASSWORD, sem senha padrão. */
class CriarAdminInicial extends Command
{
    protected $signature = 'estoque:criar-admin';

    protected $description = 'Cria o admin inicial quando ainda não existe nenhum utilizador';

    public function handle(): int
    {
        if (User::exists()) {
            $this->info('Já existem utilizadores: nenhum admin inicial foi criado.');

            return self::SUCCESS;
        }

        $dados = (array) config('auth.admin_inicial');
        $validador = Validator::make($dados, [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'min:12'],
        ]);

        if ($validador->fails()) {
            $this->error('Defina ADMIN_EMAIL e ADMIN_PASSWORD (mínimo de 12 caracteres) para criar o primeiro admin.');
            foreach ($validador->errors()->all() as $erro) {
                $this->line(" - {$erro}");
            }

            return self::FAILURE;
        }

        User::forceCreate([
            'name' => $dados['name'],
            'email' => $dados['email'],
            'password' => $dados['password'],
            'role' => Role::Admin,
        ]);
        $this->info("Admin inicial criado: {$dados['email']}");

        return self::SUCCESS;
    }
}
