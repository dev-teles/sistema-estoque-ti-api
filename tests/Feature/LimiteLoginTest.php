<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class LimiteLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    private function tentar(string $email, string $xff, string $remoto = '203.0.113.9'): int
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoto])
            ->withHeader('X-Forwarded-For', $xff)
            ->postJson('/api/auth/login', ['email' => $email, 'password' => 'errada'])
            ->status();
    }

    public function test_x_forwarded_for_forjado_nao_contorna_o_limite(): void
    {
        config(['trustedproxy.proxies' => null]);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(422, $this->tentar('alvo@estoque.local', "198.51.100.{$i}"));
        }

        $this->assertSame(429, $this->tentar('alvo@estoque.local', '198.51.100.99'));
    }

    public function test_limite_por_conta_vale_mesmo_com_ips_diferentes(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->assertSame(422, $this->tentar('alvo@estoque.local', '', "203.0.113.{$i}"));
        }

        $this->assertSame(429, $this->tentar('ALVO@estoque.local', '', '203.0.113.200'));
        $this->assertSame(422, $this->tentar('outra@estoque.local', '', '203.0.113.200'));
    }

    public function test_proxy_configurado_separa_clientes_e_ignora_ip_forjado(): void
    {
        config(['trustedproxy.proxies' => 'private_ranges']);

        // O proxy (10.0.0.1) acrescenta o IP real no fim; o início é controlado pelo cliente.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(422, $this->tentar('alvo@estoque.local', "198.51.100.{$i}, 203.0.113.50", '10.0.0.1'));
        }

        $this->assertSame(429, $this->tentar('alvo@estoque.local', '198.51.100.99, 203.0.113.50', '10.0.0.1'));
        $this->assertSame(422, $this->tentar('alvo@estoque.local', '203.0.113.51', '10.0.0.1'));
    }
}
