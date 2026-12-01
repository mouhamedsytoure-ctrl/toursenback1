<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class LocataireController extends Controller
{
    // un locataire dont tous les contrats sont archives n'apparait plus dans la liste principale
    public function index(Request $request)
    {
        // liste de TOUS les locataires (noms, logements, contrats) : jamais pour un locataire
        abort_unless($request->user()->isPersonnel(), 403);

        $locataires = User::where('role', 'locataire')
            ->whereHas('contrats', fn ($q) => $q->whereNull('archived_at'))
            ->with(['contrats' => fn ($q) => $q->where('statut', 'actif')->with('logement.immeuble')])
            ->get();

        return response()->json($locataires);
    }
}
