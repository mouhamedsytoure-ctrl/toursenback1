<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Reclamation;
use Illuminate\Http\Request;

class ReclamationController extends Controller
{
    public function index(Request $request)
    {
        $query = Reclamation::query()->with('locataire', 'logement', 'traitePar');

        if ($request->user()->isLocataire()) {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json($query->latest()->get());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'logement_id' => ['nullable', 'exists:logements,id'],
            'objet'       => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'priorite'    => ['nullable', 'in:basse,normale,haute'],
        ]);
        $data['user_id'] = $request->user()->id;
        $data['statut']  = 'ouvert';

        // un locataire ne peut se plaindre que de SON logement : on ignore celui envoye par
        // le client (modifiable a la main) et on prend celui de son contrat actif
        if ($request->user()->isLocataire()) {
            $data['logement_id'] = Contrat::where('user_id', $request->user()->id)
                ->where('statut', 'actif')->latest()->value('logement_id');
        }

        $reclamation = Reclamation::create($data);
        return response()->json($reclamation, 201);
    }

    public function update(Request $request, Reclamation $reclamation)
    {
        abort_unless($request->user()->hasPermission('reclamations', 'update'), 403);

        $data = $request->validate([
            'statut'               => ['sometimes', 'in:ouvert,en_cours,resolu'],
            'escalade_super_admin' => ['sometimes', 'boolean'],
            'priorite'             => ['sometimes', 'in:basse,normale,haute'],
        ]);
        if ($request->boolean('escalade_super_admin')) {
            $data['escalade_super_admin'] = true;
        }
        $data['traite_par'] = $request->user()->id;

        $reclamation->update($data);
        return response()->json($reclamation->fresh());
    }
}
