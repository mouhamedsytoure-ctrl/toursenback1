<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodeSuppression;
use App\Models\Logement;
use Illuminate\Http\Request;

class LogementController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->isPersonnel(), 403);

        $query = Logement::query()->with('medias');

        if ($request->filled('immeuble_id')) {
            $query->where('immeuble_id', $request->immeuble_id);
        }
        if ($request->filled('etage')) {
            $query->where('etage', $request->etage);
        }
        if ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        return response()->json($query->orderByDesc('etage')->get());
    }

    // charge le locataire en place : donnees personnelles, reserve au personnel
    public function show(Request $request, Logement $logement)
    {
        abort_unless($request->user()->isPersonnel(), 403);

        $logement->load(['medias', 'immeuble', 'contratActif.locataire']);
        return response()->json($logement);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasPermission('logements', 'create'), 403);

        $data = $request->validate([
            'immeuble_id' => ['required', 'exists:immeubles,id'],
            'reference'   => ['required', 'string', 'max:255'],
            'etage'       => ['required', 'integer', 'min:0'],
            'type'        => ['required', 'in:appartement,studio,mini_studio,local_commercial'],
            'loyer'       => ['required', 'numeric', 'min:0'],
            'statut'      => ['nullable', 'in:disponible,loue,indisponible'],
            'nb_pieces'   => ['nullable', 'integer'],
            'surface'     => ['nullable', 'numeric'],
            'description' => ['nullable', 'string'],
        ]);

        $logement = Logement::create($data);
        return response()->json($logement, 201);
    }

    public function update(Request $request, Logement $logement)
    {
        abort_unless($request->user()->hasPermission('logements', 'update'), 403);

        $data = $request->validate([
            'reference'   => ['sometimes', 'string', 'max:255'],
            'etage'       => ['sometimes', 'integer', 'min:0'],
            'type'        => ['sometimes', 'in:appartement,studio,mini_studio,local_commercial'],
            'loyer'       => ['sometimes', 'numeric', 'min:0'],
            'statut'      => ['sometimes', 'in:disponible,loue,indisponible'],
            'nb_pieces'   => ['nullable', 'integer'],
            'surface'     => ['nullable', 'numeric'],
            'description' => ['nullable', 'string'],
        ]);

        $logement->update($data);
        return response()->json($logement);
    }

    // suppression bloquee si un contrat (meme archive/resilie) a deja existe sur ce logement :
    // la suppression cascade sur les contrats puis les paiements (voir migrations), donc
    // un logement avec historique doit etre rendu indisponible plutot que supprime
    public function destroy(Request $request, Logement $logement)
    {
        abort_unless($request->user()->hasPermission('logements', 'delete'), 403);
        CodeSuppression::verifierOuAbort($request->input('code_suppression'));
        abort_if(
            $logement->contrats()->exists(),
            422,
            'Ce logement a un historique de contrat(s), impossible de le supprimer (la suppression effacerait aussi ces contrats et leurs paiements). Passez-le en "indisponible" a la place.'
        );
        $logement->delete();
        return response()->json(['message' => 'Logement supprime.']);
    }
}
