<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RapportLoyers;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RapportController extends Controller
{
    public function loyers(Request $request, RapportLoyers $rapport)
    {
        [$periode, $immeuble, $demo] = $this->parametres($request);
        return response()->json($rapport->generer($periode, $immeuble, $demo));
    }

    public function loyersPdf(Request $request, RapportLoyers $rapport)
    {
        [$periode, $immeuble, $demo] = $this->parametres($request);
        $r = $rapport->generer($periode, $immeuble, $demo);
        $nom = ($demo ? 'EXEMPLE-' : '') . 'rapport-loyers-' . $periode
            . ($immeuble && count($r['immeubles']) === 1 ? '-' . Str::slug($r['immeubles'][0]['nom']) : '') . '.pdf';

        return Pdf::loadView('rapports.loyers', ['r' => $r, 'logo' => public_path('logo-toursen.jpeg')])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->download($nom);
    }

    private function parametres(Request $request): array
    {
        abort_if($request->user()->isLocataire(), 403);
        abort_unless($request->user()->hasPermission('loyers', 'view'), 403, 'Action non autorisée.');
        $data = $request->validate([
            'periode'     => ['nullable', 'date_format:Y-m'],
            'immeuble_id' => ['nullable', 'integer', 'exists:immeubles,id'],
            'demo'        => ['nullable', 'boolean'],
        ]);
        return [$data['periode'] ?? now()->timezone('Africa/Dakar')->format('Y-m'), isset($data['immeuble_id']) ? (int) $data['immeuble_id'] : null, $request->boolean('demo')];
    }
}
