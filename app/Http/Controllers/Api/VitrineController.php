<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Immeuble;

class VitrineController extends Controller
{
    public function immeubles()
    {
        $immeubles = Immeuble::withCount([
            'logements as disponibles_count' => fn ($q) => $q->where('statut', 'disponible'),
        ])->with('medias')->get(['id', 'nom', 'adresse', 'ville', 'photo_couverture']);

        return response()->json($immeubles);
    }

    public function show(Immeuble $immeuble)
    {
        $immeuble->load([
            'medias',
            'creator:id,telephone',
            'logements' => fn ($q) => $q->where('statut', 'disponible')->with('medias'),
        ]);

        return response()->json($immeuble);
    }
}
