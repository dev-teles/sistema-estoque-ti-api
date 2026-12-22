<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\Concerns\HasRowLevelSecurity;
use App\Models\LogAcesso;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly JwtService $jwt) {}

    public function login(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $dados['email'])->first();

        if (! $user || ! Hash::check($dados['password'], $user->password)) {
            LogAcesso::registrar('login_falhou', $user, $dados['email']);
            throw ValidationException::withMessages(['email' => 'Credenciais inválidas.']);
        }

        if (! $user->ativo) {
            LogAcesso::registrar('login_falhou', $user);
            throw ValidationException::withMessages(['email' => 'Utilizador inativo. Contacte o administrador.']);
        }

        // O navegador pode ainda ter a sessão de outra pessoa: a partir daqui quem age é quem entrou.
        auth('jwt')->setUser($user);
        HasRowLevelSecurity::bindDbSession($user);

        $updates = ['ultimo_login_em' => now()];
        if (Hash::needsRehash($user->password)) {
            $updates['password'] = Hash::make($dados['password']);
        }
        $user->forceFill($updates)->save();
        LogAcesso::registrar('login', $user);

        $jwt = $this->jwt->issue($user);

        return response()->json([
            'token' => $jwt['token'],
            'token_type' => 'Bearer',
            'expires_in' => $jwt['expires_in'],
            'user' => new UserResource($user),
        ])->withCookie($this->jwt->makeCookie($jwt['token']));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->jwt->revokeToken($this->jwt->extractToken($request));
        LogAcesso::registrar('logout', $request->user());

        return response()->json(['message' => 'Sessão terminada.'])
            ->withCookie($this->jwt->forgetCookie());
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function changePassword(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', PasswordRule::min(8)],
        ]);

        $user = $request->user();

        if (! Hash::check($dados['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'A senha atual está incorreta.',
            ]);
        }

        $user->forceFill(['password' => Hash::make($dados['password'])])->save();
        $this->jwt->revokeAllForUser($user);
        $jwt = $this->jwt->issue($user);

        return response()->json(['message' => 'Senha alterada com sucesso.'])
            ->withCookie($this->jwt->makeCookie($jwt['token']));
    }
}
