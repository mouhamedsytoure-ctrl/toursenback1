@php
  $f = fn ($v) => number_format((float) $v, 0, ',', ' ');
  $labels = ['paye' => 'Payé', 'partiel' => 'Partiel', 'impaye' => 'Impayé', 'entree' => "Mois d'entrée", 'sans_contrat' => 'Non enregistré', 'vacant' => 'Vacant'];
  $t = $r['total'];
  $retards = collect($r['immeubles'])->flatMap(fn ($b) => collect($b['lignes'])->whereIn('statut', ['impaye', 'partiel'])->map(fn ($l) => $l + ['immeuble' => $b['nom']]))->sortByDesc('reste')->values();
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
  @page { margin: 28px 32px 40px; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5px; color: #1d2a26; }
  .pied { position: fixed; bottom: -24px; left: 0; right: 0; font-size: 7.5px; color: #8a948f; text-align: center; }
  table { border-collapse: collapse; width: 100%; }
  .entete td { vertical-align: middle; }
  .logo { width: 150px; }
  .titre { font-size: 18px; font-weight: bold; color: #17312C; text-align: right; }
  .sous { color: #6E7B74; text-align: right; font-size: 9px; margin-top: 2px; }
  .bande { height: 3px; background: #C68A30; margin: 10px 0 14px; }
  .kpi td { width: 25%; padding: 0 4px; }
  .kpi .box { border: 1px solid #E2E4DC; border-radius: 6px; padding: 9px 10px; background: #F7F8F4; }
  .kpi .lab { color: #6E7B74; font-size: 8px; text-transform: uppercase; letter-spacing: .5px; }
  .kpi .val { font-size: 15px; font-weight: bold; color: #17312C; margin-top: 3px; }
  .kpi .ok { color: #2E7D5B; } .kpi .bad { color: #B23A3A; }
  .barre { height: 9px; background: #F1D8D8; border-radius: 5px; margin: 12px 4px 4px; overflow: hidden; }
  .barre div { height: 9px; background: #2E7D5B; border-radius: 5px; }
  .compte { margin: 6px 4px 0; color: #4b5853; }
  .pill { display: inline-block; padding: 1px 7px; border-radius: 8px; font-size: 8px; font-weight: bold; }
  .s-paye { background: #E3F1EA; color: #2E7D5B; }
  .s-partiel { background: #FBEFD9; color: #A86A16; }
  .s-impaye { background: #FBE3E0; color: #B23A3A; }
  .s-entree { background: #EEF0EC; color: #6E7B74; }
  .s-sans_contrat, .s-vacant { background: #EEF0EC; color: #8a948f; }
  h2 { font-size: 12px; color: #17312C; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #E2E4DC; }
  h3 { font-size: 10.5px; color: #17312C; margin: 14px 0 2px; }
  .adr { color: #6E7B74; font-size: 8.5px; margin-bottom: 5px; }
  .t th { background: #17312C; color: #fff; font-size: 8px; text-align: left; padding: 5px 6px; font-weight: bold; }
  .t td { padding: 4px 6px; border-bottom: 1px solid #ECEDE7; }
  .t tr.z td { background: #FAFBF8; }
  .t .n { text-align: right; white-space: nowrap; }
  .t tr.tot td { font-weight: bold; background: #F1F3EC; border-top: 1px solid #c9cec4; }
  .mini { height: 6px; background: #F1D8D8; border-radius: 3px; width: 70px; display: inline-block; vertical-align: middle; }
  .mini div { height: 6px; background: #2E7D5B; border-radius: 3px; }
  .bloc { page-break-inside: avoid; }
  .note { color: #6E7B74; font-size: 8px; margin-top: 4px; }
  .vide { color: #9aa39e; font-style: italic; }
  .demo { background: #FBEFD9; color: #8a5a12; border: 1px solid #E9C98F; border-radius: 6px; padding: 7px 10px; margin-bottom: 12px; font-weight: bold; text-align: center; }
  .filigrane { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 90px; color: rgba(198,138,48,0.10); transform: rotate(-30deg); font-weight: bold; }
</style>
</head>
<body>
<div class="pied">SITS SUARL · Médina rue 13 x 12, Dakar · 77 566 03 77 — Rapport généré le {{ $r['genere_le'] }}</div>

<table class="entete"><tr>
  <td><img class="logo" src="{{ $logo }}" alt="SITS"></td>
  <td>
    <div class="titre">Rapport des loyers — {{ $r['libelle'] }}</div>
    <div class="sous">{{ count($r['immeubles']) === 1 ? $r['immeubles'][0]['nom'] : 'Toutes les maisons (' . count($r['immeubles']) . ')' }} · {{ $t['locataires'] }} locataire(s) suivi(s)</div>
  </td>
</tr></table>
<div class="bande"></div>
@if (!empty($r['demo']))
<div class="filigrane">EXEMPLE</div>
<div class="demo">EXEMPLE — locataires et paiements fictifs, pour voir à quoi ressemble le rapport. Aucune donnée réelle.</div>
@endif

<table class="kpi"><tr>
  <td><div class="box"><div class="lab">Loyers attendus</div><div class="val">{{ $f($t['attendu']) }} F</div></div></td>
  <td><div class="box"><div class="lab">Encaissé</div><div class="val ok">{{ $f($t['encaisse']) }} F</div></div></td>
  <td><div class="box"><div class="lab">Reste à percevoir</div><div class="val bad">{{ $f($t['reste']) }} F</div></div></td>
  <td><div class="box"><div class="lab">Taux de recouvrement</div><div class="val">{{ str_replace('.', ',', $t['taux']) }} %</div></div></td>
</tr></table>
<div class="barre"><div style="width: {{ $t['taux'] }}%"></div></div>
<div class="compte">
  <span class="pill s-paye">{{ $t['nb_paye'] }} payé(s)</span>
  <span class="pill s-partiel">{{ $t['nb_partiel'] }} partiel(s)</span>
  <span class="pill s-impaye">{{ $t['nb_impaye'] }} impayé(s)</span>
  @if ($t['nb_entree'])<span class="pill s-entree">{{ $t['nb_entree'] }} mois d'entrée</span>@endif
  @if ($t['nb_vacant'])<span class="pill s-vacant">{{ $t['nb_vacant'] }} logement(s) vacant(s)</span>@endif
</div>
@if ($t['nb_sans_contrat'])
  <div class="note">{{ $t['nb_sans_contrat'] }} logement(s) loué(s) dont le locataire n'est pas encore enregistré dans l'application ({{ $f($t['loyer_sans_contrat']) }} F/mois) : non comptés dans les chiffres ci-dessus.</div>
@endif

@if (count($r['immeubles']) > 1)
<h2>Par maison</h2>
<table class="t">
  <tr><th>Maison</th><th class="n">Locataires</th><th class="n">Attendu</th><th class="n">Encaissé</th><th class="n">Reste</th><th>Recouvrement</th></tr>
  @foreach ($r['immeubles'] as $i => $b)
    @php $s = $b['stats']; @endphp
    <tr class="{{ $i % 2 ? 'z' : '' }}">
      <td>{{ $b['nom'] }}</td>
      <td class="n">{{ $s['locataires'] }}</td>
      <td class="n">{{ $f($s['attendu']) }}</td>
      <td class="n">{{ $f($s['encaisse']) }}</td>
      <td class="n">{{ $f($s['reste']) }}</td>
      <td><span class="mini"><div style="width: {{ $s['taux'] }}%"></div></span> {{ str_replace('.', ',', $s['taux']) }} %</td>
    </tr>
  @endforeach
  <tr class="tot"><td>Total</td><td class="n">{{ $t['locataires'] }}</td><td class="n">{{ $f($t['attendu']) }}</td><td class="n">{{ $f($t['encaisse']) }}</td><td class="n">{{ $f($t['reste']) }}</td><td>{{ str_replace('.', ',', $t['taux']) }} %</td></tr>
</table>
@endif

<h2>Locataires qui doivent encore ({{ $retards->count() }})</h2>
@if ($retards->isEmpty())
  <div class="vide">Aucun retard ce mois-ci.</div>
@else
<table class="t">
  <tr><th>Locataire</th><th>Maison · logement</th><th>Téléphone</th><th class="n">Loyer</th><th class="n">Payé</th><th class="n">Reste dû</th><th>Statut</th></tr>
  @foreach ($retards as $i => $l)
    <tr class="{{ $i % 2 ? 'z' : '' }}">
      <td>{{ $l['locataire'] }}</td><td>{{ $l['immeuble'] }} · {{ $l['reference'] }}</td><td>{{ $l['telephone'] }}</td>
      <td class="n">{{ $f($l['loyer']) }}</td><td class="n">{{ $f($l['paye']) }}</td><td class="n"><b>{{ $f($l['reste']) }}</b></td>
      <td><span class="pill s-{{ $l['statut'] }}">{{ $labels[$l['statut']] }}</span></td>
    </tr>
  @endforeach
</table>
@endif

<h2>Détail par maison</h2>
@foreach ($r['immeubles'] as $b)
  @php $s = $b['stats']; @endphp
  <div class="bloc">
  <h3>{{ $b['nom'] }} — {{ str_replace('.', ',', $s['taux']) }} % encaissé</h3>
  <div class="adr">{{ $b['adresse'] }} · {{ $s['logements'] }} logement(s) · {{ $s['nb_paye'] }} payé(s), {{ $s['nb_partiel'] }} partiel(s), {{ $s['nb_impaye'] }} impayé(s)</div>
  @if (empty($b['lignes']))
    <div class="vide">Aucun logement.</div>
  @else
  <table class="t">
    <tr><th>Étage</th><th>Logement</th><th>Locataire</th><th class="n">Loyer</th><th class="n">Payé</th><th class="n">Reste</th><th>Statut</th><th>Payé le</th></tr>
    @foreach ($b['lignes'] as $i => $l)
      <tr class="{{ $i % 2 ? 'z' : '' }}">
        <td>{{ $l['etage'] }}</td><td>{{ $l['reference'] }}</td>
        <td>@if ($l['locataire']){{ $l['locataire'] }}@else<span class="vide">{{ $l['statut'] === 'vacant' ? 'Logement libre' : 'Locataire à enregistrer' }}</span>@endif</td>
        <td class="n">{{ $f($l['loyer']) }}</td><td class="n">{{ $l['contrat_id'] ? $f($l['paye']) : '' }}</td><td class="n">{{ $l['contrat_id'] ? $f($l['reste']) : '' }}</td>
        <td><span class="pill s-{{ $l['statut'] }}">{{ $labels[$l['statut']] }}</span></td>
        <td>{{ $l['date_paiement'] ? \Carbon\Carbon::parse($l['date_paiement'])->format('d/m') : '' }}</td>
      </tr>
    @endforeach
    <tr class="tot"><td colspan="3">Total</td><td class="n">{{ $f($s['attendu']) }}</td><td class="n">{{ $f($s['encaisse']) }}</td><td class="n">{{ $f($s['reste']) }}</td><td colspan="2">{{ str_replace('.', ',', $s['taux']) }} %</td></tr>
  </table>
  @endif
  </div>
@endforeach

<div class="note" style="margin-top:12px">Payé : loyer réglé en entier · Partiel : une partie seulement · Impayé : rien n'a été encaissé · Mois d'entrée : couvert par la caution versée à la signature. Le « Total » des loyers ne compte que les locataires payé / partiel / impayé.</div>
</body>
</html>
