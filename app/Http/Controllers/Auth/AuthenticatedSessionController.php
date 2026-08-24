<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    /**
     * Signs someone in and starts a session cookie.
     *
     * The session id is regenerated on success, so a token fixed before login
     * cannot be reused after it.
     *
     * @return Response 204; the SPA fetches the user separately
     */
    public function store(LoginRequest $request): Response
    {
        $request->authenticate();

        $request->session()->regenerate();

        return response()->noContent();
    }

    /**
     * Signs out and invalidates the session.
     *
     * The CSRF token is regenerated as well, so a tab left open behind this
     * cannot replay the old one.
     */
    public function destroy(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
