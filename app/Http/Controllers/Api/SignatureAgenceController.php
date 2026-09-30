<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SignatureAgence;
use Illuminate\Http\Request;

class SignatureAgenceController extends Controller
{
    private function peutGerer(Request $request): bool
    {
        return $request->user()->hasPermission('contrats', 'create')
            || $request->user()->hasPermission('locataires', 'create');
    }

    public function show(Request $request)
    {
        abort_unless($this->peutGerer($request), 403);
        return response()->json(SignatureAgence::actuelle());
    }

    public function update(Request $request)
    {
        abort_unless($this->peutGerer($request), 403);
        $data = $request->validate([
            'signature' => ['required', 'string', 'max:400000', 'regex:/^data:image\/png;base64,/'],
        ]);

        $ligne = SignatureAgence::enregistrer($data['signature'], $request->user()->name);
        return response()->json($ligne);
    }

    public function destroy(Request $request)
    {
        abort_unless($this->peutGerer($request), 403);
        SignatureAgence::query()->delete();
        return response()->json(['message' => 'Signature par defaut supprimee.']);
    }
}
