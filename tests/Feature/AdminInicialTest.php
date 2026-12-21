<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AdminInicialTest extends TestCase
{
    use RefreshDatabase;

    private function configurar(?string $email, ?string $senha): void
    {
        config(['auth.admin_inicial' => ['name' => 'Admin', 'email' => $email, 'password' => $senha]]);
    }

    public function test_cria_admin_com_as_credenciais_configuradas(): void
    {
        $this->configurar('chefe@empresa.test', 'uma-senha-bem-longa');

        $this->artisan('estoque:criar-admin')->assertSuccessful();

        $admin = User::sole();
        $this->assertSame('chefe@empresa.test', $admin->email);
        $this->assertSame(Role::Admin, $admin->role);
        $this->assertTrue(Hash::check('uma-senha-bem-longa', $admin->password));
    }

    public function test_falha_sem_credenciais_ou_com_senha_curta(): void
    {
        foreach ([[null, null], ['chefe@empresa.test', null], ['chefe@empresa.test', 'password'], ['invalido', 'uma-senha-bem-longa']] as [$email, $senha]) {
            $this->configurar($email, $senha);
            $this->artisan('estoque:criar-admin')->assertFailed();
        }

        $this->assertSame(0, User::count());
    }

    public function test_nao_faz_nada_quando_ja_existem_utilizadores(): void
    {
        User::factory()->operador()->create();
        $this->configurar(null, null);

        $this->artisan('estoque:criar-admin')->assertSuccessful();

        $this->assertSame(1, User::count());
    }

    public function test_seeder_de_demonstracao_e_recusado_em_producao(): void
    {
        $this->app['env'] = 'production';

        try {
            (new DatabaseSeeder)->run();
            $this->fail('O seeder deveria ter sido recusado.');
        } catch (RuntimeException) {
            $this->assertSame(0, User::count());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_script_de_deploy_nao_popula_dados_de_demonstracao(): void
    {
        $script = file_get_contents(base_path('docker/start.sh'));

        $this->assertStringNotContainsString('db:seed', $script);
        $this->assertStringContainsString('estoque:criar-admin', $script);
    }
}
