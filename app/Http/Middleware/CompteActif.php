<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

// Le login refuse deja un compte desactive, mais un jeton obtenu AVANT la desactivation
// restait valable indefiniment (Sanctum ne regarde pas is_active). On coupe donc a chaque
// requete, et on detruit le jeton pour que la session ne puisse plus jamais resservir.
class CompteActif
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // strictement false : null = valeur par defaut de la colonne (true) pas encore relue
        if ($user && $user->is_active === false) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
            return response()->json(['message' => 'Ce compte est desactive.'], 401);
        }

        return $next($request);
    }
}
