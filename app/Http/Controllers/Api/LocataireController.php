<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;

class LocataireController extends Controller
{
    public function index()
    {
        $locataires = User::where('role', 'locataire')
            ->with(['contrats' => fn ($q) => $q->where('statut', 'actif')->with('logement.immeuble')])
            ->get();

        return response()->json($locataires);
    }
}
