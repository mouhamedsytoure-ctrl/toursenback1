<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodeSuppression;
use App\Models\Immeuble;
use Illuminate\Http\Request;

class ImmeubleController extends Controller
{
    // espace de gestion uniquement : le public passe par VitrineController (logements
    // disponibles seulement), un locataire par son espace
    public function index(Request $request)
    {
        abort_unless($request->user()->isPersonnel(), 403);

        $immeubles = Immeuble::withCount([
            'logements',
            'logements as disponibles_count' => fn ($q) => $q->where('statut', 'disponible'),
        ])->with('medias')->get();

        return response()->json($immeubles);
    }

    public function show(Request $request, Immeuble $immeuble)
    {
        abort_unless($request->user()->isPersonnel(), 403);

        $immeuble->load(['logements.medias', 'medias']);
        return response()->json($immeuble);
    }

    public function store(Request $request)
    {
        $this->authorizeAction($request, 'create');

        $data = $request->validate([
            'nom'         => ['required', 'string', 'max:255'],
            'adresse'     => ['nullable', 'string', 'max:255'],
            'ville'       => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'latitude'    => ['nullable', 'numeric'],
            'longitude'   => ['nullable', 'numeric'],
        ]);
        $data['created_by'] = $request->user()->id;

        $immeuble = Immeuble::create($data);
        return response()->json($immeuble, 201);
    }

    public function update(Request $request, Immeuble $immeuble)
    {
        $this->authorizeAction($request, 'update');

        $data = $request->validate([
            'nom'         => ['sometimes', 'string', 'max:255'],
            'adresse'     => ['nullable', 'string', 'max:255'],
            'ville'       => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'latitude'    => ['nullable', 'numeric'],
            'longitude'   => ['nullable', 'numeric'],
        ]);

        $immeuble->update($data);
        return response()->json($immeuble);
    }

    // bloque si un de ses logements a un historique de contrat (la suppression cascade
    // sur les logements, puis les contrats, puis les paiements — voir migrations)
    public function destroy(Request $request, Immeuble $immeuble)
    {
        $this->authorizeAction($request, 'delete');
        CodeSuppression::verifierOuAbort($request->input('code_suppression'));
        abort_if(
            $immeuble->logements()->whereHas('contrats')->exists(),
            422,
            "Un des logements de cet immeuble a un historique de contrat(s), impossible de le supprimer. Supprimez d'abord les logements concernes (ou gardez l'immeuble)."
        );
        $immeuble->delete();
        return response()->json(['message' => 'Immeuble supprime.']);
    }

    private function authorizeAction(Request $request, string $action): void
    {
        abort_unless($request->user()->hasPermission('immeubles', $action), 403, 'Action non autorisee.');
    }
}
