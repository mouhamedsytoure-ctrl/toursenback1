<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class ProfilController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name'      => ['sometimes', 'string', 'max:255'],
            'email'     => ['sometimes', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'password'  => ['sometimes', 'nullable', 'string', 'min:8'],
        ], [
            'password.min' => 'Le mot de passe doit contenir au moins 8 caracteres.',
        ]);

        if (array_key_exists('name', $data))      $user->name = $data['name'];
        if (array_key_exists('email', $data))     $user->email = $data['email'];
        if (array_key_exists('telephone', $data)) $user->telephone = $data['telephone'];
        if (! empty($data['password']))           $user->password = Hash::make($data['password']);

        $user->save();

        // nouveau mot de passe : on ferme les AUTRES sessions (si l'ancien avait fuite,
        // l'intrus est deconnecte), la session en cours reste ouverte
        if (! empty($data['password'])) {
            $courant = $user->currentAccessToken();
            $user->tokens()
                ->when($courant instanceof \Laravel\Sanctum\PersonalAccessToken, fn ($q) => $q->where('id', '!=', $courant->id))
                ->delete();
        }

        return response()->json([
            'message' => 'Profil mis a jour.',
            'user'    => $user->only(['id', 'name', 'email', 'role', 'telephone']),
        ]);
    }
}
