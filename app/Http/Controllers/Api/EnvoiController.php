<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Envoi;
use Illuminate\Http\Request;

class EnvoiController extends Controller
{
    public function index(Request $request)
    {
        abort_if($request->user()->isLocataire(), 403);
        $request->validate([
            'periode'     => ['nullable', 'regex:/^\d{4}(-\d{2})?$/'],
            'immeuble_id' => ['nullable', 'integer'],
        ]);

        $query = Envoi::query()->with('agent:id,name', 'immeuble:id,nom');
        // periode = "2026-12" (un mois) ou "2026" (toute l'annee) ; "mois" garde pour compatibilite
        $periode = $request->input('periode', $request->input('mois'));
        if ($periode) {
            [$y, $m] = array_pad(explode('-', $periode), 2, null);
            $query->whereYear('date_envoi', (int) $y);
            if ($m) $query->whereMonth('date_envoi', (int) $m);
        }
        if ($request->filled('immeuble_id')) {
            (string) $request->immeuble_id === '0'
                ? $query->whereNull('immeuble_id')
                : $query->where('immeuble_id', $request->immeuble_id);
        }
        if ($request->filled('q')) $query->where('beneficiaire', 'like', '%' . $request->q . '%');

        return response()->json($query->orderByDesc('date_envoi')->latest()->get());
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403, "Le super admin ne peut pas saisir d'envois.");

        $data = $request->validate([
            'beneficiaire' => ['required', 'string', 'max:255'],
            'telephone'    => ['nullable', 'string', 'max:255'],
            'montant'      => ['required', 'numeric', 'gt:0'],
            'motif'        => ['nullable', 'string', 'max:255'],
            'date_envoi'   => ['nullable', 'date', 'before_or_equal:today'],
            'categorie'    => ['nullable', 'in:' . implode(',', array_keys(Envoi::CATEGORIES))],
            'immeuble_id'  => ['nullable', 'integer', 'exists:immeubles,id'],
        ], [
            'date_envoi.before_or_equal' => "La date de l'envoi ne peut pas être dans le futur.",
            'montant.gt'                 => 'Le montant doit être supérieur à 0.',
        ]);
        $data['beneficiaire'] = trim(preg_replace('/\s+/', ' ', $data['beneficiaire']));
        $data['date_envoi'] = $data['date_envoi'] ?? now()->timezone('Africa/Dakar')->toDateString();
        $data['categorie'] = $data['categorie'] ?? 'remise';
        $data['agent_id'] = $request->user()->id;

        $e = Envoi::create($data);
        return response()->json($e->load('agent:id,name', 'immeuble:id,nom'), 201);
    }

    // seul l'admin qui a saisi l'envoi peut l'effacer : le releve montre au proprietaire
    // ne doit pas pouvoir etre modifie par quelqu'un d'autre
    public function destroy(Request $request, Envoi $envoi)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($envoi->agent_id === $request->user()->id, 403, "Seul l'admin qui a saisi cet envoi peut le supprimer.");
        $envoi->delete();
        return response()->json(['deleted' => true]);
    }
}
