<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    /**
     * Pantalla de aterrizaje según el rol. Evita el 403 de mandar a todos a /main
     * (que Médico y Técnico no podían ver). Cada rol cae en una pantalla que SÍ puede abrir.
     */
    private function homeFor(?User $user): string
    {
        // Todos los usuarios entran al TABLERO (/dashboard) por defecto; desde ahí ven sus KPIs y
        // navegan con el menú lateral (decisión de producto, 2026-06-25). $user se conserva por si a futuro
        // se quiere un landing por rol.
        return '/dashboard';
    }

    /**
     * Show the login form.
     */
    public function showLoginForm(): Response|RedirectResponse
    {
        if (Auth::check()) {
            return redirect($this->homeFor(Auth::user()));
        }

        return Inertia::render('Auth/Login');
    }

    /**
     * Handle authentication attempt.
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();

            // Store audit log for successful login
            \App\Models\AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGIN_SUCCESS',
                'description' => 'Usuario inició sesión exitosamente.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->intended($this->homeFor(Auth::user()));
        }

        // Store audit log for failed login attempt
        \App\Models\AuditLog::create([
            'action' => 'LOGIN_FAILED',
            'description' => 'Intento fallido de inicio de sesión para el correo: ' . $credentials['email'],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->withErrors([
            'email' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
        ])->onlyInput('email');
    }

    /**
     * Handle logout.
     */
    public function logout(Request $request)
    {
        $userId = Auth::id();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($userId) {
            \App\Models\AuditLog::create([
                'user_id' => $userId,
                'action' => 'LOGOUT',
                'description' => 'Usuario cerró sesión.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return redirect('/');
    }
}
